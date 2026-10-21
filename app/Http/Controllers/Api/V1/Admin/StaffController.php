<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\Admin\AssignStaffRoleAction;
use App\Actions\Admin\CreateStaffAction;
use App\DataTransferObjects\Auth\CreateStaffData;
use App\Enums\UserType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AssignStaffRoleRequest;
use App\Http\Requests\Admin\CreateStaffRequest;
use App\Http\Requests\Admin\ListStaffRequest;
use App\Http\Resources\StaffResource;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class StaffController extends Controller
{
    use ApiResponse;

    public function index(ListStaffRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $query = User::query()
            ->staff()
            ->with('roles')
            ->when(
                isset($validated['search']),
                function (Builder $query) use ($validated): Builder {
                    $search = trim($validated['search']);
                    $like = '%'.$search.'%';

                    return $query->where(function (Builder $query) use ($like): void {
                        $query->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('phone', 'like', $like);
                    });
                }
            )
            ->latest();

        $staff = $query->paginate((int) ($validated['per_page'] ?? 15));

        return $this->successResponse(
            data: StaffResource::collection($staff->items())->resolve(),
            message: 'Staff retrieved successfully.',
            meta: [
                'current_page' => $staff->currentPage(),
                'per_page' => $staff->perPage(),
                'last_page' => $staff->lastPage(),
                'total' => $staff->total(),
            ]
        );
    }

    public function store(CreateStaffRequest $request, CreateStaffAction $action): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $staff = $action->execute($actor, CreateStaffData::fromArray($request->validated()));

        return $this->successResponse(
            data: new StaffResource($staff),
            message: 'Staff account created successfully.',
            code: Response::HTTP_CREATED
        );
    }

    public function assignRole(
        AssignStaffRoleRequest $request,
        User $staff,
        AssignStaffRoleAction $action
    ): JsonResponse {
        $this->ensureStaff($staff);

        /** @var User $actor */
        $actor = $request->user();

        $staff = $action->execute($actor, $staff, $request->validated('role'));

        return $this->successResponse(
            data: new StaffResource($staff),
            message: 'Staff role updated successfully.'
        );
    }

    private function ensureStaff(User $staff): void
    {
        abort_unless($staff->user_type === UserType::STAFF, Response::HTTP_NOT_FOUND);
    }
}
