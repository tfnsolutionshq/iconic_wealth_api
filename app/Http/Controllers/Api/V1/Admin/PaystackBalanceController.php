<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ViewPaystackBalanceRequest;
use App\Services\PaystackService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;

/**
 * The money available to pay withdrawals, as Paystack reports it.
 */
class PaystackBalanceController extends Controller
{
    use ApiResponse;

    public function __invoke(ViewPaystackBalanceRequest $request, PaystackService $paystack): JsonResponse
    {
        $kobo = $paystack->availableBalance();

        return $this->successResponse(
            data: [
                'currency' => 'NGN',
                'balance' => bcdiv((string) $kobo, '100', 2),
                'balance_kobo' => $kobo,
            ],
            message: 'Paystack balance retrieved successfully.',
        );
    }
}
