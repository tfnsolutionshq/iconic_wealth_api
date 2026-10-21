<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\PayoutBankAccount;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayoutBankAccount>
 */
class PayoutBankAccountFactory extends Factory
{
    protected $model = PayoutBankAccount::class;

    public function definition(): array
    {
        return [
            'user_id' => User::factory()->member(),
            'bank_name' => 'Guaranty Trust Bank',
            'bank_code' => '058',
            'account_number' => '0123456789',
            'account_name' => 'JANE DOE',
            'currency' => 'NGN',
            'is_active' => true,
            'verified_at' => now(),
        ];
    }
}
