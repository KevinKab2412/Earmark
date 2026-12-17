<?php

namespace App\Mcp\Tools;

use App\Models\Account;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('accounts_read')]
#[Description('List the household\'s accounts (active, then archived) with type, owner and starting balance in integer cents. Also returns the account types and household members you can use when creating an account.')]
#[IsReadOnly]
class AccountsReadTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $shape = fn (Account $account): array => [
            'id' => $account->id,
            'name' => $account->name,
            'institution' => $account->institution,
            'type' => $account->type,
            'currency' => $account->currency,
            'owner_user_id' => $account->owner_user_id,
            'owner' => $account->owner?->name,
            'starting_balance_cents' => $account->starting_balance,
            'starting_balance_date' => $account->starting_balance_date->toDateString(),
            'archived' => $account->archived,
        ];

        return Response::structured([
            'accounts' => $household->accounts()->with('owner:id,name')
                ->where('archived', false)
                ->orderBy('sort_order')->orderBy('name')
                ->get()->map($shape)->all(),
            'archived_accounts' => $household->accounts()->with('owner:id,name')
                ->where('archived', true)
                ->orderBy('name')
                ->get()->map($shape)->all(),
            'types' => Account::TYPES,
            'members' => $household->members()->get(['users.id', 'users.name'])
                ->map(fn (User $member): array => ['id' => $member->id, 'name' => $member->name])->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
