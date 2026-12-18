<?php

use App\Mcp\Servers\EarmarkServer;
use App\Mcp\Tools\AccountsReadTool;
use App\Mcp\Tools\EarmarkTool;
use App\Mcp\Tools\GoalsDeleteTool;
use App\Mcp\Tools\HoldingsWriteTool;
use App\Mcp\Tools\TransactionsDeleteTool;
use App\Mcp\Tools\TransactionsReadTool;
use App\Models\Account;
use App\Models\Goal;
use App\Models\Holding;
use App\Models\Transaction;
use App\Models\User;

/**
 * @return list<class-string<EarmarkTool>>
 */
function earmarkTools(): array
{
    return (new ReflectionClass(EarmarkServer::class))->getProperty('tools')->getDefaultValue();
}

function advisorOf(User $owner): User
{
    $advisor = User::factory()->create();
    $advisor->households()->detach();
    $owner->household()->members()->attach($advisor->id, ['role' => 'advisor']);

    return $advisor->refresh();
}

test('an advisor cannot run any tool that writes or deletes', function () {
    $owner = User::factory()->create();
    $advisor = advisorOf($owner);
    $account = Account::factory()->create(['household_id' => $owner->household()->id]);
    $changing = collect(earmarkTools())->reject(fn (string $tool): bool => app($tool)->annotations()['readOnlyHint'] ?? false);

    expect($changing)->toHaveCount(29);

    foreach ($changing as $tool) {
        EarmarkServer::actingAs($advisor)
            ->tool($tool, ['action' => 'create', 'id' => $account->id, 'name' => 'Advisor edit', 'confirm' => true])
            ->assertHasErrors(['Advisors have read-only access to this household.']);
    }

    expect($account->fresh()->name)->not->toBe('Advisor edit')
        ->and($owner->household()->accounts()->count())->toBe(1);
});

test('an advisor can read the household they advise', function () {
    $owner = User::factory()->create();
    $account = Account::factory()->create(['household_id' => $owner->household()->id, 'name' => 'Joint chequing']);

    EarmarkServer::actingAs(advisorOf($owner))->tool(AccountsReadTool::class)
        ->assertOk()
        ->assertStructuredContentPath('accounts.0.id', $account->id);
});

test('the read tools are annotated read-only and every other tool is not', function () {
    $readOnly = collect(earmarkTools())
        ->filter(fn (string $tool): bool => app($tool)->annotations()['readOnlyHint'] ?? false)
        ->map(fn (string $tool): string => app($tool)->name());

    expect($readOnly->every(fn (string $name): bool => str_ends_with($name, '_read')))->toBeTrue()
        ->and($readOnly)->toHaveCount(19);
});

test('records from another household are not found', function () {
    $user = User::factory()->create();
    $outsider = User::factory()->create();
    $theirs = $outsider->household();
    $transaction = Transaction::factory()->create([
        'household_id' => $theirs->id,
        'account_id' => Account::factory()->create(['household_id' => $theirs->id])->id,
        'category_id' => null,
        'created_by_user_id' => $outsider->id,
    ]);
    $goal = Goal::factory()->create(['household_id' => $theirs->id, 'created_by_user_id' => $outsider->id]);
    $holding = Holding::factory()->create(['household_id' => $theirs->id, 'created_by_user_id' => $outsider->id]);

    EarmarkServer::actingAs($user)->tool(TransactionsReadTool::class, ['action' => 'show', 'id' => $transaction->id])
        ->assertHasErrors(['That record was not found in this household.']);
    EarmarkServer::actingAs($user)->tool(TransactionsDeleteTool::class, ['id' => $transaction->id, 'confirm' => true])
        ->assertHasErrors(['That record was not found in this household.']);
    EarmarkServer::actingAs($user)->tool(GoalsDeleteTool::class, ['id' => $goal->id, 'confirm' => true])
        ->assertHasErrors(['That record was not found in this household.']);
    EarmarkServer::actingAs($user)->tool(HoldingsWriteTool::class, ['action' => 'update', 'id' => $holding->id, 'name' => 'Taken'])
        ->assertHasErrors(['That record was not found in this household.']);

    expect($transaction->fresh())->not->toBeNull()
        ->and($goal->fresh())->not->toBeNull()
        ->and($holding->fresh()->name)->not->toBe('Taken');
});
