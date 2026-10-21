<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsStaff
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->isStaff()) {
            return $this->error();
        }

        return $next($request);
    }

    private function error(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'This action is restricted to staff accounts.',
            'data' => null,
            'errors' => ['code' => ['staff_only']],
            'meta' => null,
        ], Response::HTTP_FORBIDDEN);
    }
}
