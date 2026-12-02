<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\BankAccountVerificationFailedException;
use App\Exceptions\PaymentInitializationFailedException;
use App\Exceptions\PaymentVerificationFailedException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/**
 * Thin client around the Paystack Transactions API.
 *
 * Amounts are exchanged in the currency's lowest unit (kobo) and every call is
 * authenticated with the platform secret key.
 */
final class PaystackService
{
    /**
     * Create a hosted checkout for a payment.
     *
     * @return array<string, mixed> The Paystack transaction payload.
     */
    public function initialize(string $email, string $reference, string $amount): array
    {
        try {
            $response = Http::withToken($this->secretKey())
                ->acceptJson()
                ->post($this->baseUrl().'/transaction/initialize', array_filter([
                    'email' => $email,
                    'reference' => $reference,
                    'amount' => self::toSubunit($amount),
                    'currency' => 'NGN',
                    'callback_url' => $this->callbackUrl(),
                ]));
        } catch (ConnectionException) {
            throw new PaymentInitializationFailedException(
                'The payment gateway is currently unreachable. Please try again.'
            );
        }

        if (! $response->successful() || $response->json('status') !== true) {
            throw new PaymentInitializationFailedException(
                (string) ($response->json('message') ?: 'The payment could not be initialized. Please try again.')
            );
        }

        return $this->data($response->json('data'), initialization: true);
    }

    /**
     * Confirm the state of a transaction with Paystack.
     *
     * @return array<string, mixed> The Paystack transaction payload.
     */
    public function verify(string $reference): array
    {
        try {
            $response = Http::withToken($this->secretKey())
                ->acceptJson()
                ->get($this->baseUrl().'/transaction/verify/'.rawurlencode($reference));
        } catch (ConnectionException) {
            throw new PaymentVerificationFailedException(
                'The payment gateway is currently unreachable. Please try again.'
            );
        }

        if (! $response->successful() || $response->json('status') !== true) {
            throw new PaymentVerificationFailedException(
                (string) ($response->json('message') ?: 'The payment could not be verified. Please try again.')
            );
        }

        return $this->data($response->json('data'), initialization: false);
    }

    /**
     * The Naira balance available for transfers, in kobo.
     */
    public function availableBalance(): int
    {
        try {
            $response = $this->transferClient()->get($this->baseUrl().'/balance');
        } catch (ConnectionException) {
            throw new PaymentVerificationFailedException('The payment gateway is currently unreachable. Please try again.');
        }

        if (! $response->successful() || $response->json('status') !== true) {
            throw new PaymentVerificationFailedException(
                (string) ($response->json('message') ?: 'The Paystack balance could not be read.')
            );
        }

        foreach ((array) $response->json('data') as $entry) {
            if (($entry['currency'] ?? null) === 'NGN') {
                return (int) $entry['balance'];
            }
        }

        return 0;
    }

    /**
     * Register the bank account a transfer goes to. No money moves here.
     */
    public function createTransferRecipient(string $name, string $accountNumber, string $bankCode): string
    {
        try {
            $response = $this->transferClient()->post($this->baseUrl().'/transferrecipient', [
                'type' => 'nuban',
                'name' => $name,
                'account_number' => $accountNumber,
                'bank_code' => $bankCode,
                'currency' => 'NGN',
            ]);
        } catch (ConnectionException) {
            throw new PaymentInitializationFailedException('The payment gateway is currently unreachable. Please try again.');
        }

        $code = $response->json('data.recipient_code');

        if (! $response->successful() || $response->json('status') !== true || ! is_string($code) || $code === '') {
            throw new PaymentInitializationFailedException(
                (string) ($response->json('message') ?: 'Paystack did not accept the bank account.')
            );
        }

        return $code;
    }

    /**
     * Send money. Never retried: when the outcome is unclear the caller must
     * check with verifyTransfer() using the same reference.
     *
     * @return array{outcome: 'accepted'|'refused'|'unknown', data: array<string, mixed>, message: string}
     */
    public function initiateTransfer(string $reference, string $amount, string $recipientCode, string $reason): array
    {
        try {
            $response = $this->transferClient()->post($this->baseUrl().'/transfer', [
                'source' => 'balance',
                'amount' => self::toSubunit($amount),
                'currency' => 'NGN',
                'recipient' => $recipientCode,
                'reference' => $reference,
                'reason' => $reason,
            ]);
        } catch (ConnectionException) {
            return ['outcome' => 'unknown', 'data' => [], 'message' => 'The payment gateway did not respond.'];
        }

        $message = (string) $response->json('message');
        $data = $response->json('data');
        $data = is_array($data) ? $data : [];

        if ($response->successful() && $response->json('status') === true) {
            return ['outcome' => 'accepted', 'data' => $data, 'message' => $message];
        }

        $refused = $response->clientError() || ($response->successful() && $response->json('status') === false);

        return ['outcome' => $refused ? 'refused' : 'unknown', 'data' => $data, 'message' => $message];
    }

    /**
     * Ask Paystack what happened to a transfer.
     *
     * @return array<string, mixed>|null  null when Paystack has no transfer with this reference
     *
     * @throws PaymentVerificationFailedException when the answer cannot be obtained
     */
    public function verifyTransfer(string $reference): ?array
    {
        try {
            $response = $this->transferClient()->get($this->baseUrl().'/transfer/verify/'.rawurlencode($reference));
        } catch (ConnectionException) {
            throw new PaymentVerificationFailedException('The payment gateway is currently unreachable. Please try again.');
        }

        $message = (string) $response->json('message');

        if ($response->status() === 404
            || ($response->clientError() && str_contains(strtolower($message), 'not found'))) {
            return null;
        }

        if (! $response->successful() || $response->json('status') !== true) {
            throw new PaymentVerificationFailedException($message ?: 'The transfer could not be verified.');
        }

        return $this->data($response->json('data'), initialization: false);
    }

