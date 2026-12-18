<?php

namespace App\Mcp\Tools;

use App\Actions\Reconciliation\ReconcileAccount;
use App\Http\Requests\Household\ReconcileAccountRequest;
use App\Models\Account;
use App\Models\Household;
use App\Models\User;
use App\Services\Reconciliation\ReconciliationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('reconciliation_write')]
#[Description('Reconcile an account against a statement: account_id, statement_date (Y-m-d), statement_balance (cents). If the balances match, every cleared transaction up to that date is locked as reconciled (they can no longer be deleted); if not, nothing is locked and the discrepancy is returned. Requires confirm=true; without it, reports what would happen and changes nothing.')]
#[IsDestructive]
class ReconciliationWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $data = $this->validated(ReconcileAccountRequest::class, $this->formInput($request), $user);
        $account = $this->findInHousehold(Account::class, $data['account_id'], $household);

        if (! $this->confirmed($request)) {
            $discrepancy = app(ReconciliationService::class)->discrepancy($account, $data['statement_date'], $data['statement_balance']);

            return $this->confirmationRequired($discrepancy === 0
                ? sprintf('The balances match: this would lock every cleared %s transaction up to %s as reconciled.', $account->name, $data['statement_date'])
                : sprintf('The balances differ by %d cents, so reconciling now would lock nothing.', $discrepancy));
        }

        $result = app(ReconcileAccount::class)->handle($account, $data['statement_date'], $data['statement_balance'], $user);

        return Response::structured([
            'matched' => $result['matched'],
            'calculated_cents' => $result['calculated'],
            'discrepancy_cents' => $result['discrepancy'],
            'reconciliation_id' => $result['reconciliation']?->id,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'account_id' => $schema->string()->required(),
            'statement_date' => $schema->string()->required()->description('Y-m-d'),
            'statement_balance' => $schema->integer()->required()->description('Cents.'),
            'confirm' => $schema->boolean()->description('Must be true to reconcile.'),
        ];
    }
}
