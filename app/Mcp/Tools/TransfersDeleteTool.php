<?php

namespace App\Mcp\Tools;

use App\Actions\Transactions\DeleteTransfer;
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

#[Name('transfers_delete')]
#[Description('Delete a transfer leg by id, exactly as the web app does: that leg is removed and the other leg stays in the ledger as an ordinary, unlinked transaction. Requires confirm=true; without it, describes the leg and deletes nothing.')]
#[IsDestructive]
class TransfersDeleteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $transaction = $this->findInHousehold(Transaction::class, $request->get('id'), $household);

        if ($transaction->transfer_pair_id === null) {
            return Response::error('That transaction is not a transfer; use transactions_delete.');
        }

        if (! $this->confirmed($request)) {
            return $this->confirmationRequired(sprintf(
                'This would permanently delete the %s transfer leg on %s; its other leg would remain as an unlinked transaction.',
                Money::format($transaction->amount),
                $transaction->date->toDateString(),
            ));
        }

        app(DeleteTransfer::class)->handle($transaction, $household);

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
