<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Household\ReconcileAccountRequest;
use App\Models\Account;
use App\Models\Household;
use App\Models\Reconciliation;
use App\Models\User;
use App\Services\Reconciliation\ReconciliationService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('reconciliation_read')]
#[Description('history: past reconciliations, newest first. preview: compare a statement balance with Earmark\'s cleared balance for an account at a date, without reconciling: account_id, statement_date (Y-m-d), statement_balance (cents). Returns the calculated balance and the discrepancy in cents.')]
#[IsReadOnly]
class ReconciliationReadTool extends EarmarkTool
{
    public function __construct(private ReconciliationService $reconciliation) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'history' => Response::structured(['reconciliations' => Reconciliation::query()
                ->where('household_id', $household->id)
                ->with('account:id,name')
                ->orderByDesc('reconciled_at')
                ->limit($this->limit($request))
                ->get()
                ->map(fn (Reconciliation $reconciliation): array => [
                    'id' => $reconciliation->id,
                    'account_id' => $reconciliation->account_id,
                    'account' => $reconciliation->account?->name,
                    'statement_date' => $reconciliation->statement_date->toDateString(),
                    'statement_balance_cents' => $reconciliation->statement_balance,
                    'status' => $reconciliation->status,
                ])->all()]),
            'preview' => $this->preview($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function preview(Request $request, User $user, Household $household): ResponseFactory
    {
        $data = $this->validated(ReconcileAccountRequest::class, $this->formInput($request), $user);
        $account = $this->findInHousehold(Account::class, $data['account_id'], $household);
        $calculated = $this->reconciliation->calculatedBalance($account, $data['statement_date']);
        $discrepancy = $data['statement_balance'] - $calculated;

        return Response::structured([
            'calculated_cents' => $calculated,
            'discrepancy_cents' => $discrepancy,
            'matched' => $discrepancy === 0,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['history', 'preview'])->required(),
            'account_id' => $schema->string(),
            'statement_date' => $schema->string()->description('Y-m-d'),
            'statement_balance' => $schema->integer()->description('Cents.'),
            'limit' => $schema->integer()->min(1)->max(200)->description('history: default 50.'),
        ];
    }
}
