<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\PayoutAccountChangeStatus;
use App\Models\PayoutBankAccount;
use App\Models\PayoutBankAccountChangeRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayoutBankAccountChangeRequest>
 */
class PayoutBankAccountChangeRequestFactory extends Factory
{
    protected $model = PayoutBankAccountChangeRequest::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->member(),
            'payout_bank_account_id' => PayoutBankAccount::factory(),
            'current_bank_name' => 'Guaranty Trust Bank',
            'current_bank_code' => '058',
            'current_account_number' => '0123456789',
            'current_account_name' => 'JANE DOE',
            'new_bank_name' => 'Zenith Bank',
            'new_bank_code' => '057',
            'new_account_number' => '2001234567',
            'new_account_name' => 'JANE AMINU DOE',
            'reason' => 'Changed primary salary account to Zenith Bank.',
            'status' => PayoutAccountChangeStatus::PENDING,
        ];
    }
}
