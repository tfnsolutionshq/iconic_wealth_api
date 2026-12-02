<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Payments;

use App\Actions\Savings\ConfirmSavingsContributionAction;
use App\Actions\Wallet\ApplyTransferStatusAction;
use App\Actions\Wallet\ConfirmWalletFundingAction;
use App\Enums\SavingsContributionStatus;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\WalletFundingMismatchException;
use App\Http\Controllers\Controller;
use App\Models\SavingsContribution;
use App\Models\WalletTransaction;
use App\Models\WithdrawalRequest;
use App\Services\PaystackService;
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

    public function __invoke(
        Request $request,
        ConfirmSavingsContributionAction $action,
        ConfirmWalletFundingAction $walletAction,
        ApplyTransferStatusAction $transferAction,
    ): JsonResponse {
        $event = (string) $request->input('event');
        $data = $request->input('data');
        $data = is_array($data) ? $data : [];

        $reference = isset($data['reference']) ? (string) $data['reference'] : null;

        if ($event === 'charge.success' && $reference !== null) {
            // Savings contribution
            $contribution = SavingsContribution::query()
                ->where('reference', $reference)
                ->first();

            // Confirmed only for the amount that was asked for; anything else is left pending
            if ($contribution !== null
                && $contribution->status === SavingsContributionStatus::PENDING
                && PaystackService::chargeMatches($data, (string) $contribution->amount)) {
                $action->confirm($contribution, $reference, 'webhook');
            }

            // Wallet top-up
            $walletTx = WalletTransaction::query()
                ->where('reference', $reference)
                ->where('type', WalletTransactionType::TOPUP->value)
                ->first();

            if ($walletTx !== null && $walletTx->status === WalletTransactionStatus::PENDING) {
                try {
                    $walletAction->confirm($walletTx, $data, 'webhook');
                } catch (WalletFundingMismatchException) {
                    // Recorded in the audit log; a retry would not change the outcome
                }
            }
        }

        // The event only prompts a check with Paystack. If that check fails the
        // error response makes Paystack deliver the event again.
        if (str_starts_with($event, 'transfer.') && $reference !== null) {
            $withdrawal = WithdrawalRequest::query()->where('transfer_reference', $reference)->first();

            if ($withdrawal !== null) {
                $transferAction->execute($withdrawal, 'webhook');
            }
        }

        return $this->successResponse(message: 'Webhook received.');
    }
}
