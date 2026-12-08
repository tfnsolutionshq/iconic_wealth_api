<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\BankTransferStatus;
use App\Models\BankTransferPayment;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<BankTransferPayment>
 */
class BankTransferPaymentFactory extends Factory
{
    protected $model = BankTransferPayment::class;

    public function definition(): array
    {
        return [
            'member_id' => User::factory()->member(),
            'narration_code' => Str::random(5),
            'amount' => '10000.00',
            'bank_name' => 'Access Bank',
            'account_number' => '0123456789',
            'account_name' => 'Iconic Wealth Hub',
            'status' => BankTransferStatus::PENDING,
        ];
    }
}
