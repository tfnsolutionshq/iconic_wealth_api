<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReferralDashboardController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $search = $request->query('search');
        $referrerId = $request->query('referrer_id');

        // Summary stats
        $referredMembers = User::members()->whereNotNull('referred_by_id');

        $totalReferred = $referredMembers->count();
        $savingNow = (clone $referredMembers)->where('status', UserStatus::ACTIVE->value)->count();
        $pending = (clone $referredMembers)->where('status', UserStatus::PENDING_APPROVAL->value)->count();

        // Top referrer
        $topReferrer = User::members()
            ->whereNotNull('referred_by_id')
            ->selectRaw('referred_by_id, COUNT(*) as referral_count')
            ->groupBy('referred_by_id')
            ->orderByDesc('referral_count')
            ->with('referredBy')
            ->first();

        // Referrers table
        $referrersQuery = User::members()
            ->whereNotNull('referred_by_id')
            ->selectRaw('referred_by_id, COUNT(*) as total,
                SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as saving_now,
                SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count,
                MAX(created_at) as latest_referral', [
                UserStatus::ACTIVE->value,
                UserStatus::PENDING_APPROVAL->value,
            ])
            ->groupBy('referred_by_id')
            ->with('referredBy');

        if ($search) {
            $like = '%'.$search.'%';
            $referrersQuery->whereHas('referredBy', function ($q) use ($like): void {
                $q->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('member_id', 'like', $like);
            });
        }

        $referrers = $referrersQuery->get()->map(fn ($row) => [
            'referrer' => $row->referredBy ? [
                'id' => $row->referredBy->id,
                'member_id' => $row->referredBy->member_id,
                'full_name' => $row->referredBy->full_name,
            ] : null,
            'total' => (int) $row->total,
            'saving_now' => (int) $row->saving_now,
            'pending' => (int) $row->pending_count,
            'latest_referral' => $row->latest_referral,
        ]);

        // Per-referrer members (drill-down)
        $referredMembersList = null;
        if ($referrerId) {
            $referredMembersList = User::members()
                ->where('referred_by_id', $referrerId)
                ->get()
                ->map(fn (User $member) => [
                    'id' => $member->id,
                    'member_id' => $member->member_id,
                    'full_name' => $member->full_name,
                    'status' => $member->status->value,
                    'joined_at' => $member->created_at?->toDateString(),
                ]);
        }

        return $this->successResponse(
            data: [
                'summary' => [
                    'total_referred' => $totalReferred,
                    'saving_now' => $savingNow,
                    'pending' => $pending,
                    'top_referrer' => $topReferrer ? [
                        'id' => $topReferrer->referredBy?->id,
                        'member_id' => $topReferrer->referredBy?->member_id,
                        'full_name' => $topReferrer->referredBy?->full_name,
                        'referral_count' => (int) $topReferrer->referral_count,
                    ] : null,
                ],
                'referrers' => $referrers,
                'referred_members' => $referredMembersList,
            ],
            message: 'Referral dashboard retrieved successfully.'
        );
    }
}
