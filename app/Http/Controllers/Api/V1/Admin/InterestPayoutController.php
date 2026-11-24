<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\Interest\TransitionInterestConfigAction;
use App\Enums\InterestConfigStatus;
use App\Enums\InterestPayoutStatus;
use App\Enums\NotificationEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Interest\ListInterestHistoryRequest;
use App\Http\Requests\Admin\Payout\CreatePayoutBatchRequest;
use App\Http\Requests\Admin\Payout\ListAllPayoutsRequest;
use App\Http\Requests\Admin\Payout\ListPayoutBatchesRequest;
use App\Http\Resources\Admin\InterestConfigResource;
use App\Http\Resources\Admin\InterestPayoutResource;
use App\Http\Resources\Admin\PayoutBatchResource;
use App\Models\AuditLog;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\InterestPayout;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Support\Permissions;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class InterestPayoutController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly AuditLogger $auditLogger,
        private readonly InAppNotifier $notifier,
    ) {}

    // ── Global Payouts & Batches ──────────────────────────────────────────────

    public function batches(ListPayoutBatchesRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $status = $validated['status'] ?? 'all';
        $year = $validated['year'] ?? null;
        $from = $validated['from'] ?? null;
        $to = $validated['to'] ?? null;
        $search = $validated['search'] ?? null;
        $perPage = (int) ($validated['per_page'] ?? 15);

        $baseQuery = InterestConfig::query()->whereHas('payouts');

        $counts = [
            'all'               => (clone $baseQuery)->count(),
            'awaiting_approval' => $this->applyBatchStatusFilter(clone $baseQuery, 'awaiting_approval')->count(),
            'returned'          => $this->applyBatchStatusFilter(clone $baseQuery, 'returned')->count(),
            'processing'        => $this->applyBatchStatusFilter(clone $baseQuery, 'processing')->count(),
            'partial'           => $this->applyBatchStatusFilter(clone $baseQuery, 'partial')->count(),
            'completed'         => $this->applyBatchStatusFilter(clone $baseQuery, 'completed')->count(),
        ];

        $availableYears = (clone $baseQuery)
            ->orderByDesc('year')
            ->pluck('year')
            ->unique()
            ->values()
            ->all();

        $query = $this->applyBatchStatusFilter(clone $baseQuery, $status)
            ->with([
                'createdBy:id,first_name,last_name',
                'submittedBy:id,first_name,last_name',
                'reviewedBy:id,first_name,last_name',
            ])
            ->withBatchMetrics()
            ->when($year !== null, fn (Builder $q): Builder => $q->where('year', (int) $year))
            ->when($from !== null, fn (Builder $q): Builder => $q->whereDate('created_at', '>=', $from))
            ->when($to !== null, fn (Builder $q): Builder => $q->whereDate('created_at', '<=', $to))
            ->when(is_string($search) && trim($search) !== '', function (Builder $q) use ($search): void {
                $trimmed = trim($search);
                $like = '%'.$trimmed.'%';

                $q->where(function (Builder $sub) use ($trimmed, $like): void {
                    $sub->where('year', 'like', $like)
                        ->orWhereHas('createdBy', fn (Builder $u): Builder => $u
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                        )
                        ->orWhereHas('submittedBy', fn (Builder $u): Builder => $u
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                        )
                        ->orWhereHas('reviewedBy', fn (Builder $u): Builder => $u
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                        );

                    if (preg_match('/\b(20\d{2})\b/', $trimmed, $matches) === 1) {
                        $sub->orWhere('year', (int) $matches[1]);
                    }
                });
            })
            ->orderByDesc('year');

        $paginated = $query->paginate($perPage);

        return $this->successResponse(
            data: PayoutBatchResource::collection($paginated->items())->resolve(),
            message: 'Payout batches retrieved successfully.',
            meta: [
                'current_page'    => $paginated->currentPage(),
                'per_page'        => $paginated->perPage(),
                'last_page'       => $paginated->lastPage(),
                'total'           => $paginated->total(),
                'counts'          => $counts,
                'available_years' => $availableYears,
            ],
        );
    }

    public function allPayouts(ListAllPayoutsRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);

        $baseQuery = InterestPayout::query()
            ->with(['member:id,member_id,first_name,last_name', 'config:id,year'])
            ->when(
                isset($validated['interest_config_id']),
                fn (Builder $q): Builder => $q->where('interest_config_id', $validated['interest_config_id'])
            )
            ->when(
                isset($validated['year']),
                fn (Builder $q): Builder => $q->whereHas('config', fn (Builder $c): Builder => $c->where('year', (int) $validated['year']))
            )
            ->when(isset($validated['from']), fn (Builder $q): Builder => $q->whereDate('created_at', '>=', $validated['from']))
            ->when(isset($validated['to']), fn (Builder $q): Builder => $q->whereDate('created_at', '<=', $validated['to']));

        $filtered = $this->applyPayoutFilters(clone $baseQuery, $validated)
            ->orderByRaw("CASE status WHEN 'failed' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END")
            ->latest();

        $paginated = $filtered->paginate($perPage);

        return $this->successResponse(
            data: InterestPayoutResource::collection($paginated->items())->resolve(),
            message: 'Payouts retrieved successfully.',
            meta: [
                'current_page' => $paginated->currentPage(),
                'per_page'     => $paginated->perPage(),
                'last_page'    => $paginated->lastPage(),
                'total'        => $paginated->total(),
            ],
        );
    }

    // ── Create payout batch (Stage 6) ─────────────────────────────────────────

    public function store(
        CreatePayoutBatchRequest $request,
        InterestConfig $interestConfig,
        TransitionInterestConfigAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $config = $action->createPayoutBatch($actor, $interestConfig);

        return $this->successResponse(
            data: [
                'batch'  => (new PayoutBatchResource($config))->resolve(),
                'config' => (new InterestConfigResource($config))->resolve(),
            ],
            message: 'Payout batch created.',
            code: Response::HTTP_CREATED
        );
    }

    // ── Batch overview ────────────────────────────────────────────────────────

    public function index(ListAllPayoutsRequest $request, InterestConfig $interestConfig): JsonResponse
    {
        abort_unless(
            in_array($interestConfig->status, [InterestConfigStatus::APPROVED, InterestConfigStatus::DISBURSING, InterestConfigStatus::COMPLETED], true)
                && $interestConfig->payouts()->exists(),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'No payout batch exists for this configuration yet.'
        );

        $validated = $request->validated();
        $perPage = (int) ($validated['per_page'] ?? 15);

        $query = $this->applyPayoutFilters(
            $interestConfig->payouts()->getQuery()->with(['member:id,member_id,first_name,last_name', 'config:id,year']),
            $validated
        )->orderByRaw("CASE status WHEN 'failed' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END");

        $paginated = $query->paginate($perPage);

        $all = $interestConfig->payouts();

        return $this->successResponse(
            data: [
                'summary' => [
                    'members_in_batch' => (clone $all)->count(),
                    'total_savings'    => round((float) (clone $all)->sum('savings_amount'), 2),
                    'total_interest'   => round((float) (clone $all)->sum('interest_amount'), 2),
                    'total_payout'     => round((float) (clone $all)->sum('total_payout'), 2),
                    'counts'           => [
                        'all'     => (clone $all)->count(),
                        'paid'    => (clone $all)->where('status', InterestPayoutStatus::PAID->value)->count(),
                        'failed'  => (clone $all)->where('status', InterestPayoutStatus::FAILED->value)->count(),
                        'pending' => (clone $all)->where('status', InterestPayoutStatus::PENDING->value)->count(),
                    ],
                ],
                'payouts' => InterestPayoutResource::collection($paginated->items())->resolve(),
            ],
            message: 'Payout batch retrieved.',
            meta: [
                'current_page' => $paginated->currentPage(),
                'per_page'     => $paginated->perPage(),
                'last_page'    => $paginated->lastPage(),
                'total'        => $paginated->total(),
            ],
        );
    }

    // ── Disburse (start batch) ────────────────────────────────────────────────

    public function disburse(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_DISBURSE);

        abort_unless($interestConfig->status === InterestConfigStatus::APPROVED, Response::HTTP_UNPROCESSABLE_ENTITY, 'Only approved configurations can be disbursed.');
        abort_unless($interestConfig->payouts()->exists(), Response::HTTP_UNPROCESSABLE_ENTITY, 'Create the payout batch before starting disbursement.');

        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($interestConfig, $actor): void {
            $interestConfig->update(['status' => InterestConfigStatus::DISBURSING]);

            // In a real implementation this would dispatch a job per payout.
            // Here we mark the batch as started and leave individual statuses as pending.
            $this->auditLogger->log($actor, 'interest.payout.disbursement-started', $interestConfig);
        });

        return $this->successResponse(message: 'Disbursement started. Payouts are being processed.');
    }

    // ── Retry a failed payout ─────────────────────────────────────────────────

    public function retry(Request $request, InterestConfig $interestConfig, InterestPayout $payout): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_DISBURSE);

        abort_unless($payout->interest_config_id === $interestConfig->id, Response::HTTP_NOT_FOUND);
        abort_unless($payout->status === InterestPayoutStatus::FAILED, Response::HTTP_UNPROCESSABLE_ENTITY, 'Only failed payouts can be retried.');

        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($payout, $actor): void {
            $payout->update([
                'status'         => InterestPayoutStatus::PENDING,
                'failure_reason' => null,
            ]);

            $this->auditLogger->log($actor, 'interest.payout.retried', $payout);
        });

        return $this->successResponse(
            data: $this->formatPayout($payout->fresh('member')),
            message: 'Payout queued for retry.'
        );
    }

    // ── Mark as paid (manual with proof) ─────────────────────────────────────

    public function markPaid(Request $request, InterestConfig $interestConfig, InterestPayout $payout): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_DISBURSE);

        abort_unless($payout->interest_config_id === $interestConfig->id, Response::HTTP_NOT_FOUND);
        abort_unless(
            in_array($payout->status, [InterestPayoutStatus::FAILED, InterestPayoutStatus::PENDING], true),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'This payout is already paid.'
        );

        $request->validate([
            'proof_reference' => ['required', 'string', 'max:255'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($payout, $actor, $request): void {
            $payout->update([
                'status'           => InterestPayoutStatus::PAID,
                'proof_reference'  => $request->input('proof_reference'),
                'marked_paid_by_id'=> $actor->id,
                'paid_at'          => now(),
                'failure_reason'   => null,
            ]);

            $this->checkBatchCompletion($payout->interest_config_id);

            $this->auditLogger->log($actor, 'interest.payout.marked-paid', $payout, [
                'proof_reference' => $request->input('proof_reference'),
            ]);

            if ($payout->member !== null) {
                $formatted = InAppNotifier::formatNaira((string) $payout->total_payout);
                $year = $payout->interestConfig?->year ?? now()->year;
                $this->notifier->notify(
                    recipient: $payout->member,
                    event: NotificationEvent::PAYOUT_READY->value,
                    category: 'payout',
                    title: 'Payout completed',
                    message: "Your {$year} savings and interest payout of {$formatted} has been paid.",
                    data: [
                        'interest_payout_id' => $payout->id,
                        'total_payout' => (string) $payout->total_payout,
                        'proof_reference' => $request->input('proof_reference'),
                    ],
                    settingEvent: NotificationEvent::PAYOUT_READY,
                );
            }
        });

        return $this->successResponse(
            data: $this->formatPayout($payout->fresh('member')),
            message: 'Payout marked as paid.'
        );
    }

    // ── Record a failure (system/gateway callback) ────────────────────────────

    public function markFailed(Request $request, InterestConfig $interestConfig, InterestPayout $payout): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_DISBURSE);

        abort_unless($payout->interest_config_id === $interestConfig->id, Response::HTTP_NOT_FOUND);
        abort_unless($payout->status === InterestPayoutStatus::PENDING, Response::HTTP_UNPROCESSABLE_ENTITY, 'Only pending payouts can be marked as failed.');

        $request->validate([
            'failure_reason' => ['required', 'string', 'max:500'],
        ]);

        /** @var User $actor */
        $actor = $request->user();

        DB::transaction(function () use ($payout, $actor, $request): void {
            $payout->update([
                'status'         => InterestPayoutStatus::FAILED,
                'failure_reason' => $request->input('failure_reason'),
            ]);

            $this->auditLogger->log($actor, 'interest.payout.failed', $payout, [
                'reason' => $request->input('failure_reason'),
            ]);
        });

        return $this->successResponse(
            data: $this->formatPayout($payout->fresh('member')),
            message: 'Payout marked as failed.'
        );
    }

    // ── History ───────────────────────────────────────────────────────────────

    public function history(ListInterestHistoryRequest $request, InterestConfig $interestConfig): JsonResponse
    {
        $validated = $request->validated();
        $search = $validated['search'] ?? null;
        $perPage = (int) ($validated['per_page'] ?? 15);

        $payoutIds = InterestPayout::query()
            ->where('interest_config_id', $interestConfig->id)
            ->select('id');

        $entryIds = InterestEntry::query()
            ->where('interest_config_id', $interestConfig->id)
            ->select('id');

        $paginated = AuditLog::query()
            ->where(function (Builder $query) use ($interestConfig, $payoutIds, $entryIds): void {
                $query
                    ->where(function (Builder $q) use ($interestConfig): void {
                        $q->where('auditable_type', (new InterestConfig)->getMorphClass())
                            ->where('auditable_id', $interestConfig->id);
                    })
                    ->orWhere(function (Builder $q) use ($payoutIds): void {
                        $q->where('auditable_type', (new InterestPayout)->getMorphClass())
                            ->whereIn('auditable_id', $payoutIds);
                    })
                    ->orWhere(function (Builder $q) use ($entryIds): void {
                        $q->where('auditable_type', (new InterestEntry)->getMorphClass())
                            ->whereIn('auditable_id', $entryIds);
                    });
            })
            ->when(is_string($search) && trim($search) !== '', function (Builder $query) use ($search): void {
                $like = '%'.trim($search).'%';
                $query->where(function (Builder $sub) use ($like): void {
                    $sub->where('action', 'like', $like)
                        ->orWhereHas('actor', fn (Builder $u): Builder => $u
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                        );
                });
            })
            ->with('actor:id,first_name,last_name')
            ->latest()
            ->paginate($perPage);

        return $this->successResponse(
            data: collect($paginated->items())->map(fn (AuditLog $log): array => [
                'id'         => $log->id,
                'action'     => $log->action,
                'actor'      => $log->actor ? $log->actor->full_name : 'System',
                'payload'    => $log->payload,
                'created_at' => $log->created_at?->toIso8601String(),
            ])->values()->all(),
            message: 'History retrieved.',
            meta: [
                'current_page' => $paginated->currentPage(),
                'per_page'     => $paginated->perPage(),
                'last_page'    => $paginated->lastPage(),
                'total'        => $paginated->total(),
            ],
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function applyBatchStatusFilter(Builder $query, string $status): Builder
    {
        return match ($status) {
            'awaiting_approval', 'approved' => $query->where('status', InterestConfigStatus::APPROVED->value),
            'returned', 'rejected' => $query->where('status', InterestConfigStatus::REJECTED->value),
            'processing', 'disbursing' => $query
                ->where('status', InterestConfigStatus::DISBURSING->value)
                ->whereDoesntHave('payouts', fn (Builder $p): Builder => $p->where('status', InterestPayoutStatus::FAILED->value)),
            'partial' => $query
                ->where('status', InterestConfigStatus::DISBURSING->value)
                ->whereHas('payouts', fn (Builder $p): Builder => $p->where('status', InterestPayoutStatus::FAILED->value)),
            'completed' => $query->where('status', InterestConfigStatus::COMPLETED->value),
            default => $query,
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyPayoutFilters(Builder $query, array $filters): Builder
    {
        $status = $filters['status'] ?? 'all';
        $search = $filters['search'] ?? null;

        return $query
            ->when(is_string($search) && trim($search) !== '', function (Builder $q) use ($search): void {
                $like = '%'.trim($search).'%';
                $q->where(function (Builder $sub) use ($like): void {
                    $sub->where('proof_reference', 'like', $like)
                        ->orWhere('payout_account_snapshot', 'like', $like)
                        ->orWhereHas('member', fn (Builder $m): Builder => $m
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('member_id', 'like', $like)
                        );
                });
            })
            ->when($status !== 'all', fn (Builder $q): Builder => $q->where('status', $status));
    }

    private function checkBatchCompletion(string $configId): void
    {
        $hasPending = InterestPayout::where('interest_config_id', $configId)
            ->whereIn('status', [InterestPayoutStatus::PENDING->value])
            ->exists();

        if (! $hasPending) {
            InterestConfig::where('id', $configId)
                ->update(['status' => InterestConfigStatus::COMPLETED->value]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPayout(InterestPayout $p): array
    {
        return [
            'id'                      => $p->id,
            'member'                  => $p->member ? ['id' => $p->member->id, 'member_id' => $p->member->member_id, 'name' => $p->member->full_name] : null,
            'savings_amount'          => (float) $p->savings_amount,
            'interest_amount'         => (float) $p->interest_amount,
            'total_payout'            => (float) $p->total_payout,
            'payout_account_snapshot' => $p->payout_account_snapshot,
            'status'                  => $p->status->value,
            'status_label'            => $p->status->label(),
            'failure_reason'          => $p->failure_reason,
            'proof_reference'         => $p->proof_reference,
            'paid_at'                 => $p->paid_at?->toIso8601String(),
        ];
    }
}
