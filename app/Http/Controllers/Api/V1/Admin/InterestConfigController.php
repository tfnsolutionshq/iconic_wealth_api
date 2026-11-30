<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\Interest\BuildInterestYearSummaryAction;
use App\Actions\Admin\Interest\CalculateInterestAction;
use App\Actions\Admin\Interest\TransitionInterestConfigAction;
use App\Actions\Admin\Interest\UpsertInterestConfigAction;
use App\Enums\InterestEntryStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Interest\ApproveInterestConfigRequest;
use App\Http\Requests\Admin\Interest\CalculateInterestRequest;
use App\Http\Requests\Admin\Interest\DeleteInterestConfigRequest;
use App\Http\Requests\Admin\Interest\GrantInterestExceptionRequest;
use App\Http\Requests\Admin\Interest\ListInterestConfigsRequest;
use App\Http\Requests\Admin\Interest\ListInterestEntriesRequest;
use App\Http\Requests\Admin\Interest\NotifyInterestMembersRequest;
use App\Http\Requests\Admin\Interest\RejectInterestConfigRequest;
use App\Http\Requests\Admin\Interest\ShowInterestYearRequest;
use App\Http\Requests\Admin\Interest\StoreInterestConfigRequest;
use App\Http\Requests\Admin\Interest\SubmitInterestConfigRequest;
use App\Http\Requests\Admin\Interest\UpdateInterestConfigRequest;
use App\Http\Resources\Admin\InterestConfigResource;
use App\Http\Resources\Admin\InterestEntryResource;
use App\Http\Resources\Admin\InterestYearMemberResource;
use App\Models\InterestConfig;
use App\Models\InterestEntry;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InterestConfigController extends Controller
{
    use ApiResponse;

    public function index(ListInterestConfigsRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $configs = InterestConfig::query()
            ->withEntryMetrics()
            ->with([
                'createdBy:id,first_name,last_name',
                'submittedBy:id,first_name,last_name',
                'reviewedBy:id,first_name,last_name',
                'selectedMembers:id,member_id,first_name,last_name,email',
                'ranges',
            ])
            ->when(isset($validated['status']), fn (Builder $q): Builder => $q->where('status', $validated['status']))
            ->when(isset($validated['year']), fn (Builder $q): Builder => $q->where('year', (int) $validated['year']))
            ->when(isset($validated['search']), function (Builder $q) use ($validated): Builder {
                $like = '%'.trim((string) $validated['search']).'%';

                return $q->where(function (Builder $q) use ($like): void {
                    $q->where('year', 'like', $like)
                        ->orWhere('status', 'like', $like)
                        ->orWhere('note', 'like', $like);
                });
            })
            ->orderByDesc('year')
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: InterestConfigResource::collection($configs->items())->resolve(),
            message: 'Interest configurations retrieved successfully.',
            meta: [
                'current_page' => $configs->currentPage(),
                'per_page'     => $configs->perPage(),
                'last_page'    => $configs->lastPage(),
                'total'        => $configs->total(),
            ],
        );
    }

    public function show(ListInterestConfigsRequest $request, InterestConfig $interestConfig): JsonResponse
    {
        $interestConfig->load([
            'createdBy:id,first_name,last_name',
            'submittedBy:id,first_name,last_name',
            'reviewedBy:id,first_name,last_name',
            'selectedMembers:id,member_id,first_name,last_name,email',
            'ranges',
        ])->loadEntryMetrics();

        return $this->successResponse(
            data: (new InterestConfigResource($interestConfig))->resolve(),
            message: 'Interest configuration retrieved successfully.'
        );
    }

    public function year(
        ShowInterestYearRequest $request,
        int $year,
        BuildInterestYearSummaryAction $summary
    ): JsonResponse {
        $config = InterestConfig::query()->where('year', $year)->firstOrFail();
        $validated = $request->validated();

        $members = $config->entries()
            ->with(['member:id,member_id,first_name,last_name', 'payout'])
            ->when(isset($validated['eligibility']), fn (Builder $q) => $q->where('status', $validated['eligibility']))
            ->when(isset($validated['status']), fn (Builder $q) => $q->whereHas(
                'payout',
                fn (Builder $payout) => $payout->where('status', $validated['status'])
            ))
            ->when(isset($validated['search']), function (Builder $q) use ($validated): void {
                // Every word must match, so a full name such as "Chidi Eze" finds the member
                foreach (preg_split('/\s+/', trim($validated['search'])) as $term) {
                    $like = '%'.$term.'%';

                    $q->whereHas('member', fn (Builder $member) => $member->where(
                        fn (Builder $member) => $member
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('member_id', 'like', $like)
                            ->orWhere('email', 'like', $like)
                    ));
                }
            })
            ->orderByDesc('total_contributions')
            ->orderBy('id')
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: $summary->execute($config) + [
                'members' => InterestYearMemberResource::collection($members->items())->resolve(),
            ],
            message: 'Interest details retrieved successfully.',
            meta: [
                'current_page' => $members->currentPage(),
                'per_page'     => $members->perPage(),
                'last_page'    => $members->lastPage(),
                'total'        => $members->total(),
            ],
        );
    }

    public function store(StoreInterestConfigRequest $request, UpsertInterestConfigAction $action): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $config = $action->create($actor, $request->validated());

        return $this->successResponse(
            data: (new InterestConfigResource($config))->resolve(),
            message: 'Interest configuration created.',
            code: Response::HTTP_CREATED
        );
    }

    public function update(
        UpdateInterestConfigRequest $request,
        InterestConfig $interestConfig,
        UpsertInterestConfigAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $config = $action->update($actor, $interestConfig, $request->validated());

        return $this->successResponse(
            data: (new InterestConfigResource($config))->resolve(),
            message: 'Interest configuration updated.'
        );
    }

    public function destroy(
        DeleteInterestConfigRequest $request,
        InterestConfig $interestConfig,
        UpsertInterestConfigAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $action->delete($actor, $interestConfig);

        return $this->successResponse(
            message: 'Interest configuration deleted.'
        );
    }

    public function calculate(
        CalculateInterestRequest $request,
        InterestConfig $interestConfig,
        CalculateInterestAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $entries = $action->execute($actor, $interestConfig);
        $freshConfig = $interestConfig->fresh('ranges');
        $progress = InterestConfigResource::stageProgress($freshConfig);

        return $this->successResponse(
            data: array_merge(
                $action->buildSummary($freshConfig, $entries),
                [
                    'current_stage'    => $progress['current_stage'],
                    'completed_stages' => $progress['completed_stages'],
                    'stages'           => $progress['stages'],
                    'wizard_stages'    => InterestConfigResource::wizardProgress($freshConfig),
                ]
            ),
            message: 'Interest calculation completed.'
        );
    }

    public function submit(
        SubmitInterestConfigRequest $request,
        InterestConfig $interestConfig,
        TransitionInterestConfigAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $config = $action->submit($actor, $interestConfig, $request->validated('note'));

        return $this->successResponse(
            data: (new InterestConfigResource($config))->resolve(),
            message: 'Configuration submitted for approval.'
        );
    }

    public function approve(
        ApproveInterestConfigRequest $request,
        InterestConfig $interestConfig,
        TransitionInterestConfigAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $config = $action->approve($actor, $interestConfig);

        return $this->successResponse(
            data: (new InterestConfigResource($config))->resolve(),
            message: 'Configuration approved. You can now create the payout batch.'
        );
    }

    public function reject(
        RejectInterestConfigRequest $request,
        InterestConfig $interestConfig,
        TransitionInterestConfigAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $config = $action->reject($actor, $interestConfig, (string) $request->validated('note'));

        return $this->successResponse(
            data: (new InterestConfigResource($config))->resolve(),
            message: 'Configuration returned to submitter.'
        );
    }

    public function entries(
        ListInterestEntriesRequest $request,
        InterestConfig $interestConfig,
        CalculateInterestAction $calculator
    ): JsonResponse {
        abort_if($interestConfig->calculation_run_at === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'No calculation has been run yet.');

        $validated = $request->validated();
        $paginated = $this->filteredEntriesQuery($interestConfig, $validated)
            ->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: [
                'summary' => $calculator->buildSummary($interestConfig),
                'entries' => InterestEntryResource::collection($paginated->items())->resolve(),
            ],
            message: 'Calculation entries retrieved.',
            meta: [
                'current_page' => $paginated->currentPage(),
                'per_page'     => $paginated->perPage(),
                'last_page'    => $paginated->lastPage(),
                'total'        => $paginated->total(),
            ],
        );
    }

    public function exportEntries(
        ListInterestEntriesRequest $request,
        InterestConfig $interestConfig
    ): StreamedResponse {
        abort_if($interestConfig->calculation_run_at === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'No calculation has been run yet.');

        $validated = $request->validated();
        $entries = $this->filteredEntriesQuery($interestConfig, $validated)->get();
        $filename = "iwh-interest-{$interestConfig->year}-preview.csv";

        return response()->streamDownload(function () use ($entries): void {
            $handle = fopen('php://output', 'w');
            if ($handle === false) {
                return;
            }

            fputcsv($handle, ['Member ID', 'Name', 'Contributions', 'Share of pool (%)', 'Interest', 'Eligibility']);

            foreach ($entries as $entry) {
                $isForfeited = $entry->status === InterestEntryStatus::FORFEITED;

                fputcsv($handle, [
                    $entry->member->member_id,
                    $entry->member->full_name,
                    (string) $entry->total_contributions,
                    $isForfeited ? '—' : number_format(round((float) $entry->share_percent, 3), 3),
                    (string) $entry->interest_amount,
                    $isForfeited ? ($entry->forfeiture_reason ?? 'Forfeited') : $entry->status->label(),
                ]);
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function grantException(
        GrantInterestExceptionRequest $request,
        InterestConfig $interestConfig,
        InterestEntry $entry,
        TransitionInterestConfigAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $result = $action->grantException($actor, $interestConfig, $entry);

        return $this->successResponse(
            data: [
                'entry'   => (new InterestEntryResource($result['entry']))->resolve(),
                'summary' => $result['summary'],
            ],
            message: 'Exception granted. Interest recalculated for member.'
        );
    }

    public function notifyMembers(
        NotifyInterestMembersRequest $request,
        InterestConfig $interestConfig,
        TransitionInterestConfigAction $action
    ): JsonResponse {
        /** @var User $actor */
        $actor = $request->user();
        $channels = $request->validated('channels') ?? ['in_app', 'email'];
        $result = $action->notifyMembers($actor, $interestConfig, $channels);

        return $this->successResponse(
            data: $result,
            message: 'Members notified.'
        );
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function filteredEntriesQuery(InterestConfig $interestConfig, array $filters): Builder
    {
        $status = $filters['status'] ?? 'all';
        $search = $filters['search'] ?? null;

        return $interestConfig->entries()
            ->getQuery()
            ->with('member:id,member_id,first_name,last_name,email')
            ->when(is_string($search) && trim($search) !== '', function (Builder $q) use ($search): void {
                $like = '%'.trim($search).'%';
                $q->whereHas('member', function (Builder $memberQuery) use ($like): void {
                    $memberQuery->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('member_id', 'like', $like)
                        ->orWhere('email', 'like', $like);
                });
            })
            ->when($status === 'late', function (Builder $q): void {
                $q->where('status', InterestEntryStatus::FORFEITED->value)
                    ->where('forfeiture_type', 'late');
            })
            ->when($status === 'missed', function (Builder $q): void {
                $q->where('status', InterestEntryStatus::FORFEITED->value)
                    ->where('forfeiture_type', 'missed');
            })
            ->when(
                in_array($status, [
                    InterestEntryStatus::ELIGIBLE->value,
                    InterestEntryStatus::FORFEITED->value,
                    InterestEntryStatus::EXCEPTION->value,
                ], true),
                fn (Builder $q): Builder => $q->where('status', $status)
            )
            ->orderByDesc('total_contributions');
    }
}
