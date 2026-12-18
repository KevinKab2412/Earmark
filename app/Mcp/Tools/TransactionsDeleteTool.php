<?php

namespace App\Mcp\Tools;

use App\Actions\Transactions\DeleteTransaction;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('transactions_delete')]
#[Description('Permanently delete one ledger transaction by id; the deletion is logged in the activity trail. Transfers (use transfers_delete) and reconciled transactions are refused. Requires confirm=true; without it, describes the transaction and deletes nothing.')]
#[IsDestructive]
class TransactionsDeleteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $transaction = $this->findInHousehold(Transaction::class, $request->get('id'), $household);

        $refusal = DeleteTransaction::refusal($transaction);
        if ($refusal !== null) {
            return Response::error($refusal);
        }

        if (! $this->confirmed($request)) {
            return $this->confirmationRequired(sprintf(
                "This would permanently delete '%s' for %s on %s.",
                $transaction->payee,
                Money::format($transaction->amount),
                $transaction->date->toDateString(),
            ));
        }

        app(DeleteTransaction::class)->handle($transaction, $user);

        return Response::structured(['deleted' => true, 'id' => $transaction->id]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'confirm' => $schema->boolean()->description('Must be true to delete.'),
        ];
    }
}
