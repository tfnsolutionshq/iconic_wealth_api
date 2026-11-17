<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\SavingsMonth;
use App\Enums\SavingsMonthStatus;
use App\Services\SavingsPeriodResolver;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property-read SavingsMonth $resource
 */
class SavingsMonthResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $month = $this->resource;
        $isCatchUp = $month->member !== null
            && app(SavingsPeriodResolver::class)->isCatchUpMonth(
                $month->member,
                (int) $month->year,
                (int) $month->month
            );

        return [
            'id' => $month->id,
            'year' => $month->year,
            'month' => $month->month,
            'period' => $month->period,
            'month_name' => $month->monthName(),
            'is_catch_up' => $isCatchUp,
            'target_amount' => $month->target_amount,
            'saved_amount' => $month->savedAmount(),
            'remaining_amount' => $month->remainingAmount(),
            'progress_percentage' => $month->progressPercentage(),
            'target_met' => $month->targetMet(),
            'status' => $month->status->value,
            'status_label' => $month->status->label(),
            'lock_type' => $month->lock_type?->value,
            'locked_at' => $month->locked_at?->toIso8601String(),
            'target_set_at' => $month->target_set_at?->toIso8601String(),
            'deadline' => $month->deadline()->toIso8601String(),
            'close_note' => $this->closeNote($month),
            'contributions_count' => $month->contributions_count ?? $month->contributions()->count(),
            'created_at' => $month->created_at?->toIso8601String(),
        ];
    }

    private function closeNote(SavingsMonth $month): string
    {
        $deadline = $month->deadline();
        $base = 'Closed automatically after '.$deadline->format('D j M');

        if ($month->status->isTerminal()) {
            return $base;
        }

        return $base.' · closes '.$deadline->diffForHumans();
    }
}
