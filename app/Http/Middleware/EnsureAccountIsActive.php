<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $this->error('Unauthenticated.', Response::HTTP_UNAUTHORIZED);
        }

        if (! $user->isActive()) {
            return $this->error(
                'Your account is not active. Please contact support.',
                Response::HTTP_FORBIDDEN,
                'account_not_active'
            );
        }

        return $next($request);
    }

    private function error(string $message, int $status, ?string $code = null): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => null,
            'errors' => $code === null ? null : ['code' => [$code]],
            'meta' => null,
        ], $status);
    }
}
