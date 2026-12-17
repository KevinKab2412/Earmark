<?php

namespace App\Mcp\Tools;

use App\Actions\Transactions\AssignTransactionReview;
use App\Actions\Transactions\CreateTransaction;
use App\Actions\Transactions\SplitTransaction;
use App\Actions\Transactions\UpdateTransaction;
use App\Http\Requests\Household\AssignReviewRequest;
use App\Http\Requests\Household\SplitTransactionRequest;
use App\Http\Requests\Household\StoreTransactionRequest;
use App\Http\Requests\Household\UpdateTransactionRequest;
use App\Mcp\Tools\Concerns\ShapesTransactions;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('transactions_write')]
#[Description('Record and edit ledger transactions (records only; no money moves). Amounts are integer cents, negative for money out. create: date (Y-m-d), account_id, payee, amount, optional category_id and memo. update: id plus date, account_id, payee, amount, cleared, reviewed and optional category_id, goal_id, memo (transfers are edited with transfers_write). split: id and splits [{category_id, amount, memo}] summing exactly to the amount; an empty list removes the split. assign_review: id and assignee_id (a household member) or null to clear.')]
class TransactionsWriteTool extends EarmarkTool
{
    use ShapesTransactions;

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'create' => $this->shaped(app(CreateTransaction::class)->handle(
                $this->validated(StoreTransactionRequest::class, $this->formInput($request), $user),
                $user,
                $household,
            )),
            'update' => $this->update($request, $user, $household),
            'split' => $this->split($request, $user, $household),
            'assign_review' => $this->assign($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function update(Request $request, User $user, Household $household): ResponseFactory
    {
        $transaction = $this->findInHousehold(Transaction::class, $request->get('id'), $household);
        $data = $this->validated(UpdateTransactionRequest::class, $this->formInput($request), $user, ['transaction' => $transaction], 'PATCH');

        return $this->shaped(app(UpdateTransaction::class)->handle($transaction, $data, $user));
    }

    private function split(Request $request, User $user, Household $household): ResponseFactory
    {
        $transaction = $this->findInHousehold(Transaction::class, $request->get('id'), $household);
        $splits = $this->validated(SplitTransactionRequest::class, $this->formInput($request), $user, ['transaction' => $transaction])['splits'];

        return $this->shaped(app(SplitTransaction::class)->handle($transaction, $splits, $user));
    }

    private function assign(Request $request, User $user, Household $household): ResponseFactory
    {
        $transaction = $this->findInHousehold(Transaction::class, $request->get('id'), $household);
        $assigneeId = $this->validated(AssignReviewRequest::class, $this->formInput($request), $user, ['transaction' => $transaction])['assignee_id'] ?? null;

        return $this->shaped(app(AssignTransactionReview::class)->handle($transaction, $assigneeId === null ? null : (int) $assigneeId, $user));
    }

    private function shaped(Transaction $transaction): ResponseFactory
    {
        return Response::structured(['transaction' => $this->transactionShape($transaction->refresh()->load(['account:id,name', 'category:id,name']))]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update', 'split', 'assign_review'])->required(),
            'id' => $schema->string()->description('Transaction id for update, split and assign_review.'),
            'date' => $schema->string()->description('Y-m-d'),
            'account_id' => $schema->string(),
            'payee' => $schema->string(),
            'category_id' => $schema->string(),
            'goal_id' => $schema->string()->description('update: a save-up goal this positive transfer inflow counts toward.'),
            'amount' => $schema->integer()->description('Cents; negative is money out.'),
            'memo' => $schema->string(),
            'cleared' => $schema->boolean(),
            'reviewed' => $schema->boolean(),
            'splits' => $schema->array()->items($schema->object([
                'category_id' => $schema->string(),
                'amount' => $schema->integer()->required(),
                'memo' => $schema->string(),
            ])),
            'assignee_id' => $schema->integer()->nullable()->description('assign_review: member id, or null to clear.'),
        ];
    }
}
