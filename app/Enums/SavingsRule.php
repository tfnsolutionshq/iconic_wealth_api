<?php

declare(strict_types=1);

namespace App\Enums;

use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The configurable savings rules of the cooperative savings cycle.
 *
 * Each rule declares its own validation, normalisation and default value so
 * that the settings endpoints stay generic and no rule-specific branching
 * leaks into controllers or actions.
 */
enum SavingsRule: string
{
    case MINIMUM_PER_PAYMENT = 'minimum_per_payment';
    case MID_YEAR_JOINING_CUTOFF = 'mid_year_joining_cutoff';
    case PAYOUT_DATE = 'payout_date';
    case PLATFORM_CHARGE_PER_PAYMENT = 'platform_charge_per_payment';

    /**
     * @var list<string>
     */
    public const MONTHS = [
        'January',
        'February',
        'March',
        'April',
        'May',
        'June',
        'July',
        'August',
        'September',
        'October',
        'November',
        'December',
    ];

    public function label(): string
    {
        return match ($this) {
            self::MINIMUM_PER_PAYMENT => 'Minimum per payment',
            self::MID_YEAR_JOINING_CUTOFF => 'Mid-year joining cut-off',
            self::PAYOUT_DATE => 'Payout date',
            self::PLATFORM_CHARGE_PER_PAYMENT => 'Platform charge per payment',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::MINIMUM_PER_PAYMENT => 'The least amount a member may pay for a savings month. Applies to months that have not started yet.',
            self::MID_YEAR_JOINING_CUTOFF => 'Members approved after this month do not save in the current cycle; their savings start the following January.',
            self::PAYOUT_DATE => 'The date the cycle is paid out. Members are notified on or before this date.',
            self::PLATFORM_CHARGE_PER_PAYMENT => 'The platform charge deducted from every savings payment.',
        };
    }

    public function type(): SavingsRuleType
    {
        return match ($this) {
            self::MINIMUM_PER_PAYMENT, self::PLATFORM_CHARGE_PER_PAYMENT => SavingsRuleType::AMOUNT,
            self::MID_YEAR_JOINING_CUTOFF => SavingsRuleType::MONTH,
            self::PAYOUT_DATE => SavingsRuleType::DATE,
        };
    }

    public function default(): string
    {
        return match ($this) {
            self::MINIMUM_PER_PAYMENT => $this->defaultMinimumAmount(),
            self::MID_YEAR_JOINING_CUTOFF => 'September',
            self::PAYOUT_DATE => '2027-12-14',
            self::PLATFORM_CHARGE_PER_PAYMENT => '100.00',
        };
    }

    private function defaultMinimumAmount(): string
    {
        $configured = config('iconic.savings.default_minimum_amount', '10000.00');
        $value = is_numeric($configured) && bccomp((string) $configured, '0', 2) > 0
            ? (string) $configured
            : '10000.00';

        return bcadd($value, '0', 2);
    }

    /**
     * @return list<mixed>
     */
    public function validationRules(): array
    {
        return match ($this->type()) {
            SavingsRuleType::AMOUNT => ['numeric', 'gt:0', 'max:1000000000'],
            SavingsRuleType::MONTH => [Rule::in(self::MONTHS)],
            SavingsRuleType::DATE => ['date'],
        };
    }

    /**
     * Normalise a raw input value into the canonical stored representation.
     * Invalid input is returned untouched so that validation reports the error.
     */
    public function normalize(string $value): string
    {
        $value = trim($value);

        return match ($this->type()) {
            SavingsRuleType::AMOUNT => is_numeric($value) ? bcadd($value, '0', 2) : $value,
            SavingsRuleType::MONTH => self::normalizeMonth($value),
            SavingsRuleType::DATE => self::normalizeDate($value),
        };
    }

    private static function normalizeMonth(string $value): string
    {
        $normalised = ucfirst(strtolower($value));

        return in_array($normalised, self::MONTHS, true) ? $normalised : $value;
    }

    private static function normalizeDate(string $value): string
    {
        try {
            return Carbon::parse($value)->toDateString();
        } catch (Throwable) {
            return $value;
        }
    }
}
