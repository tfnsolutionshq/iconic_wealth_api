<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\Enums\PayoutAccountChangeStatus;
use App\Enums\SavingsMonthStatus;
use App\Exceptions\InvalidSavingsTargetException;
use App\Exceptions\NoMemberChangesException;
use App\Exceptions\SavingsCycleNotStartedException;
use App\Mail\SystemNotificationMail;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Services\PaystackService;
use App\Services\SavingsPeriodResolver;
use App\Services\SavingsSettings;
use App\Support\Roles;
use App\Support\SavingsCycle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Corrects a member's details on their behalf. Every edit is audit-logged with
 * the reason and the old and new value of each field that changed.
 */
final class UpdateMemberAction
{
    private const PROFILE_FIELDS = [
        'dob',
        'phone',
        'email',
        'state_of_residence',
        'residential_address',
        'next_of_kin_name',
        'next_of_kin_phone',
    ];

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
        private readonly PaystackService $paystack,
        private readonly SavingsPeriodResolver $periods,
        private readonly SavingsSettings $settings,
    ) {
    }

    /**
     * @param  array<string, mixed>  $data  validated input, including `reason`
     */
    public function execute(User $actor, User $member, array $data): User
    {
        $reason = trim((string) $data['reason']);
        $oldEmail = (string) $member->email;

        // Resolved before the transaction so no lock is held during the gateway call
        $bank = $this->resolveBankChange($member, $data);

        $changed = DB::transaction(function () use ($actor, $member, $data, $reason, $bank): array {
            // Serialises with the member's own bank requests and reviews of them
            User::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            $changes = $this->applyProfile($member, $data);

            // Checked again on what actually changed; throwing rolls the edit back
            abort_if(
                array_intersect(['email', 'phone'], array_keys($changes)) !== [] && ! $actor->hasRole(Roles::SUPER_ADMIN),
                403,
                'Only a super administrator can change the email or phone number.'
            );

            if ($bank !== null) {
                abort_unless($actor->hasRole(Roles::SUPER_ADMIN), 403, 'Only a super administrator can change bank details.');

                $changes += $this->applyBank($actor, $member, $bank);
            }

            if (isset($data['monthly_target'])) {
                $changes += $this->applyTarget($member, (string) $data['monthly_target']);
            }

            if ($changes === []) {
                throw new NoMemberChangesException();
            }

            if (array_intersect(['email', 'phone', 'payout_account'], array_keys($changes)) !== []) {
                $member->markSecurityChange();
            }

            $labels = implode(', ', array_map(
                fn (string $field): string => ucfirst(str_replace('_', ' ', $field)),
                array_keys($changes)
            ));

            $this->auditLogger->log($actor, 'member.updated', $member, [
                'record' => $member->member_id ?? $member->full_name,
                'type' => 'members',
                'change' => "{$labels}. Reason: {$reason}",
                'reason' => $reason,
                'changed_fields' => array_keys($changes),
                'changes' => $changes,
            ]);

            return [$labels, array_key_exists('email', $changes)];
        });

        $this->notifyMember($member, $changed[0], $changed[1] ? $oldEmail : null);

        return $member->refresh();
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, array{from: ?string, to: ?string}>
     */
    private function applyProfile(User $member, array $data): array
    {
        $changes = [];

        foreach (self::PROFILE_FIELDS as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }

            $from = $field === 'dob' ? $member->dob?->toDateString() : $member->getAttribute($field);
            $to = (string) $data[$field];

            if ((string) $from === $to) {
                continue;
            }

            $member->setAttribute($field, $to);
            $changes[$field] = ['from' => $from === null ? null : (string) $from, 'to' => $to];
        }

        $member->save();

        // A reset link sent to the old address must not stay usable
        if (isset($changes['email'])) {
            DB::table(config('auth.passwords.users.table', 'password_reset_tokens'))
                ->where('email', $changes['email']['from'])
                ->delete();
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{bank_code: string, bank_name: string, account_number: string, account_name: string}|null
     */
    private function resolveBankChange(User $member, array $data): ?array
    {
        if (! isset($data['bank_code']) && ! isset($data['account_number'])) {
            return null;
        }

        $account = $member->payoutBankAccount;
        $code = (string) ($data['bank_code'] ?? $account?->bank_code);
        $number = (string) ($data['account_number'] ?? $account?->account_number);

        // A member without an account needs both to create one
        abort_if($code === '' || $number === '', 422, 'Both the bank and the account number are required.');

        if ($account !== null && $account->bank_code === $code && $account->account_number === $number) {
            return null;
        }

        $resolved = $this->paystack->resolveAccountNumber($number, $code);

        return [
            'bank_code' => $code,
            'bank_name' => $this->paystack->findBankName($code),
            'account_number' => $number,
            'account_name' => (string) $resolved['account_name'],
        ];
    }

    /**
     * @param  array{bank_code: string, bank_name: string, account_number: string, account_name: string}  $bank
     * @return array<string, array{from: ?string, to: ?string}>
     */
    private function applyBank(User $actor, User $member, array $bank): array
    {
        $account = $member->payoutBankAccount()->firstOrNew();
        $describe = fn (?string $name, ?string $number, ?string $holder): ?string => $number === null
            ? null
            : "{$name} •••• ".substr($number, -4)." ({$holder})";

        $from = $describe($account->bank_name, $account->account_number, $account->account_name);

        $account->fill($bank + ['currency' => 'NGN', 'is_active' => true, 'verified_at' => now()]);
        $account->forceFill(['set_by_id' => $actor->getKey()])->save();
        $member->setRelation('payoutBankAccount', $account);

        // A request still pending would otherwise overwrite this change when approved
        $member->payoutBankAccountChangeRequests()->pending()->get()->each->forceFill([
            'status' => PayoutAccountChangeStatus::REJECTED,
            'reviewed_by_id' => $actor->getKey(),
            'reviewed_at' => now(),
            'decision_reason' => 'Replaced by an administrator update.',
        ])->each->save();

        return [
            'payout_account' => [
                'from' => $from,
                'to' => $describe($account->bank_name, $account->account_number, $account->account_name),
            ],
        ];
    }

    /**
     * The target applies to the month the member is currently saving into.
     *
     * @return array<string, array{from: ?string, to: ?string}>
     */
    private function applyTarget(User $member, string $target): array
    {
        $target = bcadd($target, '0', 2);
        $month = $this->periods->activeMonth($member);

        if ($month === null) {
            [$year, $number] = $this->periods->startPeriod($member);

            if ($year > (int) now()->format('Y')) {
                throw new SavingsCycleNotStartedException($year);
            }

            $month = SavingsMonth::query()->firstOrNew(
                ['member_id' => $member->getKey(), 'year' => $year, 'month' => $number],
                ['period' => SavingsCycle::periodKey($year, $number)]
            );
        }

        $minimum = $this->settings->minimumPerPayment((int) $month->year);

        if (bccomp($target, $minimum, 2) < 0) {
            throw new InvalidSavingsTargetException($minimum);
        }

        $from = $month->target_amount === null ? null : (string) $month->target_amount;

        if ($from !== null && bccomp($from, $target, 2) === 0) {
            return [];
        }

        $month->forceFill([
            'target_amount' => $target,
            'status' => SavingsMonthStatus::OPEN,
            'target_set_at' => now(),
        ])->save();

        return ['monthly_target' => ['from' => $from, 'to' => $target]];
    }

    private function notifyMember(User $member, string $fields, ?string $oldEmail): void
    {
        $title = 'Your details were updated';
        $message = "An administrator updated these details on your account: {$fields}. "
            .'If you did not ask for this, contact support immediately.';

        $this->notifier->notify(
            recipient: $member,
            event: 'member_details_updated',
            category: 'account',
            title: $title,
            message: $message,
        );

        // The notifier writes to the new address, so the old one is told separately
        if ($oldEmail === null || $oldEmail === '') {
            return;
        }

        $mailable = new SystemNotificationMail(
            recipientName: (string) $member->first_name,
            subjectLine: $title.' — '.config('iconic.brand.name'),
            heading: $title,
            bodyMessage: $message,
            details: [],
        );

        app()->environment('production')
            ? Mail::to($oldEmail)->queue($mailable)
            : Mail::to($oldEmail)->send($mailable);
    }
}
