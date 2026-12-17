<?php

namespace App\Mcp\Tools;

use App\Actions\Plan\ExportPlanCsv;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CategoryBudgetService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('plan_read')]
#[Description('Read the envelope budget plan. month: every active category\'s planned, activity, carryover and available amounts for a month, with income/expense totals and left to budget. category: one category\'s budget and its transactions that month. export_csv: the month\'s plan as the same CSV the web app downloads. year and month default to the current month. Amounts are integer cents.')]
#[IsReadOnly]
class PlanReadTool extends EarmarkTool
{
    public function __construct(private CategoryBudgetService $budget) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $month = $this->month($request);

        return match ($this->action($request)) {
            'month' => $this->monthPlan($household, $month),
            'category' => $this->category($request, $household, $month),
            'export_csv' => Response::structured(app(ExportPlanCsv::class)->handle($household, $month)),
            default => $this->unknownAction($request),
        };
    }

    private function monthPlan(Household $household, CarbonImmutable $month): ResponseFactory
    {
        $groups = $household->categoryGroups()
            ->where('archived', false)
            ->with(['categories' => fn ($query) => $query->where('archived', false)->with('group:id,direction')->orderBy('sort_order')->orderBy('name')])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $summaries = $this->budget->summariesForMonth($groups->flatMap(fn (CategoryGroup $group) => $group->categories), $month->year, $month->month);

        $planGroups = $groups->map(fn (CategoryGroup $group): array => [
            'id' => $group->id,
            'name' => $group->name,
            'direction' => $group->direction,
            'categories' => $group->categories->map(fn (Category $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'budgetable' => $category->isBudgetable(),
                'planned_cents' => $summaries[$category->id]['planned_amount'],
                'activity_cents' => $summaries[$category->id]['activity'],
                'carryover_cents' => $summaries[$category->id]['carryover'],
                'opening_balance_cents' => $summaries[$category->id]['opening_balance'],
                'available_cents' => $summaries[$category->id]['available'],
                'rollover_enabled' => $summaries[$category->id]['rollover_enabled'],
            ])->values()->all(),
        ])->values();

        $categories = $planGroups->flatMap(fn (array $group): array => array_map(fn (array $category): array => [...$category, 'direction' => $group['direction']], $group['categories']));
        $incomePlanned = (int) $categories->where('direction', 'income')->sum('planned_cents');
        $incomeActual = (int) $categories->where('direction', 'income')->sum('activity_cents');
        $expensePlanned = (int) $categories->where('direction', 'expense')->sum('planned_cents');

        return Response::structured([
            'year' => $month->year,
            'month' => $month->month,
            'groups' => $planGroups->all(),
            'summary' => [
                'left_to_budget_cents' => max($incomePlanned, $incomeActual) - $expensePlanned,
                'income_planned_cents' => $incomePlanned,
                'income_actual_cents' => $incomeActual,
                'expense_planned_cents' => $expensePlanned,
                'expense_actual_cents' => (int) $categories->where('direction', 'expense')->sum('activity_cents'),
            ],
        ]);
    }

    private function category(Request $request, Household $household, CarbonImmutable $month): ResponseFactory
    {
        $category = $this->findInHousehold(Category::class, $request->get('id'), $household);
        $next = $month->addMonth();
        $categorySplits = fn ($query) => $query->where('category_id', $category->id);
        $summary = $category->isBudgetable() ? $this->budget->summaryForMonth($category, $month->year, $month->month) : null;

        $transactions = Transaction::query()
            ->where('household_id', $household->id)
            ->where('date', '>=', $month->toDateString())
            ->where('date', '<', $next->toDateString())
            ->when($category->direction !== 'transfer', fn (Builder $query) => $query->whereNull('transfer_pair_id'))
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $direct) => $direct->where('category_id', $category->id)->where('is_split', false))
                ->orWhereHas('splits', $categorySplits))
            ->with('account:id,name')
            ->withSum(['splits as category_split_amount' => $categorySplits], 'amount')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->limit($this->limit($request))
            ->get()
            ->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'date' => $transaction->date->toDateString(),
                'payee' => $transaction->payee,
                'account' => $transaction->account?->name,
                'amount_cents' => (int) ($transaction->getAttribute('category_split_amount') ?? $transaction->amount),
                'split' => $transaction->getAttribute('category_split_amount') !== null,
            ])->all();

        return Response::structured([
            'category' => ['id' => $category->id, 'name' => $category->name, 'direction' => $category->direction],
            'year' => $month->year,
            'month' => $month->month,
            'budget' => $summary === null ? null : [
                'planned_cents' => $summary['planned_amount'],
                'activity_cents' => $summary['activity'],
                'available_cents' => $summary['available'],
            ],
            'transactions' => $transactions,
        ]);
    }

    private function month(Request $request): CarbonImmutable
    {
        $year = $this->intArgument($request, 'year') ?? (int) now()->year;
        $month = $this->intArgument($request, 'month') ?? (int) now()->month;

        abort_unless($month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2100, 422, 'year must be 2000-2100 and month 1-12.');

        return CarbonImmutable::createFromDate($year, $month, 1);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['month', 'category', 'export_csv'])->required(),
            'id' => $schema->string()->description('Category id, for action category.'),
            'year' => $schema->integer()->min(2000)->max(2100),
            'month' => $schema->integer()->min(1)->max(12),
            'limit' => $schema->integer()->min(1)->max(200)->description('category: most transactions to return (default 50).'),
        ];
    }
}
