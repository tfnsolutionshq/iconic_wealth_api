<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Http\Controllers\Controller;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\SavingsMonth;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\Permissions;
use App\Support\Roles;
use App\Support\SavingsCycle;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class InterestConfigController extends Controller
{
    use ApiResponse;

    public function __construct(private readonly AuditLogger $auditLogger) {}

    // ── List ─────────────────────────────────────────────────────────────────

    public function index(): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_CONFIGURE);

        $configs = InterestConfig::with(['createdBy:id,first_name,last_name', 'submittedBy:id,first_name,last_name', 'reviewedBy:id,first_name,last_name'])
            ->orderByDesc('year')
            ->get();

        return $this->successResponse(
            data: $configs->map(fn (InterestConfig $c) => $this->formatConfig($c)),
            message: 'Interest configurations retrieved successfully.'
        );
    }

    public function show(InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_CONFIGURE);

        $interestConfig->load(['createdBy:id,first_name,last_name', 'submittedBy:id,first_name,last_name', 'reviewedBy:id,first_name,last_name']);

        return $this->successResponse(
            data: $this->formatConfig($interestConfig),
            message: 'Interest configuration retrieved successfully.'
        );
    }

    // ── Create / Update ───────────────────────────────────────────────────────

    public function store(Request $request): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_CONFIGURE);

        $data = $request->validate([
            'year'                => ['required', 'integer', 'min:2020', 'unique:interest_configs,year'],
            'savings_start'       => ['required', 'date'],
            'savings_end'         => ['required', 'date', 'after:savings_start'],
            'contribution_close'  => ['required', 'date', 'after_or_equal:savings_end'],
            'rate'                => ['required', 'numeric', 'min:0.01', 'max:100'],
            'rounding'            => ['required', 'in:naira,kobo'],
            'applies_to'          => ['required', 'in:all,selected'],
            'proportional_basis'  => ['required', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        $config = DB::transaction(function () use ($data, $actor): InterestConfig {
            $config = InterestConfig::create([
                ...$data,
                'status'         => InterestConfigStatus::DRAFT,
                'created_by_id'  => $actor->id,
            ]);

            $this->auditLogger->log($actor, 'interest.config.created', $config, ['year' => $config->year]);

            return $config;
        });

        return $this->successResponse(
            data: $this->formatConfig($config->load(['createdBy:id,first_name,last_name'])),
            message: 'Interest configuration created.',
            code: Response::HTTP_CREATED
        );
    }

    public function update(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_CONFIGURE);

        abort_unless($interestConfig->isEditable(), Response::HTTP_FORBIDDEN, 'This configuration can no longer be edited.');

        $data = $request->validate([
            'savings_start'       => ['sometimes', 'date'],
            'savings_end'         => ['sometimes', 'date', 'after:savings_start'],
            'contribution_close'  => ['sometimes', 'date', 'after_or_equal:savings_end'],
            'rate'                => ['sometimes', 'numeric', 'min:0.01', 'max:100'],
            'rounding'            => ['sometimes', 'in:naira,kobo'],
            'applies_to'          => ['sometimes', 'in:all,selected'],
            'proportional_basis'  => ['sometimes', 'boolean'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($interestConfig, $data, $actor): void {
            // Reset to draft if rejected and being edited again
            if ($interestConfig->status === InterestConfigStatus::REJECTED) {
                $data['status'] = InterestConfigStatus::DRAFT;
                $data['note']   = null;
            }

            $interestConfig->update($data);

            // Invalidate previous calculation when config changes
            $interestConfig->entries()->delete();
            $interestConfig->update(['calculation_run_at' => null]);

            $this->auditLogger->log($actor, 'interest.config.updated', $interestConfig, $data);
        });

        return $this->successResponse(
            data: $this->formatConfig($interestConfig->fresh(['createdBy:id,first_name,last_name', 'submittedBy:id,first_name,last_name', 'reviewedBy:id,first_name,last_name'])),
            message: 'Interest configuration updated.'
        );
    }

    // ── Calculate ─────────────────────────────────────────────────────────────

    public function calculate(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_CONFIGURE);

        abort_unless($interestConfig->isEditable(), Response::HTTP_FORBIDDEN, 'Calculation cannot be re-run on this configuration.');

        /** @var User $actor */
        $actor = $request->user();

        $entries = DB::transaction(function () use ($interestConfig, $actor): \Illuminate\Support\Collection {
            // Clear previous entries
            $interestConfig->entries()->delete();

            $members = $this->resolveMembers($interestConfig);
            $entries = collect();

            // Total eligible contributions across all members
            $totalContributions = '0.00';
            $memberData = [];

            foreach ($members as $member) {
                [$contributions, $forfeitureReason] = $this->computeMemberContributions($member, $interestConfig);
                $totalContributions = bcadd($totalContributions, $contributions, 2);
                $memberData[] = compact('member', 'contributions', 'forfeitureReason');
            }

            foreach ($memberData as $row) {
                $isForfeited = $row['forfeitureReason'] !== null;

                $sharePercent = bccomp($totalContributions, '0', 2) > 0
                    ? bcdiv($row['contributions'], $totalContributions, 6)
                    : '0';

                $rawInterest = bcmul(
                    bcmul($row['contributions'], bcdiv((string) $interestConfig->rate, '100', 6), 6),
                    '1',
                    6
                );

                $interest = $isForfeited ? '0.00' : $this->applyRounding($rawInterest, $interestConfig->rounding);

                $entry = InterestEntry::create([
                    'interest_config_id'  => $interestConfig->id,
                    'member_id'           => $row['member']->id,
                    'total_contributions' => $row['contributions'],
                    'share_percent'       => bcmul($sharePercent, '100', 4),
                    'interest_amount'     => $interest,
                    'status'              => $isForfeited ? InterestEntryStatus::FORFEITED : InterestEntryStatus::ELIGIBLE,
                    'forfeiture_reason'   => $row['forfeitureReason'],
                ]);

                $entries->push($entry);
            }

            $interestConfig->update(['calculation_run_at' => now()]);

            $this->auditLogger->log($actor, 'interest.config.calculated', $interestConfig, [
                'eligible'  => $entries->where('status', InterestEntryStatus::ELIGIBLE)->count(),
                'forfeited' => $entries->where('status', InterestEntryStatus::FORFEITED)->count(),
            ]);

            return $entries;
        });

        return $this->successResponse(
            data: $this->formatCalculationSummary($interestConfig, $entries),
            message: 'Calculation completed.'
        );
    }

    // ── Submit ────────────────────────────────────────────────────────────────

    public function submit(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_CONFIGURE);

        abort_unless($interestConfig->isEditable(), Response::HTTP_FORBIDDEN, 'This configuration cannot be submitted.');
        abort_if($interestConfig->calculation_run_at === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'Run the calculation before submitting.');

        /** @var User $actor */
        $actor = $request->user();

        $request->validate(['note' => ['nullable', 'string', 'max:1000']]);

        DB::transaction(function () use ($interestConfig, $actor, $request): void {
            $interestConfig->update([
                'status'          => InterestConfigStatus::SUBMITTED,
                'submitted_by_id' => $actor->id,
                'submitted_at'    => now(),
                'note'            => $request->input('note'),
            ]);

            $this->auditLogger->log($actor, 'interest.config.submitted', $interestConfig);
        });

        return $this->successResponse(
            data: $this->formatConfig($interestConfig->fresh(['createdBy:id,first_name,last_name', 'submittedBy:id,first_name,last_name'])),
            message: 'Configuration submitted for approval.'
        );
    }

    // ── Approve / Reject ──────────────────────────────────────────────────────

    public function approve(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_APPROVE);

        abort_unless($interestConfig->status === InterestConfigStatus::SUBMITTED, Response::HTTP_UNPROCESSABLE_ENTITY, 'Only submitted configurations can be approved.');

        /** @var User $actor */
        $actor = $request->user();

        // Approver must be different from submitter
        abort_if($interestConfig->submitted_by_id === $actor->id, Response::HTTP_FORBIDDEN, 'You cannot approve a configuration you submitted.');

        DB::transaction(function () use ($interestConfig, $actor): void {
            $interestConfig->update([
                'status'          => InterestConfigStatus::APPROVED,
                'reviewed_by_id'  => $actor->id,
                'reviewed_at'     => now(),
            ]);

            // Create payout batch
            $this->createPayoutBatch($interestConfig, $actor);

            $this->auditLogger->log($actor, 'interest.config.approved', $interestConfig);
        });

        return $this->successResponse(
            data: $this->formatConfig($interestConfig->fresh(['createdBy:id,first_name,last_name', 'submittedBy:id,first_name,last_name', 'reviewedBy:id,first_name,last_name'])),
            message: 'Configuration approved. Payout batch created.'
        );
    }

    public function reject(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_APPROVE);

        abort_unless($interestConfig->status === InterestConfigStatus::SUBMITTED, Response::HTTP_UNPROCESSABLE_ENTITY, 'Only submitted configurations can be rejected.');

        $request->validate(['note' => ['required', 'string', 'max:1000']]);

        /** @var User $actor */
        $actor = $request->user();

        abort_if($interestConfig->submitted_by_id === $actor->id, Response::HTTP_FORBIDDEN, 'You cannot reject a configuration you submitted.');

        DB::transaction(function () use ($interestConfig, $actor, $request): void {
            $interestConfig->update([
                'status'         => InterestConfigStatus::REJECTED,
                'reviewed_by_id' => $actor->id,
                'reviewed_at'    => now(),
                'note'           => $request->input('note'),
            ]);

            $this->auditLogger->log($actor, 'interest.config.rejected', $interestConfig, ['note' => $request->input('note')]);
        });

        return $this->successResponse(
            data: $this->formatConfig($interestConfig->fresh(['createdBy:id,first_name,last_name', 'submittedBy:id,first_name,last_name', 'reviewedBy:id,first_name,last_name'])),
            message: 'Configuration returned to submitter.'
        );
    }

    // ── Calculation preview (entries list) ────────────────────────────────────

    public function entries(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_CONFIGURE);

        abort_if($interestConfig->calculation_run_at === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'No calculation has been run yet.');

        $search = $request->query('search');

        $entries = $interestConfig->entries()
            ->with('member:id,member_id,first_name,last_name')
            ->when($search, function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->whereHas('member', fn ($q) => $q
                    ->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('member_id', 'like', $like)
                );
            })
            ->get();

        $totalContributions = $entries->where('status', InterestEntryStatus::ELIGIBLE)->sum(fn ($e) => (float) $e->total_contributions);
        $totalInterest      = $entries->where('status', InterestEntryStatus::ELIGIBLE)->sum(fn ($e) => (float) $e->interest_amount);

        return $this->successResponse(
            data: [
                'summary' => [
                    'eligible'            => $entries->where('status', InterestEntryStatus::ELIGIBLE)->count(),
                    'forfeited'           => $entries->where('status', InterestEntryStatus::FORFEITED)->count(),
                    'eligible_contributions' => round($totalContributions, 2),
                    'total_interest'      => round($totalInterest, 2),
                ],
                'entries' => $entries->map(fn (InterestEntry $e) => [
                    'id'                  => $e->id,
                    'member'              => ['id' => $e->member->id, 'member_id' => $e->member->member_id, 'name' => $e->member->full_name],
                    'total_contributions' => (float) $e->total_contributions,
                    'share_percent'       => round((float) $e->share_percent, 1),
                    'interest_amount'     => (float) $e->interest_amount,
                    'status'              => $e->status->value,
                    'status_label'        => $e->status->label(),
                    'forfeiture_reason'   => $e->forfeiture_reason,
                    'exception_granted'   => $e->exception_granted,
                ]),
            ],
            message: 'Calculation entries retrieved.'
        );
    }

    // ── Exception grant (super-admin overrides a forfeiture) ─────────────────

    public function grantException(Request $request, InterestConfig $interestConfig, InterestEntry $entry): JsonResponse
    {
        abort_unless($request->user()?->hasRole(Roles::SUPER_ADMIN), Response::HTTP_FORBIDDEN, 'Only a super-admin can grant exceptions.');
        abort_unless($entry->interest_config_id === $interestConfig->id, Response::HTTP_NOT_FOUND);
        abort_unless($entry->status === InterestEntryStatus::FORFEITED, Response::HTTP_UNPROCESSABLE_ENTITY, 'Entry is not forfeited.');
        abort_unless($interestConfig->isEditable() || $interestConfig->status === InterestConfigStatus::SUBMITTED, Response::HTTP_FORBIDDEN, 'Cannot grant exception at this stage.');

        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($entry, $interestConfig, $actor): void {
            // Recalculate interest for this member
            $rawInterest = bcmul(
                bcmul((string) $entry->total_contributions, bcdiv((string) $interestConfig->rate, '100', 6), 6),
                '1',
                6
            );

            $entry->update([
                'status'                  => InterestEntryStatus::EXCEPTION,
                'interest_amount'         => $this->applyRounding($rawInterest, $interestConfig->rounding),
                'exception_granted'       => true,
                'exception_granted_by_id' => $actor->id,
            ]);

            $this->auditLogger->log($actor, 'interest.entry.exception-granted', $entry);
        });

        return $this->successResponse(message: 'Exception granted. Interest recalculated for member.');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, User>
     */
    private function resolveMembers(InterestConfig $config): \Illuminate\Database\Eloquent\Collection
    {
        return User::query()
            ->members()
            ->active()
            ->whereHas('savingsMonths', fn ($q) => $q->where('year', $config->year))
            ->get();
    }

    /**
     * Returns [totalContributions, forfeitureReason|null]
     *
     * @return array{0: string, 1: string|null}
     */
    private function computeMemberContributions(User $member, InterestConfig $config): array
    {
        $months = SavingsMonth::query()
            ->where('member_id', $member->id)
            ->where('year', $config->year)
            ->with(['contributions' => fn ($q) => $q->where('status', SavingsContributionStatus::CONFIRMED->value)])
            ->get();

        $total = '0.00';
        $forfeitureReason = null;

        if ($config->proportional_basis) {
            foreach ($months as $month) {
                $monthTotal = $month->contributions->sum(fn ($c) => (float) $c->net_amount);

                if ($month->status === SavingsMonthStatus::DEFAULTED && $monthTotal == 0) {
                    $forfeitureReason = $month->monthName().' closed with nothing saved';
                    break;
                }

                $total = bcadd($total, (string) $monthTotal, 2);
            }
        } else {
            foreach ($months as $month) {
                $monthTotal = $month->contributions->sum(fn ($c) => (float) $c->net_amount);
                $total = bcadd($total, (string) $monthTotal, 2);
            }
        }

        return [$total, $forfeitureReason];
    }

    private function applyRounding(string $amount, string $rounding): string
    {
        return $rounding === 'kobo'
            ? bcadd($amount, '0', 2)
            : bcadd(bcdiv($amount, '1', 0), '0', 2); // round to nearest naira
    }

    private function createPayoutBatch(InterestConfig $config, User $actor): void
    {
        $entries = $config->entries()
            ->whereIn('status', [InterestEntryStatus::ELIGIBLE->value, InterestEntryStatus::EXCEPTION->value])
            ->with('member.payoutBankAccount')
            ->get();

        foreach ($entries as $entry) {
            $account = $entry->member->payoutBankAccount;
            $snapshot = $account
                ? $account->bank_name.' •••• '.substr($account->account_number, -4)
                : null;

            \App\Models\InterestPayout::create([
                'interest_config_id'      => $config->id,
                'interest_entry_id'       => $entry->id,
                'member_id'               => $entry->member_id,
                'savings_amount'          => $entry->total_contributions,
                'interest_amount'         => $entry->interest_amount,
                'total_payout'            => bcadd((string) $entry->total_contributions, (string) $entry->interest_amount, 2),
                'status'                  => \App\Enums\InterestPayoutStatus::PENDING,
                'payout_account_snapshot' => $snapshot,
            ]);
        }

        $this->auditLogger->log($actor, 'interest.payout.batch-created', $config, [
            'members_in_batch' => $entries->count(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatConfig(InterestConfig $c): array
    {
        return [
            'id'                   => $c->id,
            'year'                 => $c->year,
            'savings_start'        => $c->savings_start?->toDateString(),
            'savings_end'          => $c->savings_end?->toDateString(),
            'contribution_close'   => $c->contribution_close?->toDateString(),
            'rate'                 => (float) $c->rate,
            'rounding'             => $c->rounding,
            'applies_to'           => $c->applies_to,
            'proportional_basis'   => $c->proportional_basis,
            'status'               => $c->status->value,
            'status_label'         => $c->status->label(),
            'note'                 => $c->note,
            'calculation_run_at'   => $c->calculation_run_at?->toIso8601String(),
            'created_by'           => $c->createdBy ? ['id' => $c->createdBy->id, 'name' => $c->createdBy->full_name] : null,
            'submitted_by'         => $c->submittedBy ? ['id' => $c->submittedBy->id, 'name' => $c->submittedBy->full_name] : null,
            'reviewed_by'          => $c->reviewedBy ? ['id' => $c->reviewedBy->id, 'name' => $c->reviewedBy->full_name] : null,
            'submitted_at'         => $c->submitted_at?->toIso8601String(),
            'reviewed_at'          => $c->reviewed_at?->toIso8601String(),
            'created_at'           => $c->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatCalculationSummary(InterestConfig $config, \Illuminate\Support\Collection $entries): array
    {
        $eligible  = $entries->filter(fn ($e) => $e->status === InterestEntryStatus::ELIGIBLE);
        $forfeited = $entries->filter(fn ($e) => $e->status === InterestEntryStatus::FORFEITED);

        return [
            'period'         => $config->savings_start->toDateString().' – '.$config->savings_end->toDateString(),
            'rate'           => (float) $config->rate,
            'applies_to'     => $config->applies_to,
            'eligible'       => $eligible->count(),
            'forfeited'      => $forfeited->count(),
            'total_interest' => round((float) $eligible->sum(fn ($e) => (float) $e->interest_amount), 2),
        ];
    }
}
