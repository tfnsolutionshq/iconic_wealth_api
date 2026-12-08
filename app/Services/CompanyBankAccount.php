<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\PlatformSetting;

/**
 * The company account members send manual bank transfers to. Kept in the
 * platform settings so an administrator can change it without a deployment.
 */
final class CompanyBankAccount
{
    private const KEY = 'company_bank_account';

    /**
     * @return array{bank_name: string, account_number: string, account_name: string}|null
     *         null until an administrator has set every field
     */
    public function get(): ?array
    {
        $value = PlatformSetting::query()->where('key', self::KEY)->first()?->value;

        if (! is_array($value)) {
            return null;
        }

        $account = [
            'bank_name' => trim((string) ($value['bank_name'] ?? '')),
            'account_number' => trim((string) ($value['account_number'] ?? '')),
            'account_name' => trim((string) ($value['account_name'] ?? '')),
        ];

        return in_array('', $account, true) ? null : $account;
    }

    /**
     * @param  array{bank_name: string, account_number: string, account_name: string}  $account
     */
    public function set(array $account, string $actorId): void
    {
        PlatformSetting::query()->updateOrCreate(
            ['key' => self::KEY],
            [
                'value' => [
                    'bank_name' => trim($account['bank_name']),
                    'account_number' => trim($account['account_number']),
                    'account_name' => trim($account['account_name']),
                ],
                'updated_by_id' => $actorId,
            ]
        );
    }
}
