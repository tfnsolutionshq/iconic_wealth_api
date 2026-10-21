<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Payments;

use App\Actions\Savings\ConfirmSavingsContributionAction;
use App\Actions\Wallet\ConfirmWalletFundingAction;
use App\Enums\SavingsContributionStatus;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Http\Controllers\Controller;
use App\Models\SavingsContribution;
use App\Models\WalletTransaction;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receives Paystack payment events. The request is already authenticated by
 * the VerifyPaystackSignature middleware; handling is idempotent so retries
 * never credit a member twice.
 */
class PaystackWebhookController extends Controller
{
    use ApiResponse;

    public function __invoke(Request $request, ConfirmSavingsContributionAction $action, ConfirmWalletFundingAction $walletAction): JsonResponse
    {
        $event = (string) $request->input('event');
        $data = $request->input('data');
        $data = is_array($data) ? $data : [];

        $reference = isset($data['reference']) ? (string) $data['reference'] : null;

        if ($event === 'charge.success' && $reference !== null) {
            // Savings contribution
            $contribution = SavingsContribution::query()
                ->where('reference', $reference)
                ->first();

            if ($contribution !== null && $contribution->status === SavingsContributionStatus::PENDING) {
                $action->confirm($contribution, $reference, 'webhook');
            }

            // Wallet top-up
            $walletTx = WalletTransaction::query()
                ->where('reference', $reference)
                ->where('type', WalletTransactionType::TOPUP->value)
                ->first();

            if ($walletTx !== null && $walletTx->status === WalletTransactionStatus::PENDING) {
                $walletAction->confirm($walletTx, $reference, 'webhook');
            }
        }

        return $this->successResponse(message: 'Webhook received.');
    }
}
