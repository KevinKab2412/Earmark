<?php

namespace App\Mcp\Tools;

use App\Actions\Accounts\CreateAccount;
use App\Actions\Accounts\ReorderAccounts;
use App\Actions\Accounts\SetAccountArchived;
use App\Actions\Accounts\UpdateAccount;
use App\Http\Requests\Household\ReorderAccountsRequest;
use App\Http\Requests\Household\StoreAccountRequest;
use App\Http\Requests\Household\UpdateAccountRequest;
use App\Models\Account;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('accounts_write')]
#[Description('Create, update, archive, restore or reorder household accounts. Amounts are integer cents. create/update take name, type, starting_balance (cents), starting_balance_date (Y-m-d) and optional institution and owner_user_id. archive and restore take id. reorder takes ids, the active accounts in their new order.')]
class AccountsWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'create' => $this->shaped(app(CreateAccount::class)->handle(
                $this->validated(StoreAccountRequest::class, $this->formInput($request), $user),
                $household,
            )),
            'update' => $this->update($request, $user, $household),
            'archive' => $this->shaped(app(SetAccountArchived::class)->handle($this->findInHousehold(Account::class, $request->get('id'), $household), true)),
            'restore' => $this->shaped(app(SetAccountArchived::class)->handle($this->findInHousehold(Account::class, $request->get('id'), $household), false)),
            'reorder' => $this->reorder($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function update(Request $request, User $user, Household $household): ResponseFactory
    {
        $account = $this->findInHousehold(Account::class, $request->get('id'), $household);
        $data = $this->validated(UpdateAccountRequest::class, $this->formInput($request), $user, ['account' => $account], 'PATCH');

        return $this->shaped(app(UpdateAccount::class)->handle($account, $data));
    }

    private function reorder(Request $request, User $user, Household $household): ResponseFactory
    {
        $ids = $this->validated(ReorderAccountsRequest::class, $this->formInput($request), $user)['ids'];
        app(ReorderAccounts::class)->handle($household, $ids);

        return Response::structured(['reordered' => true, 'ids' => $ids]);
    }

    private function shaped(Account $account): ResponseFactory
    {
        $account->refresh();

        return Response::structured(['account' => [
            'id' => $account->id,
            'name' => $account->name,
            'institution' => $account->institution,
            'type' => $account->type,
            'currency' => $account->currency,
            'owner_user_id' => $account->owner_user_id,
            'starting_balance_cents' => $account->starting_balance,
            'starting_balance_date' => $account->starting_balance_date->toDateString(),
            'archived' => $account->archived,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update', 'archive', 'restore', 'reorder'])->required(),
            'id' => $schema->string()->description('Account id for update, archive and restore.'),
            'name' => $schema->string(),
            'institution' => $schema->string(),
            'type' => $schema->string()->enum(array_keys(Account::TYPES)),
            'owner_user_id' => $schema->integer()->description('A household member id, or omit for a joint account.'),
            'starting_balance' => $schema->integer()->description('Integer cents.'),
            'starting_balance_date' => $schema->string()->description('Y-m-d'),
            'ids' => $schema->array()->items($schema->string())->description('reorder: account ids in their new order.'),
        ];
    }
}
