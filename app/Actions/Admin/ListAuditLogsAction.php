<?php

declare(strict_types=1);

namespace App\Actions\Admin;

use App\DataTransferObjects\Admin\AuditLogFilterData;
use App\Models\AuditLog;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

final class ListAuditLogsAction
{
    /**
     * @return array{
     *     paginator: LengthAwarePaginator,
     *     items: \Illuminate\Database\Eloquent\Collection<int, AuditLog>,
     *     counts: array<string, int>
     * }
     */
    public function execute(AuditLogFilterData $filters): array
    {
        $query = AuditLog::query()->with(['actor.roles', 'auditable']);

        $this->applyDateFilters($query, $filters);
        $this->applySearchFilter($query, $filters->search);

        $countsBase = clone $query;
        $counts = [
            'all' => (clone $countsBase)->count(),
            'financial' => (clone $countsBase)->where(fn (Builder $q) => $this->applyTypeFilter($q, 'financial'))->count(),
            'members' => (clone $countsBase)->where(fn (Builder $q) => $this->applyTypeFilter($q, 'members'))->count(),
            'access' => (clone $countsBase)->where(fn (Builder $q) => $this->applyTypeFilter($q, 'access'))->count(),
            'roles' => (clone $countsBase)->where(fn (Builder $q) => $this->applyTypeFilter($q, 'roles'))->count(),
        ];

        if ($filters->type !== null) {
            $this->applyTypeFilter($query, $filters->type);
        }

        $query->latest();

        $paginator = $query->paginate(
            perPage: $filters->perPage,
            page: $filters->page
        );

        return [
            'paginator' => $paginator,
            'items' => $paginator->getCollection(),
            'counts' => $counts,
        ];
    }

    private function applyDateFilters(Builder $query, AuditLogFilterData $filters): void
    {
        if ($filters->date !== null) {
            $dateFrom = match ($filters->date) {
                'today' => Carbon::today(),
                'last_7_days' => Carbon::now()->subDays(7)->startOfDay(),
                'last_30_days' => Carbon::now()->subDays(30)->startOfDay(),
                default => null,
            };

            if ($dateFrom !== null) {
                $query->where('created_at', '>=', $dateFrom);
            }
        }

        if ($filters->from !== null) {
            $query->where('created_at', '>=', Carbon::parse($filters->from)->startOfDay());
        }

        if ($filters->to !== null) {
            $query->where('created_at', '<=', Carbon::parse($filters->to)->endOfDay());
        }
    }

    private function applySearchFilter(Builder $query, ?string $search): void
    {
        if ($search === null) {
            return;
        }

        $like = '%' . $search . '%';

        $query->where(function (Builder $q) use ($like): void {
            $q->where('action', 'like', $like)
                ->orWhere('ip_address', 'like', $like)
                ->orWhere('payload', 'like', $like)
                ->orWhereHas('actor', function (Builder $actorQuery) use ($like): void {
                    $actorQuery->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('member_id', 'like', $like);
                });
        });
    }

    private function applyTypeFilter(Builder $query, string $type): Builder
    {
        return match ($type) {
            'financial' => $query->where(function (Builder $q): void {
                $q->where('payload->type', 'financial')
                    ->orWhere('action', 'like', 'savings%')
                    ->orWhere('action', 'like', 'wallet%')
                    ->orWhere('action', 'like', 'payout%')
                    ->orWhere('action', 'like', 'interest%');
            }),
            'members' => $query->where(function (Builder $q): void {
                $q->where('payload->type', 'members')
                    ->orWhere(function (Builder $sub): void {
                        $sub->where('action', 'like', 'member.%')
                            ->whereNotIn('action', ['member.viewed', 'member.exported', 'members.exported']);
                    });
            }),
            'access' => $query->where(function (Builder $q): void {
                $q->where('payload->type', 'access')
                    ->orWhereIn('action', [
                        'member.viewed',
                        'members.exported',
                        'password.changed',
                        'password.reset',
                        'user.login',
                        'user.logout',
                    ])
                    ->orWhere('action', 'like', 'auth%')
                    ->orWhere('action', 'like', '%.viewed')
                    ->orWhere('action', 'like', '%.exported');
            }),
            'roles' => $query->where(function (Builder $q): void {
                $q->where('payload->type', 'roles')
                    ->orWhere('action', 'like', 'role%')
                    ->orWhere('action', 'like', 'staff.role%')
                    ->orWhere('action', 'like', 'staff.created%')
                    ->orWhere('action', 'like', 'permission%');
            }),
            default => $query,
        };
    }
}

