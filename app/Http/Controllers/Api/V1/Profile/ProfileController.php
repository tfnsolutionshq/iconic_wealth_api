<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Profile;

use App\Actions\Profile\ChangePasswordAction;
use App\Actions\Profile\UpdateProfileAction;
use App\DataTransferObjects\Profile\UpdateProfileData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\ChangePasswordRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;

class ProfileController extends Controller
{
    use ApiResponse;

    public function update(UpdateProfileRequest $request, UpdateProfileAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $updated = $action->execute($user, UpdateProfileData::fromArray($request->validated()));

        return $this->successResponse(
            data: new UserResource($updated),
            message: 'Profile updated successfully.'
        );
    }

    public function changePassword(ChangePasswordRequest $request, ChangePasswordAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $action->execute($user, (string) $request->validated()['password']);

        return $this->successResponse(
            message: 'Password changed successfully. All other sessions have been signed out.'
        );
    }
}
