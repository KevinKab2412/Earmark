<?php

namespace App\Mcp\Tools;

use App\Http\Controllers\Household\DashboardController;
use App\Mcp\Tools\Concerns\ShapesTransactions;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Holding;
use App\Models\Household;
use App\Models\RecurringSchedule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CategoryBudgetService;
use App\Services\NetWorth\SnapshotService;
use App\Services\Transaction\TransactionRegisterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('dashboard_read')]
#[Description('The household overview for the current month: income and expense budget totals, overspent categories, net worth, investments, active goals, confirmed recurring items, the five latest transactions, and which overview cards are shown. Amounts are integer cents.')]
#[IsReadOnly]
class DashboardReadTool extends EarmarkTool
{
    use ShapesTransactions;

    public function __construct(
        private CategoryBudgetService $budget,
        private SnapshotService $snapshot,
        private TransactionRegisterService $register,
    ) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $year = (int) now()->year;
        $month = (int) now()->month;
        $categories = $household->categories()
            ->where('archived', false)
            ->whereHas('group', fn ($query) => $query->whereIn('direction', ['income', 'expense']))
            ->with('group:id,direction')
            ->get();
        $summaries = $this->budget->summariesForMonth($categories, $year, $month);
        $rows = $categories->map(fn (Category $category): array => [
            'id' => $category->id,
            'name' => $category->name,
            'direction' => $category->group?->direction,
            ...$summaries[$category->id],
        ]);
        $budget = collect(['income', 'expense'])->mapWithKeys(fn (string $direction): array => [$direction => [
            'planned_cents' => (int) $rows->where('direction', $direction)->sum('planned_amount'),
            'activity_cents' => (int) $rows->where('direction', $direction)->sum('activity'),
            'available_cents' => (int) $rows->where('direction', $direction)->sum('available'),
        ]])->all();
        $snapshot = $this->snapshot->forHousehold($household);
        $plan = $household->plans()->latest()->first();
        $storedCards = $household->overview_cards;

        return Response::structured([
            'month' => sprintf('%04d-%02d', $year, $month),
            'budget' => [
                ...$budget,
                'over_budget' => $rows->filter(fn (array $row): bool => $row['available'] < 0)
                    ->map(fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'available_cents' => $row['available']])
                    ->values()->all(),
            ],
            'net_worth' => [
                'total_cents' => $snapshot['total_net_worth_cents'],
                'investable_cents' => $snapshot['investable_cents'],
                'target_gap_cents' => $plan ? $plan->target_cents - $snapshot['investable_cents'] : null,
                'freshness' => $snapshot['freshness'],
            ],
            'investments' => [
                'market_value_cents' => (int) Holding::query()->where('household_id', $household->id)->sum('market_value_cents'),
                'count' => Holding::query()->where('household_id', $household->id)->count(),
            ],
            'goals' => Goal::query()->where('household_id', $household->id)->where('status', 'active')
                ->orderBy('sort_order')->orderBy('created_at')->limit(4)
                ->get(['id', 'name', 'type', 'target_amount'])
                ->map(fn (Goal $goal): array => ['id' => $goal->id, 'name' => $goal->name, 'type' => $goal->type, 'target_cents' => $goal->target_amount])
                ->all(),
            'confirmed_recurring_count' => RecurringSchedule::query()->where('household_id', $household->id)->where('status', 'confirmed')->count(),
            'recent_transactions' => $this->register->query($household, [])->limit(5)->get()
                ->map(fn (Transaction $transaction): array => $this->transactionShape($transaction))->all(),
            'available_cards' => DashboardController::CARDS,
            'stored_cards' => is_array($storedCards) ? array_values($storedCards) : null,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
