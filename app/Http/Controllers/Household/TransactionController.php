<?php

namespace App\Http\Controllers\Household;

use App\Actions\Transactions\CreateTransaction;
use App\Actions\Transactions\DeleteTransaction;
use App\Actions\Transactions\MarkTransactionsReviewed;
use App\Actions\Transactions\SplitTransaction;
use App\Actions\Transactions\UpdateTransaction;
use App\Concerns\ResolvesHousehold;
use App\Http\Controllers\Controller;
use App\Http\Requests\Household\AssignReviewRequest;
use App\Http\Requests\Household\BulkReviewRequest;
use App\Http\Requests\Household\SplitTransactionRequest;
use App\Http\Requests\Household\StoreTransactionRequest;
use App\Http\Requests\Household\SuggestPayeeRequest;
use App\Http\Requests\Household\UpdateTransactionRequest;
use App\Models\Goal;
use App\Models\Transaction;
use App\Models\TransactionActivity;
use App\Models\User;
use App\Services\Payee\PayeeRuleService;
use App\Services\Transaction\TransactionActivityLogger;
use App\Services\Transaction\TransactionRegisterService;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TransactionController extends Controller
{
    use ResolvesHousehold;

    public function __construct(
        private PayeeRuleService $payeeRules,
        private TransactionRegisterService $register,
    ) {}

    public function index(Request $request): Response
    {
        $household = $this->household($request);

        $filters = [
            'date_from' => $request->string('date_from')->toString() ?: null,
            'date_to' => $request->string('date_to')->toString() ?: null,
            'account_id' => $request->string('account_id')->toString() ?: null,
            'category_id' => $request->string('category_id')->toString() ?: null,
            'source' => $request->string('source')->toString() ?: null,
            'payee' => $request->string('payee')->toString() ?: null,
            'amount_min' => $request->filled('amount_min') ? (int) $request->input('amount_min') : null,
            'amount_max' => $request->filled('amount_max') ? (int) $request->input('amount_max') : null,
            'cleared' => $request->filled('cleared') ? $request->boolean('cleared') : null,
            'reviewed' => $request->filled('reviewed') ? $request->boolean('reviewed') : null,
            'assignee_id' => $request->query('assigned') === 'me' ? $request->user()->id : null,
        ];

        $transactions = $this->register->query($household, $filters)
            ->with('goal:id,name,linked_account_id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'date' => $transaction->date->toDateString(),
                'account_id' => $transaction->account_id,
                'account' => $transaction->account?->name,
                'payee' => $transaction->payee,
                'category_id' => $transaction->category_id,
                'category' => $transaction->category?->name ?? ($transaction->is_split ? __('(split)') : null),
                'category_type' => $transaction->category?->direction ?? ($transaction->is_split ? 'expense' : null),
                'amount' => $transaction->amount,
                'amount_formatted' => Money::format($transaction->amount),
                'memo' => $transaction->memo,
                'cleared' => $transaction->cleared,
                'reviewed' => $transaction->reviewed,
                'assignee' => $transaction->reviewAssignee?->name,
                'source' => $transaction->source,
                'is_split' => $transaction->is_split,
                'goal_id' => $transaction->goal_id,
                'goal' => $transaction->goal?->name,
            ]);

        $activities = TransactionActivity::query()
            ->where('household_id', $household->id)
            ->with('user:id,name')
            ->latest()
            ->limit(20)
            ->get()
            ->map(fn (TransactionActivity $activity): array => [
                'id' => $activity->id,
                'action' => $activity->action,
                'description' => $activity->description,
                'user' => $activity->user?->name,
                'at' => $activity->created_at?->diffForHumans(),
            ]);

        return Inertia::render('household/Transactions', [
            'transactions' => $transactions,
            'filters' => $filters,
            'accounts' => $household->accounts()->where('archived', false)->orderBy('name')->get(['id', 'name']),
            'categories' => $household->categories()->where('archived', false)->with('group:id,direction')->orderBy('name')->get(['id', 'name', 'category_group_id']),
            'savingsGoals' => Goal::query()
                ->where('household_id', $household->id)
                ->where('type', 'save_up')
                ->whereIn('status', ['active', 'achieved', 'archived'])
                ->orderBy('name')
                ->get(['id', 'name', 'linked_account_id', 'status']),
            'categoryGroups' => $household->categoryGroups()->where('archived', false)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'direction']),
            'sources' => ['manual', 'imported_csv', 'imported_ofx', 'imported_qif', 'imported_pdf'],
            'activities' => $activities,
            'members' => $household->members()->get(['users.id', 'users.name'])
                ->map(fn ($member): array => ['id' => $member->id, 'name' => $member->name]),
            'currentUserId' => $request->user()->id,
            'defaults' => [
                'date' => now()->toDateString(),
            ],
        ]);
    }

    public function show(Request $request, Transaction $transaction): Response
    {
        $household = $this->household($request);
        abort_unless($transaction->household_id === $household->id, 404);

        $transaction->load([
            'account:id,name',
        ]);

        $transfer = null;

        if ($transaction->transfer_pair_id !== null) {
            $pair = $household->transactions()
                ->with('account:id,name')
                ->where('transfer_pair_id', $transaction->transfer_pair_id)
                ->get();
            $outflow = $pair->first(fn (Transaction $entry): bool => $entry->amount < 0);
            $inflow = $pair->first(fn (Transaction $entry): bool => $entry->amount > 0);

            abort_unless($outflow !== null && $inflow !== null, 404);

            $transfer = [
                'id' => $outflow->id,
                'date' => $outflow->date->toDateString(),
                'from' => $outflow->account?->name,
                'to' => $inflow->account?->name,
                'fromAccountId' => $outflow->account_id,
                'toAccountId' => $inflow->account_id,
                'amount' => abs($outflow->amount),
                'categoryId' => $outflow->category_id,
                'memo' => $outflow->memo,
                'goalId' => $inflow->goal_id,
            ];
        }

        $matchingRule = null;

        if (! $transaction->is_split && $transaction->transfer_pair_id === null) {
            $rule = $this->payeeRules->suggest($transaction->payee, $household)['rule'];

            if ($rule !== null) {
                $matchingRule = [
                    'id' => $rule->id,
                    'name' => $rule->name,
                    'label' => $rule->label(),
                    'pattern' => $rule->pattern,
                    'enabled' => $rule->enabled,
                    'categoryId' => $rule->category_id,
                    'renameTo' => $rule->rename_to,
                    'hideFromReports' => $rule->hide_from_reports,
                    'markForReview' => $rule->mark_for_review,
                    'autoApply' => $rule->auto_apply,
                ];
            }
        }

        $categoryIds = collect([
            $transaction->category_id,
            ...$transaction->splits->pluck('category_id'),
            $transfer['categoryId'] ?? null,
            $matchingRule['categoryId'] ?? null,
        ])->filter()->unique()->all();
        $categories = $household->categories()
            ->where(fn ($query) => $query->where('archived', false)->orWhereIn('id', $categoryIds))
            ->with('group:id,direction')
            ->orderBy('name')
            ->get(['id', 'name', 'category_group_id'])
            ->map(fn ($category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'direction' => $category->group?->direction,
            ])
            ->values();

        $sourceCategoryId = $request->string('from_category_id')->toString();
        $backHref = route('household.transactions.index');

        if ($sourceCategoryId !== '' && $household->categories()->whereKey($sourceCategoryId)->exists()) {
            $year = $request->integer('year', now()->year);
            $month = $request->integer('month', now()->month);
            abort_unless($month >= 1 && $month <= 12 && $year >= 2000 && $year <= 2100, 404);

            $backHref = route('household.plan.categories.show', array_filter([
                'category' => $sourceCategoryId,
                'year' => $year,
                'month' => $month,
                'page' => $request->integer('page') ?: null,
            ]));
        }

        return Inertia::render('household/TransactionDetail', [
            'transaction' => [
                'id' => $transaction->id,
                'date' => $transaction->date->toDateString(),
                'accountId' => $transaction->account_id,
                'account' => $transaction->account?->name,
                'payee' => $transaction->payee,
                'categoryId' => $transaction->category_id,
                'amount' => $transaction->amount,
                'amountFormatted' => Money::format($transaction->amount),
                'memo' => $transaction->memo,
                'cleared' => $transaction->cleared,
                'reviewed' => $transaction->reviewed,
                'isSplit' => $transaction->is_split,
                'splits' => $transaction->splits->map(fn ($split): array => [
                    'categoryId' => $split->category_id,
                    'amount' => $split->amount,
                    'memo' => $split->memo,
                ])->values(),
            ],
            'transfer' => $transfer,
            'matchingRule' => $matchingRule,
            'categories' => $categories,
            'transferCategories' => $categories->where('direction', 'transfer')->values(),
            'backHref' => $backHref,
        ]);
    }

    public function store(StoreTransactionRequest $request, CreateTransaction $action): RedirectResponse
    {
        $action->handle($request->validated(), $request->user(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transaction created.')]);

        return to_route('household.transactions.index');
    }

    public function update(UpdateTransactionRequest $request, Transaction $transaction, UpdateTransaction $action): RedirectResponse
    {
        $action->handle($transaction, $request->validated(), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transaction updated.')]);

        return back();
    }

    public function destroy(Request $request, Transaction $transaction, DeleteTransaction $action): RedirectResponse
    {
        $household = $this->household($request);

        abort_unless($transaction->household_id === $household->id, 404);
        abort_if($transaction->transfer_pair_id !== null, 422, 'Transfers are managed on the transfers page.');
        abort_if($transaction->reconciled, 422, 'Reconciled transactions cannot be deleted.');

        $action->handle($transaction, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transaction deleted.')]);

        return back();
    }

    public function split(SplitTransactionRequest $request, Transaction $transaction, SplitTransaction $action): RedirectResponse
    {
        $action->handle($transaction, $request->validated('splits'), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Split saved.')]);

        return back();
    }

    public function assign(AssignReviewRequest $request, Transaction $transaction, TransactionActivityLogger $activity): RedirectResponse
    {
        $assigneeId = $request->validated('assignee_id');
        $transaction->update(['review_assignee_id' => $assigneeId, 'reviewed' => false]);

        $description = $assigneeId
            ? sprintf("Assigned '%s' to %s for review", $transaction->payee, User::query()->whereKey($assigneeId)->value('name'))
            : sprintf("Cleared the review assignment on '%s'", $transaction->payee);

        $activity->log($transaction->household, $request->user(), $transaction, 'assigned', $description);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Review assignment updated.')]);

        return back();
    }

    public function review(BulkReviewRequest $request, MarkTransactionsReviewed $action): RedirectResponse
    {
        $action->handle(
            $request->validated('ids'),
            $request->boolean('reviewed'),
            $request->user(),
            $this->household($request),
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Review status updated.')]);

        return back();
    }

    public function suggest(SuggestPayeeRequest $request): JsonResponse
    {
        $match = $this->payeeRules->suggest($request->validated('payee'), $this->household($request));

        return response()->json([
            'rule_id' => $match['rule']?->id,
            'category_id' => $match['category_id'],
        ]);
    }
}
