<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\UpsertSavingsCycleAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpsertSavingsCycleRequest;
use App\Http\Resources\Admin\SavingsCycleResource;
use App\Models\SavingsCycle;
use App\Models\User;
use App\Support\Permissions;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SavingsCycleController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $this->authorize(Permissions::SAVINGS_SETTINGS_VIEW);

        $cycles = SavingsCycle::query()
            ->with(['createdBy', 'updatedBy'])
            ->orderByDesc('year')
            ->get();

        return $this->successResponse(
            data: SavingsCycleResource::collection($cycles)->resolve(),
            message: 'Savings cycles retrieved successfully.'
        );
    }

    public function show(Request $request, SavingsCycle $savingsCycle): JsonResponse
    {
        $this->authorize(Permissions::SAVINGS_SETTINGS_VIEW);

        $savingsCycle->load(['createdBy', 'updatedBy']);

        return $this->successResponse(
            data: (new SavingsCycleResource($savingsCycle))->resolve(),
            message: 'Savings cycle retrieved successfully.'
        );
    }

    public function upsert(UpsertSavingsCycleRequest $request, UpsertSavingsCycleAction $action): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $cycle = $action->execute($actor, $request->validated());

        return $this->successResponse(
            data: (new SavingsCycleResource($cycle))->resolve(),
            message: 'Savings cycle saved successfully.'
        );
    }
}
