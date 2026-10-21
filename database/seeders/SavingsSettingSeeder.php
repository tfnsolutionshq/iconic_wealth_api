<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\SavingsRule;
use App\Models\SavingsSetting;
use Illuminate\Database\Seeder;

class SavingsSettingSeeder extends Seeder
{
    public function run(): void
    {
        foreach (SavingsRule::cases() as $rule) {
            SavingsSetting::query()->firstOrCreate(
                ['rule' => $rule->value],
                ['value' => $rule->default()],
            );
        }
    }
}
