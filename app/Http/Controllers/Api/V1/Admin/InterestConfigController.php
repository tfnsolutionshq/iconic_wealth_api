<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestEntryStatus;
use App\Enums\SavingsContributionStatus;
use App\Enums\SavingsMonthStatus;
use App\Http\Controllers\Controller;
use App\Models\InterestConfig;
use App\Models\InterestConfigRange;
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

        $configs = InterestConfig::with([
            'createdBy:id,first_name,last_name',
            'submittedBy:id,first_name,last_name',
            'reviewedBy:id,first_name,last_name',
            'selectedMembers:id,member_id,first_name,last_name,email',
            'ranges',
        ])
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

        $interestConfig->load([
            'createdBy:id,first_name,last_name',
            'submittedBy:id,first_name,last_name',
            'reviewedBy:id,first_name,last_name',
            'selectedMembers:id,member_id,first_name,last_name,email',
            'ranges',
        ]);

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
            'year'                 => ['required', 'integer', 'min:2020', 'unique:interest_configs,year'],
            'savings_start'        => ['required', 'date'],
            'savings_end'          => ['required', 'date', 'after:savings_start'],
            'contribution_close'   => ['required', 'date', 'after_or_equal:savings_end'],
            'rate_type'            => ['sometimes', 'in:fixed,range'],
            'rate'                 => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'ranges'               => ['nullable', 'array'],
            'ranges.*.from_amount' => ['required_with:ranges', 'numeric', 'min:0'],
            'ranges.*.to_amount'   => ['nullable', 'numeric'],
            'ranges.*.rate'        => ['required_with:ranges', 'numeric', 'min:0', 'max:100'],
            'rounding'             => ['required', 'in:naira,kobo'],
            'applies_to'           => ['required', 'in:all,selected'],
            'member_ids'           => ['required_if:applies_to,selected', 'array', 'min:1'],
            'member_ids.*'         => ['uuid', 'exists:users,id'],
            'proportional_basis'   => ['required', 'boolean'],
        ]);

        $rateType = $data['rate_type'] ?? (!empty($data['ranges']) ? 'range' : 'fixed');
        $data['rate_type'] = $rateType;

        if ($rateType === 'fixed') {
            abort_if(empty($data['rate']), Response::HTTP_UNPROCESSABLE_ENTITY, 'The rate field is required when rate type is fixed.');
        } else {
            $ranges = $data['ranges'] ?? [];
            $this->validateRanges($ranges);
        }

        $rangesData = $data['ranges'] ?? [];
        unset($data['ranges']);

        $memberIds = $data['member_ids'] ?? [];
        unset($data['member_ids']);

        /** @var User $actor */
        $actor = $request->user();

        $config = DB::transaction(function () use ($data, $rangesData, $memberIds, $actor): InterestConfig {
            $config = InterestConfig::create([
                ...$data,
                'status'         => InterestConfigStatus::DRAFT,
                'created_by_id'  => $actor->id,
            ]);

            if ($config->rate_type === 'range' && !empty($rangesData)) {
                usort($rangesData, fn ($a, $b) => bccomp((string) $a['from_amount'], (string) $b['from_amount'], 2));
                foreach ($rangesData as $order => $rangeItem) {
                    $config->ranges()->create([
                        'from_amount' => $rangeItem['from_amount'],
                        'to_amount'   => $rangeItem['to_amount'] ?? null,
                        'rate'        => $rangeItem['rate'],
                        'order'       => $order + 1,
                    ]);
                }
            }

            if ($config->applies_to === 'selected' && !empty($memberIds)) {
                $config->selectedMembers()->sync($memberIds);
            }

            $this->auditLogger->log($actor, 'interest.config.created', $config, ['year' => $config->year]);

            return $config;
        });

        return $this->successResponse(
            data: $this->formatConfig($config->load([
                'createdBy:id,first_name,last_name',
                'selectedMembers:id,member_id,first_name,last_name,email',
                'ranges',
            ])),
            message: 'Interest configuration created.',
            code: Response::HTTP_CREATED
        );
    }

    public function update(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_CONFIGURE);

        abort_unless($interestConfig->isEditable(), Response::HTTP_FORBIDDEN, 'This configuration can no longer be edited.');

        $data = $request->validate([
            'savings_start'        => ['sometimes', 'date'],
            'savings_end'          => ['sometimes', 'date', 'after:savings_start'],
            'contribution_close'   => ['sometimes', 'date', 'after_or_equal:savings_end'],
            'rate_type'            => ['sometimes', 'in:fixed,range'],
            'rate'                 => ['nullable', 'numeric', 'min:0.01', 'max:100'],
            'ranges'               => ['nullable', 'array'],
            'ranges.*.from_amount' => ['required_with:ranges', 'numeric', 'min:0'],
            'ranges.*.to_amount'   => ['nullable', 'numeric'],
            'ranges.*.rate'        => ['required_with:ranges', 'numeric', 'min:0', 'max:100'],
            'rounding'             => ['sometimes', 'in:naira,kobo'],
            'applies_to'           => ['sometimes', 'in:all,selected'],
            'member_ids'           => ['required_if:applies_to,selected', 'array', 'min:1'],
            'member_ids.*'         => ['uuid', 'exists:users,id'],
            'proportional_basis'   => ['sometimes', 'boolean'],
        ]);

        $appliesRateType = $data['rate_type'] ?? $interestConfig->rate_type ?? 'fixed';
        if (isset($data['ranges']) && !isset($data['rate_type'])) {
            $appliesRateType = 'range';
            $data['rate_type'] = 'range';
        }

        if ($appliesRateType === 'fixed' && array_key_exists('rate', $data)) {
            abort_if(empty($data['rate']), Response::HTTP_UNPROCESSABLE_ENTITY, 'The rate field is required when rate type is fixed.');
        } elseif ($appliesRateType === 'range' && array_key_exists('ranges', $data)) {
            $this->validateRanges($data['ranges'] ?? []);
        }

        $hasRanges = array_key_exists('ranges', $data);
        $rangesData = $data['ranges'] ?? [];
        unset($data['ranges']);

        $hasMemberIds = array_key_exists('member_ids', $data);
        $memberIds = $data['member_ids'] ?? [];
        unset($data['member_ids']);

        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($interestConfig, $data, $appliesRateType, $hasRanges, $rangesData, $hasMemberIds, $memberIds, $actor): void {
            // Reset to draft if rejected and being edited again
            if ($interestConfig->status === InterestConfigStatus::REJECTED) {
                $data['status'] = InterestConfigStatus::DRAFT;
                $data['note']   = null;
            }

            $interestConfig->update($data);

            if ($appliesRateType === 'range' && $hasRanges) {
                $interestConfig->ranges()->delete();
                usort($rangesData, fn ($a, $b) => bccomp((string) $a['from_amount'], (string) $b['from_amount'], 2));
                foreach ($rangesData as $order => $rangeItem) {
                    $interestConfig->ranges()->create([
                        'from_amount' => $rangeItem['from_amount'],
                        'to_amount'   => $rangeItem['to_amount'] ?? null,
                        'rate'        => $rangeItem['rate'],
                        'order'       => $order + 1,
                    ]);
                }
            } elseif ($appliesRateType === 'fixed' && array_key_exists('rate_type', $data)) {
                $interestConfig->ranges()->delete();
            }

            $appliesTo = $data['applies_to'] ?? $interestConfig->applies_to;

            if ($appliesTo === 'selected') {
                if ($hasMemberIds) {
                    $interestConfig->selectedMembers()->sync($memberIds);
                }
            } else {
                $interestConfig->selectedMembers()->detach();
            }

            // Invalidate previous calculation when config changes
            $interestConfig->entries()->delete();
            $interestConfig->update(['calculation_run_at' => null]);

            $this->auditLogger->log($actor, 'interest.config.updated', $interestConfig, $data);
        });

        return $this->successResponse(
            data: $this->formatConfig($interestConfig->fresh([
                'createdBy:id,first_name,last_name',
                'submittedBy:id,first_name,last_name',
                'reviewedBy:id,first_name,last_name',
                'selectedMembers:id,member_id,first_name,last_name,email',
                'ranges',
            ])),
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

                $appliedRate = $this->resolveRateForAmount($row['contributions'], $interestConfig);

                $rawInterest = bcmul(
                    bcmul($row['contributions'], bcdiv($appliedRate, '100', 6), 6),
                    '1',
                    6
                );

                $interest = $isForfeited ? '0.00' : $this->applyRounding($rawInterest, $interestConfig->rounding);

                $entry = InterestEntry::create([
                    'interest_config_id'  => $interestConfig->id,
                    'member_id'           => $row['member']->id,
                    'total_contributions' => $row['contributions'],
                    'share_percent'       => bcmul($sharePercent, '100', 4),
                    'applied_rate'        => $appliedRate,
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
            data: $this->formatConfig($interestConfig->fresh([
                'createdBy:id,first_name,last_name',
                'submittedBy:id,first_name,last_name',
                'selectedMembers:id,member_id,first_name,last_name,email',
                'ranges',
            ])),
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
            data: $this->formatConfig($interestConfig->fresh([
                'createdBy:id,first_name,last_name',
                'submittedBy:id,first_name,last_name',
                'reviewedBy:id,first_name,last_name',
                'selectedMembers:id,member_id,first_name,last_name,email',
                'ranges',
            ])),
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
            data: $this->formatConfig($interestConfig->fresh([
                'createdBy:id,first_name,last_name',
                'submittedBy:id,first_name,last_name',
                'reviewedBy:id,first_name,last_name',
                'selectedMembers:id,member_id,first_name,last_name,email',
                'ranges',
            ])),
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
                    'applied_rate'        => $e->applied_rate !== null ? (float) $e->applied_rate : null,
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
            $appliedRate = $this->resolveRateForAmount((string) $entry->total_contributions, $interestConfig);

            // Recalculate interest for this member
            $rawInterest = bcmul(
                bcmul((string) $entry->total_contributions, bcdiv($appliedRate, '100', 6), 6),
                '1',
                6
            );

            $entry->update([
                'status'                  => InterestEntryStatus::EXCEPTION,
                'applied_rate'            => $appliedRate,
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
        $query = User::query()
            ->members()
            ->active()
            ->whereHas('savingsMonths', fn ($q) => $q->where('year', $config->year));

        if ($config->applies_to === 'selected') {
            $selectedIds = $config->selectedMembers()->pluck('users.id');
            $query->whereIn('id', $selectedIds);
        }

        return $query->get();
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
        $progress = $this->stageProgress($c);

        return [
            'id'                   => $c->id,
            'year'                 => $c->year,
            'savings_start'        => $c->savings_start?->toDateString(),
            'savings_end'          => $c->savings_end?->toDateString(),
            'contribution_close'   => $c->contribution_close?->toDateString(),
            'rate_type'            => $c->rate_type ?? 'fixed',
            'rate'                 => $c->rate !== null ? (float) $c->rate : null,
            'ranges'               => $c->ranges->map(fn (InterestConfigRange $r) => [
                'id'          => $r->id,
                'from_amount' => (float) $r->from_amount,
                'to_amount'   => $r->to_amount !== null ? (float) $r->to_amount : null,
                'rate'        => (float) $r->rate,
                'order'       => $r->order,
            ])->values()->all(),
            'rounding'             => $c->rounding,
            'applies_to'           => $c->applies_to,
            'selected_member_ids'  => $c->applies_to === 'selected'
                ? $c->selectedMembers->pluck('id')->values()->all()
                : [],
            'selected_members'     => $c->applies_to === 'selected'
                ? $c->selectedMembers->map(fn (User $m) => [
                    'id'        => $m->id,
                    'member_id' => $m->member_id,
                    'name'      => $m->full_name,
                    'email'     => $m->email,
                ])->values()->all()
                : [],
            'proportional_basis'   => $c->proportional_basis,
            'status'               => $c->status->value,
            'status_label'         => $c->status->label(),
            'current_stage'        => $progress['current_stage'],
            'completed_stages'     => $progress['completed_stages'],
            'stages'               => $progress['stages'],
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
        $eligible  = $entries->filter(fn ($e) => in_array($e->status, [InterestEntryStatus::ELIGIBLE, InterestEntryStatus::EXCEPTION], true));
        $forfeited = $entries->filter(fn ($e) => $e->status === InterestEntryStatus::FORFEITED);
        $progress  = $this->stageProgress($config);

        return [
            'period'           => $config->savings_start->toDateString().' – '.$config->savings_end->toDateString(),
            'rate_type'        => $config->rate_type ?? 'fixed',
            'rate'             => $config->rate !== null ? (float) $config->rate : null,
            'ranges'           => $config->ranges->map(fn (InterestConfigRange $r) => [
                'from_amount' => (float) $r->from_amount,
                'to_amount'   => $r->to_amount !== null ? (float) $r->to_amount : null,
                'rate'        => (float) $r->rate,
            ])->values()->all(),
            'applies_to'       => $config->applies_to,
            'eligible'         => $eligible->count(),
            'forfeited'        => $forfeited->count(),
            'total_interest'   => round((float) $eligible->sum(fn ($e) => (float) $e->interest_amount), 2),
            'current_stage'    => $progress['current_stage'],
            'completed_stages' => $progress['completed_stages'],
            'stages'           => $progress['stages'],
        ];
    }

    /**
     * Derives the completed and current workflow stages for an interest configuration.
     *
     * @return array{
     *     current_stage: string,
     *     completed_stages: list<string>,
     *     stages: list<array{key: string, label: string, status: string, completed_at: ?string}>
     * }
     */
    private function stageProgress(InterestConfig $config): array
    {
        $status = $config->status;

        $isSubmittedOrLater = in_array($status, [
            InterestConfigStatus::SUBMITTED,
            InterestConfigStatus::APPROVED,
            InterestConfigStatus::DISBURSING,
            InterestConfigStatus::COMPLETED,
        ], true);

        $isApprovedOrLater = in_array($status, [
            InterestConfigStatus::APPROVED,
            InterestConfigStatus::DISBURSING,
            InterestConfigStatus::COMPLETED,
        ], true);

        $isDisbursed = $status === InterestConfigStatus::COMPLETED;

        // If submitted/approved/etc., calculation is implicitly done even if calculation_run_at was backfilled
        $isCalculated = $config->calculation_run_at !== null || $isSubmittedOrLater;

        $currentStage = match (true) {
            $isDisbursed => 'completed',
            $isApprovedOrLater => 'disburse',
            $status === InterestConfigStatus::SUBMITTED => 'approve',
            $isCalculated => 'submit',
            default => 'calculate',
        };

        $definitions = [
            [
                'key'          => 'configure',
                'label'        => 'Configure Rules',
                'done'         => true,
                'completed_at' => $config->created_at?->toIso8601String(),
            ],
            [
                'key'          => 'calculate',
                'label'        => 'Calculate Interest',
                'done'         => $isCalculated,
                'completed_at' => $config->calculation_run_at?->toIso8601String(),
            ],
            [
                'key'          => 'submit',
                'label'        => 'Submit for Approval',
                'done'         => $isSubmittedOrLater,
                'completed_at' => $isSubmittedOrLater ? $config->submitted_at?->toIso8601String() : null,
            ],
            [
                'key'          => 'approve',
                'label'        => 'Approve Configuration',
                'done'         => $isApprovedOrLater,
                'completed_at' => $isApprovedOrLater ? $config->reviewed_at?->toIso8601String() : null,
            ],
            [
                'key'          => 'disburse',
                'label'        => 'Disburse Payouts',
                'done'         => $isDisbursed,
                'completed_at' => $isDisbursed ? $config->updated_at?->toIso8601String() : null,
            ],
        ];

        $stages = [];
        $completedStages = [];

        foreach ($definitions as $step) {
            $stepStatus = match (true) {
                $step['done'] => 'completed',
                $step['key'] === $currentStage => 'current',
                default => 'pending',
            };

            if ($step['done']) {
                $completedStages[] = $step['key'];
            }

            $stages[] = [
                'key'          => $step['key'],
                'label'        => $step['label'],
                'status'       => $stepStatus,
                'completed_at' => $step['completed_at'],
            ];
        }

        return [
            'current_stage'    => $currentStage,
            'completed_stages' => $completedStages,
            'stages'           => $stages,
        ];
    }

    /**
     * @param array<int, array{from_amount: mixed, to_amount?: mixed, rate: mixed}> $ranges
     */
    private function validateRanges(array $ranges): void
    {
        if (empty($ranges)) {
            abort(Response::HTTP_UNPROCESSABLE_ENTITY, 'At least one range is required when rate type is range.');
        }

        // Sort ranges by from_amount ascending
        usort($ranges, fn ($a, $b) => bccomp((string) $a['from_amount'], (string) $b['from_amount'], 2));

        $count = count($ranges);

        for ($i = 0; $i < $count; $i++) {
            $current = $ranges[$i];
            $currentFrom = (string) $current['from_amount'];
            $currentTo = isset($current['to_amount']) && $current['to_amount'] !== null && $current['to_amount'] !== ''
                ? (string) $current['to_amount']
                : null;

            if ($currentTo !== null && bccomp($currentTo, $currentFrom, 2) <= 0) {
                abort(
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    "Invalid range at Tier #".($i + 1).": to_amount ({$currentTo}) must be greater than from_amount ({$currentFrom})."
                );
            }

            // An open-ended tier (to_amount is null) must be the last tier
            if ($currentTo === null && $i < $count - 1) {
                abort(
                    Response::HTTP_UNPROCESSABLE_ENTITY,
                    "Open-ended range (with no to_amount) at Tier #".($i + 1)." must be the last tier."
                );
            }

            if ($i < $count - 1) {
                $next = $ranges[$i + 1];
                $nextFrom = (string) $next['from_amount'];

                // Overlap check
                if (bccomp($nextFrom, $currentTo, 2) <= 0) {
                    abort(
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                        "Range overlap detected: Tier #".($i + 2)." starts at {$nextFrom} which overlaps with Tier #".($i + 1)." ending at {$currentTo}."
                    );
                }

                // Gap check:
                // Expected next start is either currentTo + 1 (whole currency) or currentTo + 0.01 (kobo)
                $expectedNextInteger = bcadd($currentTo, '1', 2);
                $expectedNextDecimal = bcadd($currentTo, '0.01', 2);

                $matchesInteger = bccomp($nextFrom, $expectedNextInteger, 2) === 0;
                $matchesDecimal = bccomp($nextFrom, $expectedNextDecimal, 2) === 0;

                if (! $matchesInteger && ! $matchesDecimal) {
                    abort(
                        Response::HTTP_UNPROCESSABLE_ENTITY,
                        "Range gap detected between Tier #".($i + 1)." and Tier #".($i + 2).": Tier #".($i + 2)." starts at {$nextFrom}, but Tier #".($i + 1)." ends at {$currentTo}. Expected Tier #".($i + 2)." to start at {$expectedNextInteger} (or {$expectedNextDecimal})."
                    );
                }
            }
        }
    }

    private function resolveRateForAmount(string $amount, InterestConfig $config): string
    {
        if ($config->rate_type === 'fixed') {
            return (string) ($config->rate ?? '0.00');
        }

        $ranges = $config->ranges;
        if ($ranges->isEmpty()) {
            return (string) ($config->rate ?? '0.00');
        }

        foreach ($ranges as $range) {
            $from = (string) $range->from_amount;
            $to = $range->to_amount !== null ? (string) $range->to_amount : null;

            $aboveOrEqualFrom = bccomp($amount, $from, 2) >= 0;
            $belowOrEqualTo = $to === null || bccomp($amount, $to, 2) <= 0;

            if ($aboveOrEqualFrom && $belowOrEqualTo) {
                return (string) $range->rate;
            }
        }

        return '0.00';
    }
}
