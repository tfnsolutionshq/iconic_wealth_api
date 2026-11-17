<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\InterestConfigStatus;
use App\Enums\InterestPayoutStatus;
use App\Enums\NotificationEvent;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\InterestConfig;
use App\Models\InterestPayout;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InAppNotifier;
use App\Support\Permissions;
use App\Traits\ApiResponse;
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

    // ── Batch overview ────────────────────────────────────────────────────────

    public function index(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_DISBURSE);

        abort_unless(
            in_array($interestConfig->status, [InterestConfigStatus::APPROVED, InterestConfigStatus::DISBURSING, InterestConfigStatus::COMPLETED], true),
            Response::HTTP_UNPROCESSABLE_ENTITY,
            'No payout batch exists for this configuration yet.'
        );

        $search  = $request->query('search');
        $status  = $request->query('status', 'all');

        $payouts = $interestConfig->payouts()
            ->with('member:id,member_id,first_name,last_name')
            ->when($search, function ($q) use ($search): void {
                $like = '%'.$search.'%';
                $q->whereHas('member', fn ($q) => $q
                    ->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('member_id', 'like', $like)
                );
            })
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderByRaw("CASE status WHEN 'failed' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END")
            ->get();

        $all = $interestConfig->payouts();

        return $this->successResponse(
            data: [
                'summary' => [
                    'members_in_batch' => $all->count(),
                    'total_savings'    => round((float) $all->sum('savings_amount'), 2),
                    'total_interest'   => round((float) $all->sum('interest_amount'), 2),
                    'total_payout'     => round((float) $all->sum('total_payout'), 2),
                    'counts'           => [
                        'all'     => $all->count(),
                        'paid'    => $all->where('status', InterestPayoutStatus::PAID->value)->count(),
                        'failed'  => $all->where('status', InterestPayoutStatus::FAILED->value)->count(),
                        'pending' => $all->where('status', InterestPayoutStatus::PENDING->value)->count(),
                    ],
                ],
                'payouts' => $payouts->map(fn (InterestPayout $p) => $this->formatPayout($p)),
            ],
            message: 'Payout batch retrieved.'
        );
    }

    // ── Disburse (start batch) ────────────────────────────────────────────────

    public function disburse(Request $request, InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_DISBURSE);

        abort_unless($interestConfig->status === InterestConfigStatus::APPROVED, Response::HTTP_UNPROCESSABLE_ENTITY, 'Only approved configurations can be disbursed.');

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

    public function history(InterestConfig $interestConfig): JsonResponse
    {
        $this->authorize(Permissions::INTEREST_DISBURSE);

        $logs = AuditLog::query()
            ->where('auditable_type', (new InterestConfig)->getMorphClass())
            ->where('auditable_id', $interestConfig->id)
            ->orWhere(function ($q) use ($interestConfig): void {
                $q->where('auditable_type', (new InterestPayout)->getMorphClass())
                    ->whereHas('auditable', fn ($q) => $q->where('interest_config_id', $interestConfig->id));
            })
            ->with('actor:id,first_name,last_name')
            ->latest()
            ->get();

        return $this->successResponse(
            data: $logs->map(fn (AuditLog $log) => [
                'action'     => $log->action,
                'actor'      => $log->actor ? $log->actor->full_name : 'System',
                'payload'    => $log->payload,
                'created_at' => $log->created_at?->toIso8601String(),
            ]),
            message: 'History retrieved.'
        );
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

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
