<?php

namespace App\Services\Canadian;

use App\Models\Account;
use App\Models\Household;
use App\Models\RegisteredAccountEvent;
use Illuminate\Database\Eloquent\Collection;

/**
 * Reads registered-programme events (never balances) to answer questions about a
 * single account: contributions in a year, HBP outstanding and required annual
 * repayment, and contribution room. Room is an estimate unless an authoritative
 * CRA override event supplies it. Each account belongs to one owner, so
 * individual contribution room is never combined across spouses (task #1257).
 */
class CanadianProgrammeService
{
    public const HBP_REPAYMENT_YEARS = 15;

    public const REGISTERED_TYPES = ['tfsa', 'rrsp', 'fhsa', 'resp', 'taxable_investment'];

    /**
     * Rough current-year annual limits (cents). These are estimates only until the
     * versioned assumptions catalogue (#1258) supplies effective-dated values.
     */
    public const ESTIMATED_LIMITS = [
        'tfsa' => 700000,
        'rrsp' => 3210000,
        'fhsa' => 800000,
        'resp' => 0,
        'taxable_investment' => 0,
    ];

    /**
     * The household's open registered and investment accounts, by name.
     *
     * @return Collection<int, Account>
     */
    public function registeredAccounts(Household $household): Collection
    {
        return $household->accounts()
            ->whereIn('type', self::REGISTERED_TYPES)
            ->where('archived', false)
            ->with('owner:id,name')
            ->orderBy('name')
            ->get();
    }

    /**
     * Contribution room for the year, using the estimated annual limit for the account type.
     *
     * @return array{amount: int, authoritative: bool, as_of: ?string}
     */
    public function estimatedRoom(Account $account, int $year): array
    {
        return $this->room($account, self::ESTIMATED_LIMITS[$account->type] ?? 0, $year);
    }

    public function contributions(Account $account, int $year): int
    {
        return (int) RegisteredAccountEvent::query()
            ->where('account_id', $account->id)
            ->where('type', 'contribution')
            ->where('plan_year', $year)
            ->sum('amount');
    }

    public function hbpWithdrawn(Account $account): int
    {
        return (int) RegisteredAccountEvent::query()
            ->where('account_id', $account->id)
            ->where('type', 'hbp_withdrawal')
            ->sum('amount');
    }

    public function hbpRepaid(Account $account): int
    {
        return (int) RegisteredAccountEvent::query()
            ->where('account_id', $account->id)
            ->where('type', 'hbp_repayment')
            ->sum('amount');
    }

    public function hbpOutstanding(Account $account): int
    {
        return $this->hbpWithdrawn($account) - $this->hbpRepaid($account);
    }

    public function hbpRequiredAnnualRepayment(Account $account): int
    {
        $withdrawn = $this->hbpWithdrawn($account);

        if ($withdrawn <= 0) {
            return 0;
        }

        return (int) ceil($withdrawn / self::HBP_REPAYMENT_YEARS);
    }

    public function roomOverride(Account $account, int $year): ?RegisteredAccountEvent
    {
        return RegisteredAccountEvent::query()
            ->where('account_id', $account->id)
            ->where('type', 'room_override')
            ->where('plan_year', $year)
            ->orderByDesc('as_of')
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * @return array{amount: int, authoritative: bool, as_of: ?string}
     */
    public function room(Account $account, int $annualLimit, int $year): array
    {
        $override = $this->roomOverride($account, $year);

        if ($override !== null) {
            return [
                'amount' => $override->amount,
                'authoritative' => true,
                'as_of' => $override->as_of?->toDateString(),
            ];
        }

        return [
            'amount' => $annualLimit - $this->contributions($account, $year),
            'authoritative' => false,
            'as_of' => null,
        ];
    }
}
