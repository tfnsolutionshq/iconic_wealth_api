<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects Paystack webhooks that are not signed with the platform secret key.
 */
class VerifyPaystackSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('services.paystack.secret_key');
        $signature = (string) $request->header('x-paystack-signature');

        if ($secret === '' || $signature === '') {
            return $this->reject();
        }

        $expected = hash_hmac('sha512', $request->getContent(), $secret);

        if (! hash_equals($expected, $signature)) {
            return $this->reject();
        }

        return $next($request);
    }

    private function reject(): Response
    {
        return response()->json([
            'success' => false,
            'message' => 'Invalid webhook signature.',
            'data' => null,
            'errors' => ['code' => ['invalid_webhook_signature']],
            'meta' => null,
        ], Response::HTTP_UNAUTHORIZED);
    }
}
