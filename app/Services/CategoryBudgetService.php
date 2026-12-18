<?php

namespace App\Services;

use App\Models\Category;
use App\Models\CategoryBudgetMove;
use App\Models\CategoryBudgetPlan;
use App\Models\CategoryGroup;
use App\Models\CategoryRolloverSetting;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as ModelCollection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

/**
 * @phpstan-type BudgetSummary array{planned_amount: int, activity: int, carryover: int, opening_balance: int, available: int, rollover_enabled: bool}
 * @phpstan-type BudgetRow array{id: string, name: string, direction: ?string, planned_amount: int, activity: int, carryover: int, opening_balance: int, available: int, rollover_enabled: bool}
 * @phpstan-type DirectionTotals array{planned: int, activity: int, available: int}
 */
class CategoryBudgetService
{
    /**
     * The categories the dashboard and reports budget against: unarchived, in an income or expense group.
     *
     * @return HasMany<Category, Household>
     */
    public function budgetCategoriesQuery(Household $household): HasMany
    {
        return $household->categories()
            ->where('archived', false)
            ->whereHas('group', fn ($query) => $query->whereIn('direction', ['income', 'expense']))
            ->with('group:id,direction');
    }

    /**
     * One row per category with its figures for the month, in cents.
     *
     * @param  Collection<int, Category>  $categories
     * @return Collection<int, covariant BudgetRow>
     */
    public function monthRows(Collection $categories, int $year, int $month): Collection
    {
        $summaries = $this->summariesForMonth($categories, $year, $month);

        return $categories->map(fn (Category $category): array => [
            'id' => $category->id,
            'name' => $category->name,
            'direction' => $category->group?->direction,
            ...$summaries[$category->id],
        ]);
    }

    /**
     * @param  Collection<int, covariant array{direction: ?string, planned_amount: int, activity: int, available: int}>  $rows
     * @return array{income: DirectionTotals, expense: DirectionTotals}
     */
    public function directionTotals(Collection $rows): array
    {
        $totals = fn (string $direction): array => [
            'planned' => (int) $rows->where('direction', $direction)->sum('planned_amount'),
            'activity' => (int) $rows->where('direction', $direction)->sum('activity'),
            'available' => (int) $rows->where('direction', $direction)->sum('available'),
        ];

        return ['income' => $totals('income'), 'expense' => $totals('expense')];
    }

