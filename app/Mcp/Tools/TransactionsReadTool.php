<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Household\SuggestPayeeRequest;
use App\Mcp\Tools\Concerns\ShapesTransactions;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\TransactionActivity;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\Payee\PayeeRuleService;
use App\Services\Transaction\TransactionRegisterService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('transactions_read')]
#[Description('Read the ledger. list: transactions newest first (transfers excluded; see transfers_read) with optional filters date_from, date_to (Y-m-d), account_id, category_id, source, payee (contains), amount_min, amount_max (cents), cleared, reviewed and assigned_to_me. show: one transaction by id with its splits, its transfer pair and the payee rule that matches it. suggest_category: the payee rule and category Earmark would suggest for a payee. activity: the latest household activity log entries. Amounts are integer cents; negative is money out.')]
#[IsReadOnly]
class TransactionsReadTool extends EarmarkTool
{
    use ShapesTransactions;

    public function __construct(
        private TransactionRegisterService $register,
        private PayeeRuleService $payeeRules,
    ) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'list' => $this->list($request, $user, $household),
            'show' => $this->show($request, $household),
            'suggest_category' => $this->suggest($request, $user, $household),
            'activity' => $this->activity($request, $household),
            default => $this->unknownAction($request),
        };
    }

    private function list(Request $request, User $user, Household $household): ResponseFactory
    {
        $filters = [
            'date_from' => $this->stringArgument($request, 'date_from'),
            'date_to' => $this->stringArgument($request, 'date_to'),
            'account_id' => $this->stringArgument($request, 'account_id'),
            'category_id' => $this->stringArgument($request, 'category_id'),
            'source' => $this->stringArgument($request, 'source'),
            'payee' => $this->stringArgument($request, 'payee'),
            'amount_min' => $this->intArgument($request, 'amount_min'),
            'amount_max' => $this->intArgument($request, 'amount_max'),
            'cleared' => is_bool($request->get('cleared')) ? $request->get('cleared') : null,
            'reviewed' => is_bool($request->get('reviewed')) ? $request->get('reviewed') : null,
            'assignee_id' => $request->get('assigned_to_me') === true ? $user->id : null,
        ];
        $query = $this->register->query($household, $filters);

        return Response::structured([
            'total' => (clone $query)->count(),
            'transactions' => $query->limit($this->limit($request))->get()
                ->map(fn (Transaction $transaction): array => $this->transactionShape($transaction))->all(),
        ]);
    }

    private function show(Request $request, Household $household): ResponseFactory
    {
        $transaction = $this->findInHousehold(Transaction::class, $request->get('id'), $household);
        $transaction->load(['account:id,name', 'category:id,name', 'splits']);

        $transfer = null;
        if ($transaction->transfer_pair_id !== null) {
            $transfer = $household->transactions()
                ->where('transfer_pair_id', $transaction->transfer_pair_id)
                ->with('account:id,name')
                ->get()
                ->map(fn (Transaction $leg): array => ['id' => $leg->id, 'account_id' => $leg->account_id, 'account' => $leg->account?->name, 'amount_cents' => $leg->amount])
                ->all();
        }

        $rule = null;
        if (! $transaction->is_split && $transaction->transfer_pair_id === null) {
            $match = $this->payeeRules->suggest($transaction->payee, $household)['rule'];
            $rule = $match === null ? null : ['id' => $match->id, 'name' => $match->name, 'label' => $match->label(), 'pattern' => $match->pattern, 'category_id' => $match->category_id];
        }

        return Response::structured([
            'transaction' => [
                ...$this->transactionShape($transaction),
                'splits' => $transaction->splits->map(fn (TransactionSplit $split): array => [
                    'category_id' => $split->category_id,
                    'amount_cents' => $split->amount,
                    'memo' => $split->memo,
                ])->values()->all(),
            ],
            'transfer_legs' => $transfer,
            'matching_rule' => $rule,
        ]);
    }

    private function suggest(Request $request, User $user, Household $household): ResponseFactory
    {
        $payee = $this->validated(SuggestPayeeRequest::class, $this->formInput($request), $user, method: 'GET')['payee'];
        $match = $this->payeeRules->suggest($payee, $household);

        return Response::structured([
            'rule_id' => $match['rule']?->id,
            'category_id' => $match['category_id'],
        ]);
    }

    private function activity(Request $request, Household $household): ResponseFactory
    {
        return Response::structured(['activity' => TransactionActivity::query()
            ->where('household_id', $household->id)
            ->with('user:id,name')
            ->latest()
            ->limit($this->limit($request))
            ->get()
            ->map(fn (TransactionActivity $activity): array => [
                'id' => $activity->id,
                'action' => $activity->action,
                'description' => $activity->description,
                'user' => $activity->user?->name,
                'at' => $activity->created_at?->toIso8601String(),
            ])->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'show', 'suggest_category', 'activity'])->required(),
            'id' => $schema->string()->description('Transaction id for show.'),
            'payee' => $schema->string()->description('list: payee contains; suggest_category: the payee to look up.'),
            'date_from' => $schema->string()->description('Y-m-d'),
            'date_to' => $schema->string()->description('Y-m-d'),
            'account_id' => $schema->string(),
            'category_id' => $schema->string(),
            'source' => $schema->string()->enum(['manual', 'imported_csv', 'imported_ofx', 'imported_qif', 'imported_pdf']),
            'amount_min' => $schema->integer()->description('Cents.'),
            'amount_max' => $schema->integer()->description('Cents.'),
            'cleared' => $schema->boolean(),
            'reviewed' => $schema->boolean(),
            'assigned_to_me' => $schema->boolean(),
            'limit' => $schema->integer()->min(1)->max(200)->description('Default 50.'),
        ];
    }
}
