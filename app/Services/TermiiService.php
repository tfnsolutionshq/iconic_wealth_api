<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin client around Termii's SMS API.
 */
final class TermiiService
{
    public function isConfigured(): bool
    {
        return config('services.sms.driver') === 'termii'
            && (string) config('services.termii.api_key') !== ''
            && (string) config('services.termii.base_url') !== '';
    }

    /**
     * Sends a text message, retrying once on the fallback route when Termii
     * rejects the primary one.
     *
     * Failures are logged without the message, which may carry a secure link.
     */
    public function send(string $phone, string $message): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        $channels = array_unique(array_filter([
            (string) config('services.termii.channel'),
            (string) config('services.termii.fallback_channel'),
        ]));

        foreach ($channels as $channel) {
            try {
                $response = Http::acceptJson()
                    ->timeout(15)
                    ->post(rtrim((string) config('services.termii.base_url'), '/').'/api/sms/send', [
                        'api_key' => config('services.termii.api_key'),
                        'to' => ltrim($phone, '+'),
                        'from' => config('services.termii.from'),
                        'sms' => $message,
                        'type' => 'plain',
                        'channel' => $channel,
                    ]);
            } catch (ConnectionException) {
                // The message may have gone out, so a second attempt could duplicate it
                Log::error('Termii is unreachable.', ['channel' => $channel]);

                return false;
            }

            if ($response->successful() && ($response->json('code') === 'ok' || filled($response->json('message_id')))) {
                return true;
            }

            Log::error('Termii rejected an SMS.', [
                'channel' => $channel,
                'status' => $response->status(),
                'reason' => $response->json('message'),
            ]);
        }

        return false;
    }
}
