<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Auth;

use App\Actions\Auth\CompleteMemberRegistrationAction;
use App\Actions\Auth\RegisterMemberAction;
use App\Actions\Auth\ResendMemberVerificationCodeAction;
use App\Actions\Auth\VerifyMemberEmailAction;
use App\DataTransferObjects\Auth\CompleteMemberRegistrationData;
use App\DataTransferObjects\Auth\RegisterMemberData;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\CompleteMemberRegistrationRequest;
use App\Http\Requests\Auth\RegisterMemberRequest;
use App\Http\Requests\Auth\ResendMemberVerificationCodeRequest;
use App\Http\Requests\Auth\VerifyMemberEmailRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

class MemberRegistrationController extends Controller
{
    use ApiResponse;

    public function register(RegisterMemberRequest $request, RegisterMemberAction $action): JsonResponse
    {
        $result = $action->execute(RegisterMemberData::fromArray($request->validated()));

        return $this->successResponse(
            data: [
                'user' => new UserResource($result['user']),
                'verification' => [
                    'expires_at' => $result['expires_at']->toIso8601String(),
                    'resend_available_in_seconds' => (int) config('iconic.verification.resend_cooldown_seconds', 60),
                ],
            ],
            message: 'Registration started. A verification code has been sent to your email.',
            code: Response::HTTP_CREATED
        );
    }

    public function verifyEmail(VerifyMemberEmailRequest $request, VerifyMemberEmailAction $action): JsonResponse
    {
        $validated = $request->validated();
        $result = $action->execute($validated['email'], $validated['code']);

        return $this->successResponse(
            data: [
                'user' => new UserResource($result['user']),
                'token' => $result['token'],
                'token_type' => 'Bearer',
                'expires_at' => $result['expires_at']?->toIso8601String(),
                'next_step' => 'Complete your registration by providing your next of kin details and password.',
            ],
            message: 'Email verified successfully.'
        );
    }

    public function resendCode(
        ResendMemberVerificationCodeRequest $request,
        ResendMemberVerificationCodeAction $action
    ): JsonResponse {
        $result = $action->execute($request->validated('email'));

        return $this->successResponse(
            data: $result === null ? null : [
                'expires_at' => $result['expires_at']->toIso8601String(),
            ],
            message: 'If the email is registered and awaiting verification, a new code has been sent.'
        );
    }

    public function complete(CompleteMemberRegistrationRequest $request, CompleteMemberRegistrationAction $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $member = $action->execute(
            $user,
            CompleteMemberRegistrationData::fromArray($request->validated())
        );

        return $this->successResponse(
            data: ['user' => new UserResource($member)],
            message: 'Registration completed successfully. Your account is awaiting administrator approval.'
        );
    }
}