    /**
     * Unarchived groups with their unarchived categories, in the plan page's order.
     *
     * @return ModelCollection<int, CategoryGroup>
     */
    public function planGroups(Household $household): ModelCollection
    {
        return $household->categoryGroups()
            ->where('archived', false)
            ->with(['categories' => function ($query): void {
                $query->where('archived', false)->with('group:id,direction')->orderBy('sort_order')->orderBy('name');
            }])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    /**
     * Money still to be given a job this month: the larger of planned and received income, less planned expenses.
     */
    public static function leftToBudget(int $incomePlanned, int $incomeReceived, int $expensePlanned): int
    {
        return max($incomePlanned, $incomeReceived) - $expensePlanned;
    }

    /**
     * @return BudgetSummary
     */
    public function summaryForMonth(Category $category, int $year, int $month): array
    {
        return $this->summariesForMonth(collect([$category]), $year, $month)[$category->id];
    }

    /**
     * @param  Collection<int, Category>  $categories
     * @return array<string, BudgetSummary>
     */
    public function summariesForMonth(Collection $categories, int $year, int $month): array
    {
        $targetMonth = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth();
        (new ModelCollection($categories->all()))->loadMissing('group');

        $summaries = [];
        foreach ($categories->groupBy('household_id') as $householdCategories) {
            $startingMonths = [];
            foreach ($householdCategories as $category) {
                $summaries[$category->id] = $this->emptySummary();
                if (! $category->isBudgetable()) {
                    continue;
                }

                $startingMonth = CarbonImmutable::parse($category->starting_month ?? $category->created_at)->startOfMonth();
                if ($startingMonth->lte($targetMonth)) {
                    $startingMonths[$category->id] = $startingMonth;
                }
            }

            if ($startingMonths === []) {
                continue;
            }

            $categoryIds = array_keys($startingMonths);
            $householdId = $householdCategories->first()?->household_id;
            $endDate = $targetMonth->toDateString();
            $nextMonth = $targetMonth->addMonth()->toDateString();

            $plans = CategoryBudgetPlan::query()
                ->whereIn('category_id', $categoryIds)
                ->whereDate('effective_month', '<=', $endDate)
                ->orderBy('effective_month')
                ->get(['category_id', 'effective_month', 'planned_amount'])
                ->groupBy('category_id');

            $rolloverSettings = CategoryRolloverSetting::query()
                ->whereIn('category_id', $categoryIds)
                ->whereDate('effective_month', '<=', $endDate)
                ->orderBy('effective_month')
                ->get(['category_id', 'effective_month', 'enabled'])
                ->groupBy('category_id');

            $replayStarts = [];
            foreach ($startingMonths as $categoryId => $startingMonth) {
                $replayStarts[$categoryId] = $this->replayStart(
                    $startingMonth,
                    $targetMonth,
                    $rolloverSettings->get($categoryId)?->all() ?? [],
                );
            }

            $startDate = min($replayStarts)->toDateString();
            $activityStarts = [];
            foreach ($replayStarts as $categoryId => $replayStart) {
                $activityStarts[$replayStart->lt($targetMonth) ? $startDate : $endDate][] = $categoryId;
            }
            $activity = $this->monthlyActivity($householdId, $activityStarts, $nextMonth);
            $moves = $this->monthlyMoves($householdId, $categoryIds, $startDate, $endDate);

            foreach ($householdCategories as $category) {
                if (isset($startingMonths[$category->id])) {
                    $summaries[$category->id] = $this->calculateSummary(
                        $category,
                        $startingMonths[$category->id],
                        $replayStarts[$category->id],
                        $targetMonth,
                        array_values($plans->get($category->id)?->all() ?? []),
                        array_values($rolloverSettings->get($category->id)?->all() ?? []),
                        $activity[$category->id] ?? [],
                        $moves[$category->id] ?? [],
                    );
                }
            }
        }

        return $summaries;
    }

    public function planForMonth(Category $category, int $year, int $month): int
    {
        return $this->summaryForMonth($category, $year, $month)['planned_amount'];
    }

    public function availableForMonth(Category $category, int $year, int $month): int
    {
        return $this->summaryForMonth($category, $year, $month)['available'];
    }

    public function wouldWorsenIncomeForecastShortfall(
        Category $category,
        int $amount,
        int $year,
        int $month,
        bool $applyToFutureMonths,
    ): bool {
        if ($category->group?->direction !== 'expense') {
            return false;
        }

        $effectiveMonth = CarbonImmutable::createFromDate($year, $month, 1)->startOfMonth();
        $effectiveDate = $effectiveMonth->toDateString();
        $categories = Category::query()
            ->where('household_id', $category->household_id)
            ->where('archived', false)
            ->where('kind', 'standard')
            ->whereHas('group', fn ($query) => $query
                ->where('archived', false)
                ->whereIn('direction', ['income', 'expense']))
            ->with('group:id,direction')
            ->get(['id', 'household_id', 'category_group_id', 'starting_month', 'created_at']);

        if (! $categories->contains('id', $category->id)) {
            $categories->push($category->loadMissing('group'));
        }

        $categoryIds = $categories->modelKeys();
        $plans = CategoryBudgetPlan::query()
            ->whereIn('category_id', $categoryIds)
            ->orderBy('effective_month')
            ->get(['category_id', 'effective_month', 'planned_amount'])
            ->groupBy('category_id')
            ->map(fn (Collection $categoryPlans): Collection => $categoryPlans->values());

        $candidateMonths = collect([$effectiveDate]);
        if ($applyToFutureMonths) {
            $candidateMonths = $candidateMonths
                ->merge($plans->flatten(1)
                    ->map(fn (CategoryBudgetPlan $plan): string => CarbonImmutable::parse($plan->effective_month)->toDateString())
                    ->filter(fn (string $date): bool => $date > $effectiveDate))
                ->merge($categories
                    ->map(fn (Category $item): string => CarbonImmutable::parse($item->starting_month ?? $item->created_at)->startOfMonth()->toDateString())
                    ->filter(fn (string $date): bool => $date > $effectiveDate))
                ->unique()
                ->sort()
                ->values();
        }

        $planIndexes = $categories->mapWithKeys(fn (Category $item): array => [$item->id => 0])->all();
        $plannedAmounts = $categories->mapWithKeys(fn (Category $item): array => [$item->id => 0])->all();
        $incomeStartingMonths = [];
        foreach ($categories as $budgetCategory) {
            if ($budgetCategory->group?->direction !== 'income') {
                continue;
            }

            $startingMonth = CarbonImmutable::parse($budgetCategory->starting_month ?? $budgetCategory->created_at)->startOfMonth();
            $incomeStartingMonths[$startingMonth->toDateString()][] = $budgetCategory->id;
        }

        $incomeActivity = $incomeStartingMonths === [] ? [] : $this->monthlyActivity(
            $category->household_id,
            $incomeStartingMonths,
            CarbonImmutable::parse($candidateMonths->last())->addMonth()->toDateString(),
        );

        foreach ($candidateMonths as $candidateMonth) {
            $candidateDate = CarbonImmutable::parse($candidateMonth);
            $monthKey = $candidateDate->format('Y-m');
            $incomeForecast = 0;
            $incomeReceived = 0;
            $existingExpenses = 0;
            $proposedExpenses = 0;

            foreach ($categories as $budgetCategory) {
                $categoryPlans = $plans->get($budgetCategory->id, collect());
                $planIndex = $planIndexes[$budgetCategory->id];

                while (isset($categoryPlans[$planIndex])
                    && CarbonImmutable::parse($categoryPlans[$planIndex]->effective_month)->toDateString() <= $candidateMonth) {
                    $plannedAmounts[$budgetCategory->id] = (int) $categoryPlans[$planIndex]->planned_amount;
                    $planIndex++;
                }

                $planIndexes[$budgetCategory->id] = $planIndex;
                $startingMonth = CarbonImmutable::parse($budgetCategory->starting_month ?? $budgetCategory->created_at)->startOfMonth();
                if ($startingMonth->gt($candidateDate)) {
                    continue;
                }

                $plannedAmount = $plannedAmounts[$budgetCategory->id];
                if ($budgetCategory->group?->direction === 'income') {
                    $incomeForecast += $plannedAmount;
                    $incomeReceived += (int) ($incomeActivity[$budgetCategory->id][$monthKey] ?? 0);

                    continue;
                }

                $existingExpenses += $plannedAmount;
                $proposedAmount = $plannedAmount;
                if ($budgetCategory->id === $category->id
                    && ($applyToFutureMonths || $candidateMonth === $effectiveDate)) {
                    $proposedAmount = $amount;
                }

                $proposedExpenses += $proposedAmount;
            }

            $incomeCapacity = max($incomeForecast, $incomeReceived);
            $existingShortfall = max(0, $existingExpenses - $incomeCapacity);
            $proposedShortfall = max(0, $proposedExpenses - $incomeCapacity);
            if ($proposedShortfall > $existingShortfall) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<string>>  $categoriesByStart
     * @return array<string, array<string, int>>
     */
    private function monthlyActivity(?int $householdId, array $categoriesByStart, string $nextMonth): array
    {
        $transactionQuery = Transaction::query()
            ->where('household_id', $householdId)
            ->where('is_split', false)
            ->whereNull('transfer_pair_id')
            ->selectRaw('category_id, date, SUM(amount) as amount')
            ->groupBy('category_id', 'date')
            ->toBase();

        $splitQuery = TransactionSplit::query()
            ->join('transactions', 'transactions.id', '=', 'transaction_splits.transaction_id')
            ->where('transactions.household_id', $householdId)
            ->whereNull('transactions.transfer_pair_id')
            ->selectRaw('transaction_splits.category_id, transactions.date, SUM(transaction_splits.amount) as amount')
            ->groupBy('transaction_splits.category_id', 'transactions.date')
            ->toBase();

        $transactions = $this->activityInRange($transactionQuery, 'category_id', 'date', $categoriesByStart, $nextMonth)->get();
        $splits = $this->activityInRange($splitQuery, 'transaction_splits.category_id', 'transactions.date', $categoriesByStart, $nextMonth)->get();

        $activity = [];
        foreach ($transactions->concat($splits) as $row) {
            $month = substr($row->date, 0, 7);
            $activity[$row->category_id][$month] = ($activity[$row->category_id][$month] ?? 0) + (int) $row->amount;
        }

        return $activity;
    }

    /**
     * @param  array<string, list<string>>  $categoriesByStart
     */
    private function activityInRange(QueryBuilder $query, string $categoryColumn, string $dateColumn, array $categoriesByStart, string $nextMonth): QueryBuilder
    {
        return $query->where($dateColumn, '<', $nextMonth)
            ->where(function (QueryBuilder $query) use ($categoryColumn, $dateColumn, $categoriesByStart): void {
                foreach ($categoriesByStart as $startDate => $categoryIds) {
                    $query->orWhere(fn (QueryBuilder $range) => $range
                        ->whereIn($categoryColumn, $categoryIds)
                        ->where($dateColumn, '>=', $startDate));
                }
            });
    }

    /**
     * @param  list<string>  $categoryIds
     * @return array<string, array<string, int>>
     */
    private function monthlyMoves(?int $householdId, array $categoryIds, string $startDate, string $endDate): array
    {
        $moves = CategoryBudgetMove::query()
            ->where('household_id', $householdId)
            ->whereDate('effective_month', '>=', $startDate)
            ->whereDate('effective_month', '<=', $endDate)
            ->whereColumn('from_category_id', '<>', 'to_category_id')
            ->where(function ($query) use ($categoryIds): void {
                $query->whereIn('to_category_id', $categoryIds)
                    ->orWhereIn('from_category_id', $categoryIds);
            })
            ->get(['effective_month', 'from_category_id', 'to_category_id', 'amount']);

        $monthlyMoves = [];
        foreach ($moves as $move) {
            $month = CarbonImmutable::parse($move->effective_month)->format('Y-m');
            $monthlyMoves[$move->to_category_id][$month] = ($monthlyMoves[$move->to_category_id][$month] ?? 0) + $move->amount;
            $monthlyMoves[$move->from_category_id][$month] = ($monthlyMoves[$move->from_category_id][$month] ?? 0) - $move->amount;
        }

        return $monthlyMoves;
    }

    /**
     * Only a continuous run of rollover-enabled months can carry into the target month.
     *
     * @param  array<int, CategoryRolloverSetting>  $rolloverSettings
     */
    private function replayStart(CarbonImmutable $startingMonth, CarbonImmutable $targetMonth, array $rolloverSettings): CarbonImmutable
    {
        $replayStart = $targetMonth;
        $previousMonth = $targetMonth->subMonth()->toDateString();

        foreach (array_reverse($rolloverSettings) as $setting) {
            $effectiveDate = CarbonImmutable::parse($setting->effective_month);
            if ($effectiveDate->toDateString() > $previousMonth) {
                continue;
            }

            if (! $setting->enabled) {
                break;
            }

            $replayStart = $startingMonth->setDate($effectiveDate->year, $effectiveDate->month, 1);
            if ($effectiveDate->day !== 1) {
                $replayStart = $replayStart->addMonth();
            }
            $previousMonth = $replayStart->subMonth()->toDateString();
        }

        return $replayStart->lt($startingMonth) ? $startingMonth : $replayStart;
    }

    /**
     * @param  list<CategoryBudgetPlan>  $plans
     * @param  list<CategoryRolloverSetting>  $rolloverSettings
     * @param  array<string, int>  $monthlyActivity
     * @param  array<string, int>  $monthlyMoves
     * @return BudgetSummary
     */
    private function calculateSummary(
        Category $category,
        CarbonImmutable $startingMonth,
        CarbonImmutable $replayStart,
        CarbonImmutable $targetMonth,
        array $plans,
        array $rolloverSettings,
        array $monthlyActivity,
        array $monthlyMoves,
    ): array {
        $planDates = array_map(fn (CategoryBudgetPlan $plan): string => CarbonImmutable::parse($plan->effective_month)->toDateString(), $plans);
        $rolloverDates = array_map(fn (CategoryRolloverSetting $setting): string => CarbonImmutable::parse($setting->effective_month)->toDateString(), $rolloverSettings);
        $planIndex = 0;
        $rolloverIndex = 0;
        $plannedAmount = 0;
        $rolloverEnabled = false;

        $previousAvailable = 0;
        $previousRollover = false;
        $result = $this->emptySummary();
        $isIncome = $category->group?->direction === 'income';

        for ($cursor = $replayStart; $cursor->lte($targetMonth); $cursor = $cursor->addMonth()) {
            $date = $cursor->toDateString();
            while (isset($planDates[$planIndex]) && $planDates[$planIndex] <= $date) {
                $plannedAmount = (int) $plans[$planIndex]->planned_amount;
                $planIndex++;
            }

            $monthKey = $cursor->format('Y-m');
            $isStartingMonth = $cursor->equalTo($startingMonth);
            $openingBalance = $isStartingMonth ? (int) $category->starting_balance : 0;
            $carryover = $isStartingMonth ? 0 : ($previousRollover ? $previousAvailable : 0);
            $activity = (int) ($monthlyActivity[$monthKey] ?? 0);

            while (isset($rolloverDates[$rolloverIndex]) && $rolloverDates[$rolloverIndex] <= $date) {
                $rolloverEnabled = (bool) $rolloverSettings[$rolloverIndex]->enabled;
                $rolloverIndex++;
            }

            $assigned = $openingBalance
                + $carryover
                + $plannedAmount
                + ($monthlyMoves[$monthKey] ?? 0);
            $available = $assigned + ($isIncome ? -$activity : $activity);

            if ($cursor->equalTo($targetMonth)) {
                $result = [
                    'planned_amount' => $plannedAmount,
                    'activity' => $activity,
                    'carryover' => $carryover,
                    'opening_balance' => $openingBalance,
                    'available' => $available,
                    'rollover_enabled' => $rolloverEnabled,
                ];
            }

            $previousAvailable = $available;
            $previousRollover = $rolloverEnabled;
        }

        return $result;
    }

    /**
     * @return BudgetSummary
     */
    private function emptySummary(): array
    {
        return [
            'planned_amount' => 0,
            'activity' => 0,
            'carryover' => 0,
            'opening_balance' => 0,
            'available' => 0,
            'rollover_enabled' => false,
        ];
    }
}