    /**
     * Resolve an account number with a specific bank code via Paystack.
     *
     * @return array{account_number: string, account_name: string, bank_id?: int}
     */
    public function resolveAccountNumber(string $accountNumber, string $bankCode): array
    {
        // Allow disabling live verification in development/testing via PAYSTACK_VERIFY_ACCOUNTS=false
        if (! $this->shouldVerifyAccounts()) {
            return [
                'account_number' => $accountNumber,
                'account_name' => 'TEST VERIFIED ACCOUNT',
                'bank_id' => 1,
            ];
        }

        try {
            $response = Http::withToken($this->secretKey())
                ->acceptJson()
                ->get($this->baseUrl().'/bank/resolve', [
                    'account_number' => $accountNumber,
                    'bank_code' => $bankCode,
                ]);
        } catch (ConnectionException) {
            throw new BankAccountVerificationFailedException(
                'The banking gateway is currently unreachable. Please try again.'
            );
        }

        if (! $response->successful() || $response->json('status') !== true) {
            $message = (string) ($response->json('message') ?: 'Could not resolve account details. Please verify your account number and bank.');

            // Paystack test mode enforces a strict daily limit of 3 live bank resolves on test keys.
            // When in non-production, automatically fall back to mock resolution so developers are not blocked.
            if (! app()->isProduction() && str_contains(strtolower($message), 'daily limit')) {
                return [
                    'account_number' => $accountNumber,
                    'account_name' => 'TEST VERIFIED ACCOUNT',
                    'bank_id' => 1,
                ];
            }

            throw new BankAccountVerificationFailedException($message);
        }

        $data = $response->json('data');
        if (! is_array($data) || empty($data['account_name'])) {
            throw new BankAccountVerificationFailedException(
                'The banking gateway returned an invalid account verification response.'
            );
        }

        return $data;
    }

    /**
     * Retrieve the list of supported Nigerian banks from Paystack.
     *
     * @return list<array<string, mixed>>
     */
    public function listBanks(): array
    {
        return Cache::remember('paystack_nigerian_banks', now()->addDay(), function (): array {
            try {
                $response = Http::withToken($this->secretKey())
                    ->acceptJson()
                    ->get($this->baseUrl().'/bank', [
                        'country' => 'nigeria',
                        'perPage' => 100,
                    ]);
            } catch (ConnectionException) {
                throw new BankAccountVerificationFailedException(
                    'The banking gateway is currently unreachable. Please try again.'
                );
            }

            if (! $response->successful() || $response->json('status') !== true) {
                throw new BankAccountVerificationFailedException(
                    (string) ($response->json('message') ?: 'Unable to fetch bank list.')
                );
            }

            $data = $response->json('data');

            return is_array($data) ? $data : [];
        });
    }

    /**
     * Look up the bank name for a given bank code.
     */
    public function findBankName(string $bankCode): string
    {
        if ($bankCode === '001') {
            return 'Paystack Test Bank';
        }

        $banks = $this->listBanks();
        foreach ($banks as $bank) {
            if (($bank['code'] ?? null) === $bankCode) {
                return (string) ($bank['name'] ?? $bankCode);
            }
        }

        return 'Bank ('.$bankCode.')';
    }

    public function shouldVerifyAccounts(): bool
    {
        // Mock account names must never reach production, where money is sent to them
        return app()->isProduction() || (bool) config('services.paystack.verify_accounts', true);
    }

    /**
     * Whether a successful charge is for the amount we asked for, in Naira.
     *
     * When the Paystack account makes the customer bear the transaction fee, the
     * total charged (`amount`) is higher than what we asked for. The amount we
     * asked for is `requested_amount`, so that is what must match; the customer
     * can never have paid less than it.
     *
     * @param  array<string, mixed>  $transaction  Paystack's data for the charge
     */
    public static function chargeMatches(array $transaction, string $expectedAmount): bool
    {
        $expected = self::toSubunit($expectedAmount);
        $paid = $transaction['amount'] ?? null;
        $requested = $transaction['requested_amount'] ?? null;
        $fees = $transaction['fees'] ?? 0;

        if (! is_numeric($paid) || ($transaction['currency'] ?? null) !== 'NGN') {
            return false;
        }

        if (is_numeric($requested)) {
            return (int) $requested === $expected && (int) $paid >= $expected;
        }

        // Older payloads without requested_amount: the total, or the total less the fee
        return (int) $paid === $expected
            || (is_numeric($fees) && (int) $paid - (int) $fees === $expected);
    }

    /**
     * Convert a major-unit amount (e.g. 15100.00) to the gateway subunit (kobo).
     */
    public static function toSubunit(string $amount): int
    {
        return (int) bcmul(bcadd($amount, '0', 2), '100', 0);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(mixed $data, bool $initialization): array
    {
        if (! is_array($data)) {
            throw $initialization
                ? new PaymentInitializationFailedException('The payment gateway returned an unexpected response.')
                : new PaymentVerificationFailedException('The payment gateway returned an unexpected response.');
        }

        return $data;
    }

    private function transferClient(): PendingRequest
    {
        return Http::withToken($this->secretKey())
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(30);
    }

    private function secretKey(): string
    {
        return (string) config('services.paystack.secret_key');
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.paystack.base_url', 'https://api.paystack.co'), '/');
    }

    private function callbackUrl(): ?string
    {
        if (Route::has('payments.paystack.callback')) {
            return route('payments.paystack.callback');
        }

        $configured = config('services.paystack.callback_url');

        return is_string($configured) && $configured !== '' ? $configured : null;
    }
}
