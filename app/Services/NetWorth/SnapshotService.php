<?php

namespace App\Services\NetWorth;

use App\Enums\PositionClassification;
use App\Enums\PositionPurpose;
use App\Models\FinancialPosition;
use App\Models\Household;
use App\Models\Valuation;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class SnapshotService
{
    public const STALE_AFTER_DAYS = 90;

    /**
     * @param  array{owner_user_id?: ?string, purpose?: ?string}  $filters
     * @return array<string, mixed>
     */
    public function forHousehold(Household $household, ?CarbonImmutable $asOf = null, array $filters = []): array
    {
        $asOf ??= CarbonImmutable::now();
        $staleBefore = $asOf->subDays(self::STALE_AFTER_DAYS)->toDateString();

        $positions = $this->positionsQuery($household, $filters)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->with(['valuations', 'owner'])
            ->get();

        $rows = $positions->map(function (FinancialPosition $position) use ($asOf) {
            $valuation = $this->latestValuation($position, $asOf);

            return [
                'position' => $position,
                'valuation' => $valuation,
                'amount' => $valuation?->amount ?? 0,
            ];
        });

        $totals = $this->totals($rows);

        $valued = $rows->pluck('valuation')->filter();
        $oldest = $valued->min(fn (Valuation $valuation) => $valuation->valued_at?->toDateString());
        $newest = $valued->max(fn (Valuation $valuation) => $valuation->valued_at?->toDateString());
        $staleCount = $valued
            ->filter(fn (Valuation $valuation) => $valuation->valued_at?->toDateString() < $staleBefore)
            ->count();

        $status = match (true) {
            $valued->isEmpty() => 'unknown',
            $staleCount > 0 => 'stale',
            default => 'current',
        };

        return [
            'calculated_at' => $asOf->toIso8601String(),
            'has_positions' => $positions->isNotEmpty(),
            ...$totals,
            'investable' => Money::format($totals['investable_cents']),
            'home_purchase' => Money::format($totals['home_purchase_cents']),
            'home_equity' => Money::format($totals['home_equity_cents']),
            'total_net_worth' => Money::format($totals['total_net_worth_cents']),
            'freshness' => [
                'oldest_valued_at' => $oldest,
                'newest_valued_at' => $newest,
                'stale_count' => $staleCount,
                'status' => $status,
                'label' => match ($status) {
                    'stale' => $staleCount === 1 ? '1 stale valuation' : "{$staleCount} stale valuations",
                    'current' => 'Valuations current',
                    default => 'No valuations yet',
                },
            ],
            'positions' => $rows->map(function (array $row) {
                /** @var FinancialPosition $position */
                $position = $row['position'];
                /** @var Valuation|null $valuation */
                $valuation = $row['valuation'];

                return [
                    'id' => $position->id,
                    'name' => $position->name,
                    'classification' => $position->classification->value,
                    'purpose' => $position->purpose->value,
                    'owner' => $position->owner?->name,
                    'amount' => $valuation ? Money::format($valuation->amount) : '—',
                    'amount_cents' => $valuation?->amount,
                    'valued_at' => $valuation?->valued_at?->toDateString(),
                ];
            })->values(),
        ];
    }

    /**
     * @param  iterable<array{position: FinancialPosition, amount: int}>  $rows
     * @return array{investable_cents: int, home_purchase_cents: int, home_equity_cents: int, total_net_worth_cents: int}
     */
    private function totals(iterable $rows): array
    {
        $investable = 0;
        $homePurchase = 0;
        $homeEquity = 0;
        $netWorth = 0;

        foreach ($rows as ['position' => $position, 'amount' => $amount]) {
            $purpose = PositionPurpose::from($position->getRawOriginal('purpose'));
            if ($position->classification === PositionClassification::Liability) {
                $debt = abs($amount);
                $netWorth -= $debt;
                if ($purpose === PositionPurpose::PrimaryResidence) {
                    $homeEquity -= $debt;
                }

                continue;
            }

            $netWorth += $amount;
            match ($purpose) {
                PositionPurpose::Investable => $investable += $amount,
                PositionPurpose::HomePurchase => $homePurchase += $amount,
                PositionPurpose::PrimaryResidence => $homeEquity += $amount,
                PositionPurpose::Other => null,
            };
        }

        return [
            'investable_cents' => $investable,
            'home_purchase_cents' => $homePurchase,
            'home_equity_cents' => $homeEquity,
            'total_net_worth_cents' => $netWorth,
        ];
    }

    /**
     * The most recent non-archived valuation on or before the as-of date, so
     * historical snapshots reconcile to the selected date.
     */
    private function latestValuation(FinancialPosition $position, CarbonImmutable $asOf): ?Valuation
    {
        return $position->valuations
            ->reject(fn (Valuation $valuation) => $valuation->archived)
            ->filter(fn (Valuation $valuation) => $valuation->valued_at !== null
                && $valuation->valued_at->toDateString() <= $asOf->toDateString())
            ->sortBy([
                ['valued_at', 'desc'],
                ['id', 'desc'],
            ])
            ->first();
    }

    /**
     * @param  array{owner_user_id?: ?string, purpose?: ?string}  $filters
     * @return Builder<FinancialPosition>
     */
    private function positionsQuery(Household $household, array $filters): Builder
    {
        return $household->financialPositions()->getQuery()
            ->where('archived', false)
            ->when(! empty($filters['owner_user_id']), fn ($q) => $q->where('owner_user_id', $filters['owner_user_id']))
            ->when(! empty($filters['purpose']), fn ($q) => $q->where('purpose', $filters['purpose']));
    }

    /**
     * A month-end net-worth trend for the last N months, preserving the
     * investable / home-equity / home-purchase distinctions at each point.
     *
     * @param  array{owner_user_id?: ?string, purpose?: ?string}  $filters
     * @return list<array{date: string, investable_cents: int, home_equity_cents: int, home_purchase_cents: int, total_net_worth_cents: int}>
     */
    public function history(Household $household, int $months = 12, array $filters = []): array
    {
        if ($months <= 0) {
            return [];
        }

        $lastMonth = CarbonImmutable::now()->startOfMonth();
        $firstMonth = $lastMonth->subMonths($months - 1);
        $positions = $this->positionsQuery($household, $filters)->get(['id', 'classification', 'purpose']);
        $valuations = $this->monthlyValuations(
            $positions->modelKeys(),
            $firstMonth->format('Y-m'),
            $lastMonth->addMonth()->toDateString(),
        );

        $amounts = [];
        $series = [];
        for ($month = $firstMonth; $month->lte($lastMonth); $month = $month->addMonth()) {
            $monthKey = $month->format('Y-m');
            $rows = [];
            foreach ($positions as $position) {
                $amount = $valuations[$position->id][$monthKey]['amount'] ?? $amounts[$position->id] ?? 0;
                $amounts[$position->id] = $amount;
                $rows[] = ['position' => $position, 'amount' => $amount];
            }

            $series[] = [
                'date' => $month->endOfMonth()->toDateString(),
                ...$this->totals($rows),
            ];
        }

        return $series;
    }

    /**
     * Earlier valuations compete for the first month so its opening value can carry forward.
     *
     * @param  array<int, int|string>  $positionIds
     * @return array<string, array<string, array{order: string, amount: int}>>
     */
    private function monthlyValuations(array $positionIds, string $firstMonth, string $afterLastMonth): array
    {
        if ($positionIds === []) {
            return [];
        }

        $valuations = Valuation::query()
            ->whereIn('financial_position_id', $positionIds)
            ->where('archived', false)
            ->whereNotNull('valued_at')
            ->select(['id', 'financial_position_id', 'valued_at', 'amount'])
            ->cursor();

        $latest = [];
        foreach ($valuations as $valuation) {
            $date = CarbonImmutable::parse($valuation->valued_at)->toDateString();
            if ($date >= $afterLastMonth) {
                continue;
            }

            $month = max($firstMonth, substr($date, 0, 7));
            $order = $date.$valuation->id;
            $positionId = $valuation->financial_position_id;

            if (strcmp($order, $latest[$positionId][$month]['order'] ?? '') > 0) {
                $latest[$positionId][$month] = ['order' => $order, 'amount' => $valuation->amount];
            }
        }

        return $latest;
    }
}
