<?php

namespace App\Http\Controllers\Household;

use App\Actions\Categories\CreateCategory;
use App\Actions\Categories\CreateCategoryGroup;
use App\Actions\Categories\MoveBudgetFunds;
use App\Actions\Categories\SetCategoryBudgetPlan;
use App\Actions\Categories\SetCategoryRollover;
use App\Concerns\ResolvesHousehold;
use App\Http\Controllers\Controller;
use App\Http\Requests\Household\MoveCategoryBudgetRequest;
use App\Http\Requests\Household\SetCategoryBudgetPlanRequest;
use App\Http\Requests\Household\SetCategoryRolloverRequest;
use App\Http\Requests\Household\StoreCategoryGroupRequest;
use App\Http\Requests\Household\StoreCategoryRequest;
use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Transaction;
use App\Services\CategoryBudgetService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PlanController extends Controller
{
    use ResolvesHousehold;

    public function __construct(private CategoryBudgetService $budget) {}

    public function index(Request $request): Response
    {
        $household = $this->household($request);
        $cursor = $this->cursor($request);
        $groups = $household->categoryGroups()
            ->where('archived', false)
            ->with(['categories' => function ($query): void {
                $query->where('archived', false)->with('group:id,direction')->orderBy('sort_order')->orderBy('name');
            }])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $summaries = $this->budget->summariesForMonth(
            $groups->flatMap(fn (CategoryGroup $group) => $group->categories),
            $cursor->year,
            $cursor->month,
        );
        $planGroups = $groups->map(function (CategoryGroup $group) use ($summaries): array {
            $categories = $group->categories->map(function (Category $category) use ($summaries): array {
                $summary = $summaries[$category->id];

                return [
                    'id' => $category->id,
                    'name' => $category->name,
                    'direction' => $category->group?->direction,
                    'budgetable' => $category->isBudgetable(),
                    'icon' => $category->icon,
                    'planned' => Money::format($summary['planned_amount']),
                    'planned_cents' => $summary['planned_amount'],
                    'activity' => Money::format($summary['activity']),
                    'activity_cents' => $summary['activity'],
                    'carryover' => Money::format($summary['carryover']),
                    'carryover_cents' => $summary['carryover'],
                    'opening_balance' => Money::format($summary['opening_balance']),
                    'opening_balance_cents' => $summary['opening_balance'],
                    'available' => Money::format($summary['available']),
                    'available_cents' => $summary['available'],
                    'rollover_enabled' => $summary['rollover_enabled'],
                ];
            })->values();

            return [
                'id' => $group->id,
                'name' => $group->name,
                'direction' => $group->direction,
                'categories' => $categories->all(),
                'planned_cents' => $categories->sum('planned_cents'),
                'activity_cents' => $categories->sum('activity_cents'),
                'available_cents' => $categories->sum('available_cents'),
            ];
        })->values();

        $categories = $planGroups->flatMap(fn (array $group): array => $group['categories'])->values();
        $budgetCategories = $categories->where('budgetable', true)->values();
        $income = $categories->where('direction', 'income')->values();
        $expenses = $categories->where('direction', 'expense')->values();
        $incomePlanned = (int) $income->sum('planned_cents');
        $incomeReceived = (int) $income->sum('activity_cents');
        $budgetableIncome = max($incomePlanned, $incomeReceived);
        $expensePlanned = (int) $expenses->sum('planned_cents');
        $previous = $cursor->subMonth();
        $next = $cursor->addMonth();

        return Inertia::render('household/Plan', [
            'year' => $cursor->year,
            'month' => $cursor->month,
            'monthLabel' => $cursor->format('F Y'),
            'isPastBudgetMonth' => $cursor->lt(now()->startOfMonth()),
            'groups' => $planGroups,
            'categories' => $categories,
            'budgetCategories' => $budgetCategories,
            'totals' => [
                'planned' => Money::format($categories->sum('planned_cents')),
                'planned_cents' => $categories->sum('planned_cents'),
                'activity' => Money::format($categories->sum('activity_cents')),
                'available' => Money::format($categories->sum('available_cents')),
            ],
            'budgetSummary' => [
                'left_to_budget' => Money::format($budgetableIncome - $expensePlanned),
                'left_to_budget_cents' => $budgetableIncome - $expensePlanned,
                'income' => [
                    'planned' => Money::format($incomePlanned),
                    'planned_cents' => $incomePlanned,
                    'actual' => Money::format((int) $income->sum('activity_cents')),
                    'actual_cents' => (int) $income->sum('activity_cents'),
                ],
                'expenses' => [
                    'planned' => Money::format($expensePlanned),
                    'planned_cents' => $expensePlanned,
                    'actual' => Money::format((int) $expenses->sum('activity_cents')),
                    'actual_cents' => (int) $expenses->sum('activity_cents'),
                ],
            ],
            'previous' => ['year' => $previous->year, 'month' => $previous->month],
            'next' => ['year' => $next->year, 'month' => $next->month],
            'groupsForSelect' => $household->categoryGroups()
                ->where('archived', false)
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'direction']),
            'defaults' => ['apply_to_future_months' => true],
        ]);
    }

    public function showCategory(Request $request, string $category): Response
    {
        $household = $this->household($request);
        $category = $household->categories()->with('group')->findOrFail($category);
        $cursor = $this->cursor($request);
        $previous = $cursor->subMonth();
        $next = $cursor->addMonth();
        $categorySplits = fn ($query) => $query->where('category_id', $category->id);
        $transactions = Transaction::query()
            ->where('household_id', $household->id)
            ->where('date', '>=', $cursor->toDateString())
            ->where('date', '<', $next->toDateString())
            ->when($category->direction !== 'transfer', fn (Builder $query) => $query->whereNull('transfer_pair_id'))
            ->where(function (Builder $query) use ($category, $categorySplits): void {
                $query->where(fn (Builder $direct) => $direct->where('category_id', $category->id)->where('is_split', false))
                    ->orWhereHas('splits', $categorySplits);
            })
            ->with('account:id,name')
            ->withSum(['splits as category_split_amount' => $categorySplits], 'amount')
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'date' => $transaction->date->toDateString(),
                'payee' => $transaction->payee,
                'account' => $transaction->account?->name,
                'amount' => Money::format((int) ($transaction->category_split_amount ?? $transaction->amount)),
                'split' => $transaction->category_split_amount !== null,
            ]);

        $summary = $category->isBudgetable()
            ? $this->budget->summaryForMonth($category, $cursor->year, $cursor->month)
            : null;

        return Inertia::render('household/BudgetCategory', [
            'category' => $category->only(['id', 'name', 'icon']),
            'period' => ['year' => $cursor->year, 'month' => $cursor->month],
            'monthLabel' => $cursor->format('F Y'),
            'previous' => $previous->year >= 2000 ? ['year' => $previous->year, 'month' => $previous->month] : null,
            'next' => $next->year <= 2100 ? ['year' => $next->year, 'month' => $next->month] : null,
            'budget' => $summary === null ? null : [
                'planned' => Money::format($summary['planned_amount']),
                'activity' => Money::format($summary['activity']),
                'available' => Money::format($summary['available']),
            ],
            'transactions' => $transactions,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $household = $this->household($request);
        $cursor = $this->cursor($request);
        $groups = $household->categoryGroups()
            ->where('archived', false)
            ->with(['categories' => function ($query): void {
                $query->where('archived', false)->with('group:id,direction')->orderBy('sort_order')->orderBy('name');
            }])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $filename = sprintf('plan-%04d-%02d.csv', $cursor->year, $cursor->month);

        return response()->streamDownload(function () use ($groups, $cursor): void {
            $handle = fopen('php://output', 'w');

            if ($handle === false) {
                return;
            }

            fputcsv($handle, ['Section', 'Group', 'Category', 'Planned', 'Actual', 'Remaining']);

            $summaries = $this->budget->summariesForMonth(
                $groups->flatMap(fn (CategoryGroup $group) => $group->categories),
                $cursor->year,
                $cursor->month,
            );

            foreach ($groups as $group) {
                foreach ($group->categories as $category) {
                    $summary = $summaries[$category->id];
                    $budgetable = $category->isBudgetable();
                    $section = match ($category->direction) {
                        'income' => 'Income',
                        'expense' => 'Expenses',
                        default => 'Transfers',
                    };

                    fputcsv($handle, [
                        $section,
                        $group->name,
                        $category->name,
                        Money::format($summary['planned_amount']),
                        Money::format($summary['activity']),
                        $budgetable ? Money::format($summary['available']) : '',
                    ]);
                }
            }

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function storeCategory(StoreCategoryRequest $request, CreateCategory $action): RedirectResponse
    {
        $action->handle($request->validated(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Category created.')]);

        return to_route('household.plan.index', $request->only(['year', 'month']));
    }

    public function storeGroup(StoreCategoryGroupRequest $request, CreateCategoryGroup $action): RedirectResponse
    {
        $action->handle($request->validated(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Group created.')]);

        return to_route('household.plan.index', $request->only(['year', 'month']));
    }

    public function setCategoryBudget(
        SetCategoryBudgetPlanRequest $request,
        Category $category,
        SetCategoryBudgetPlan $action,
    ): RedirectResponse {
        $data = $request->validated();
        $action->handle(
            $category,
            (int) $data['amount_cents'],
            (int) $data['year'],
            (int) $data['month'],
            (bool) $data['apply_to_future_months'],
            $request->user(),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Budget updated.')]);

        return to_route('household.plan.index', $request->only(['year', 'month']));
    }

    public function setCategoryRollover(
        SetCategoryRolloverRequest $request,
        Category $category,
        SetCategoryRollover $action,
    ): RedirectResponse {
        $data = $request->validated();
        $action->handle($category, (bool) $data['enabled'], (int) $data['year'], (int) $data['month'], $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rollover updated.')]);

        return to_route('household.plan.index', $request->only(['year', 'month']));
    }

    public function move(MoveCategoryBudgetRequest $request, MoveBudgetFunds $action): RedirectResponse
    {
        $action->handle($request->validated(), $request->user(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Funds moved between categories.')]);

        return to_route('household.plan.index', $request->only(['year', 'month']));
    }

    private function cursor(Request $request): CarbonImmutable
    {
        $year = (int) $request->integer('year', now()->year);
        $month = (int) $request->integer('month', now()->month);

        abort_unless($month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2100, 404);

        return CarbonImmutable::createFromDate($year, $month, 1);
    }
}
