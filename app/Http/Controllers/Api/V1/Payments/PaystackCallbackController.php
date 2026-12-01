<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Payments;

use App\Actions\Savings\ConfirmSavingsContributionAction;
use App\Actions\Wallet\ConfirmWalletFundingAction;
use App\Enums\SavingsContributionStatus;
use App\Enums\WalletTransactionStatus;
use App\Enums\WalletTransactionType;
use App\Exceptions\WalletFundingMismatchException;
use App\Http\Controllers\Controller;
use App\Models\SavingsContribution;
use App\Models\WalletTransaction;
use App\Services\PaystackService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Handles the browser redirect from Paystack after checkout.
 *
 * Verifies the transaction directly with Paystack's API, idempotently settles
 * any pending savings contribution or wallet top-up in the database, and then
 * redirects the member to the configured frontend result URL.
 */
class PaystackCallbackController extends Controller
{
    /**
     * Paystack transaction states that mean the payment will never settle.
     *
     * @var list<string>
     */
    private const FAILURE_STATES = ['failed', 'reversed', 'abandoned'];

    public function __invoke(
        Request $request,
        PaystackService $paystack,
        ConfirmSavingsContributionAction $confirmSavings,
        ConfirmWalletFundingAction $confirmWallet,
    ): RedirectResponse {
        $reference = $this->resolveReference($request);

        if ($reference !== null) {
            $this->settleReference($reference, $paystack, $confirmSavings, $confirmWallet);
        }

        return redirect()->away($this->buildRedirectUrl($request, $reference));
    }

    private function resolveReference(Request $request): ?string
    {
        $reference = $request->query('reference') ?? $request->query('trxref');

        if (! is_string($reference) || trim($reference) === '') {
            return null;
        }

        return trim($reference);
    }

    private function settleReference(
        string $reference,
        PaystackService $paystack,
        ConfirmSavingsContributionAction $confirmSavings,
        ConfirmWalletFundingAction $confirmWallet,
    ): void {
        $contribution = SavingsContribution::query()
            ->where('reference', $reference)
            ->first();

        $walletTx = $contribution === null
            ? WalletTransaction::query()
                ->where('reference', $reference)
                ->where('type', WalletTransactionType::TOPUP->value)
                ->first()
            : null;

        $pendingContribution = $contribution !== null && $contribution->status === SavingsContributionStatus::PENDING;
        $pendingWalletTx = $walletTx !== null && $walletTx->status === WalletTransactionStatus::PENDING;

        if (! $pendingContribution && ! $pendingWalletTx) {
            return;
        }

        try {
            $transaction = $paystack->verify($reference);
        } catch (Throwable) {
            return;
        }

        $state = is_string($transaction['status'] ?? null) ? $transaction['status'] : null;
        $gatewayReference = isset($transaction['reference']) ? (string) $transaction['reference'] : null;
        $paid = $transaction['amount'] ?? null;

        if ($pendingContribution && $contribution !== null) {
            if ($state === 'success') {
                if (is_numeric($paid) && (int) $paid === PaystackService::toSubunit((string) $contribution->amount)) {
                    $confirmSavings->confirm($contribution, $gatewayReference, 'callback');
                }
            } elseif (in_array($state, self::FAILURE_STATES, true)) {
                $confirmSavings->fail($contribution, $gatewayReference, 'callback');
            }
        }

        if ($pendingWalletTx && $walletTx !== null) {
            if ($state === 'success') {
                try {
                    $confirmWallet->confirm($walletTx, $transaction, 'callback');
                } catch (WalletFundingMismatchException) {
                    // Recorded in the audit log; the member is still redirected back
                }
            } elseif (in_array($state, self::FAILURE_STATES, true)) {
                $confirmWallet->fail($walletTx, $gatewayReference, 'callback');
            }
        }
    }

    private function buildRedirectUrl(Request $request, ?string $reference): string
    {
        $base = (string) (config('services.paystack.callback_url') ?: config('iconic.frontend.url', 'http://localhost:3000'));

        $params = array_filter([
            'trxref' => is_string($request->query('trxref')) ? $request->query('trxref') : $reference,
            'reference' => $reference,
        ], static fn (?string $value): bool => $value !== null && $value !== '');

        if ($params === []) {
            return $base;
        }

        $separator = str_contains($base, '?') ? '&' : '?';

        return $base.$separator.http_build_query($params);
    }
}

