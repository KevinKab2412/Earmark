<?php

use App\Mcp\Servers\EarmarkServer;
use App\Mcp\Tools\AccountsWriteTool;
use App\Mcp\Tools\CategoriesReadTool;
use App\Mcp\Tools\CategoriesWriteTool;
use App\Mcp\Tools\TransactionsDeleteTool;
use App\Mcp\Tools\TransactionsMarkReviewedTool;
use App\Mcp\Tools\TransactionsReadTool;
use App\Mcp\Tools\TransactionsWriteTool;
use App\Mcp\Tools\TransfersDeleteTool;
use App\Mcp\Tools\TransfersReadTool;
use App\Mcp\Tools\TransfersWriteTool;
use App\Models\Account;
use App\Models\Category;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->household = $this->user->household();
    $this->account = Account::factory()->create(['household_id' => $this->household->id, 'name' => 'Chequing']);
    $this->groceries = $this->household->categories()->where('name', 'Groceries')->firstOrFail();
});

function ledgerRow(Household $household, Account $account, User $user, array $attributes = []): Transaction
{
    return Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => null,
        'created_by_user_id' => $user->id,
        ...$attributes,
    ]);
}

function transferCategory(Household $household): Category
{
    return $household->categories()->where('name', 'Transfer')->firstOrFail();
}

test('accounts_write validates with the web form rules', function () {
    EarmarkServer::actingAs($this->user)->tool(AccountsWriteTool::class, ['action' => 'create', 'name' => '', 'type' => 'chequing'])
        ->assertHasErrors(['name']);

    EarmarkServer::actingAs($this->user)->tool(AccountsWriteTool::class, ['action' => 'archive', 'id' => $this->account->id])
        ->assertOk()
        ->assertStructuredContentPath('account.archived', true);
});

test('transactions_write records a transaction and transactions_read lists it', function () {
    EarmarkServer::actingAs($this->user)->tool(TransactionsWriteTool::class, [
        'action' => 'create', 'date' => '2026-12-10', 'account_id' => $this->account->id,
        'payee' => 'Corner grocer', 'category_id' => $this->groceries->id, 'amount' => -4_250, 'memo' => null,
    ])->assertOk()->assertStructuredContentPath('transaction.amount_cents', -4_250);

    EarmarkServer::actingAs($this->user)->tool(TransactionsReadTool::class, ['action' => 'list'])
        ->assertOk()
        ->assertSee('Corner grocer');
});

test('transactions_write refuses an account from another household', function () {
    $outsider = User::factory()->create();
    $theirAccount = Account::factory()->create(['household_id' => $outsider->household()->id]);

    EarmarkServer::actingAs($this->user)->tool(TransactionsWriteTool::class, [
        'action' => 'create', 'date' => '2026-12-10', 'account_id' => $theirAccount->id, 'payee' => 'Elsewhere', 'amount' => -100,
    ])->assertHasErrors(['account']);

    expect(Transaction::query()->where('payee', 'Elsewhere')->exists())->toBeFalse();
});

test('transactions_delete asks first, then deletes', function () {
    $transaction = ledgerRow($this->household, $this->account, $this->user, ['payee' => 'Coffee', 'amount' => -500, 'date' => '2026-12-01']);

    EarmarkServer::actingAs($this->user)->tool(TransactionsDeleteTool::class, ['id' => $transaction->id])
        ->assertHasErrors(["This would permanently delete 'Coffee'", 'confirm=true']);
    expect($transaction->fresh())->not->toBeNull();

    EarmarkServer::actingAs($this->user)->tool(TransactionsDeleteTool::class, ['id' => $transaction->id, 'confirm' => true])
        ->assertOk()
        ->assertStructuredContentPath('deleted', true);
    expect($transaction->fresh())->toBeNull();
});

test('transactions_delete refuses reconciled rows and transfer legs', function () {
    $reconciled = ledgerRow($this->household, $this->account, $this->user, ['reconciled' => true]);
    $leg = ledgerRow($this->household, $this->account, $this->user);
    $other = ledgerRow($this->household, $this->account, $this->user, ['transfer_pair_id' => $leg->id]);
    $leg->update(['transfer_pair_id' => $other->id]);

    EarmarkServer::actingAs($this->user)->tool(TransactionsDeleteTool::class, ['id' => $reconciled->id, 'confirm' => true])
        ->assertHasErrors(['Reconciled transactions cannot be deleted.']);
    EarmarkServer::actingAs($this->user)->tool(TransactionsDeleteTool::class, ['id' => $leg->id, 'confirm' => true])
        ->assertHasErrors(['Transfers are managed on the transfers page.']);

    EarmarkServer::actingAs($this->user)->tool(TransactionsDeleteTool::class, ['id' => $reconciled->id])
        ->assertHasErrors(['Reconciled transactions cannot be deleted.']);
    EarmarkServer::actingAs($this->user)->tool(TransactionsDeleteTool::class, ['id' => $leg->id])
        ->assertHasErrors(['Transfers are managed on the transfers page.']);

    expect($reconciled->fresh())->not->toBeNull()->and($leg->fresh())->not->toBeNull();
});

test('transactions_mark_reviewed reports the count before marking', function () {
    $rows = collect([1, 2])->map(fn (): Transaction => ledgerRow($this->household, $this->account, $this->user, ['reviewed' => false]));
    $ids = $rows->pluck('id')->all();

    EarmarkServer::actingAs($this->user)->tool(TransactionsMarkReviewedTool::class, ['ids' => $ids, 'reviewed' => true])
        ->assertHasErrors(['This would mark 2 transaction(s) as reviewed.']);
    expect(Transaction::query()->whereIn('id', $ids)->where('reviewed', true)->count())->toBe(0);

    EarmarkServer::actingAs($this->user)->tool(TransactionsMarkReviewedTool::class, ['ids' => $ids, 'reviewed' => true, 'confirm' => true])
        ->assertOk()
        ->assertStructuredContentPath('updated', 2);
    expect(Transaction::query()->whereIn('id', $ids)->where('reviewed', true)->count())->toBe(2);
});

test('transfers can be recorded, listed, and deleted after confirmation', function () {
    $savings = Account::factory()->create(['household_id' => $this->household->id, 'name' => 'Savings', 'type' => 'savings']);

    EarmarkServer::actingAs($this->user)->tool(TransfersWriteTool::class, [
        'action' => 'create', 'date' => '2026-12-05', 'from_account_id' => $this->account->id, 'to_account_id' => $savings->id,
        'category_id' => transferCategory($this->household)->id, 'amount' => 20_000,
    ])->assertOk();

    expect(Transaction::query()->whereNotNull('transfer_pair_id')->count())->toBe(2);
    $outflow = Transaction::query()->where('amount', -20_000)->sole();

    EarmarkServer::actingAs($this->user)->tool(TransfersReadTool::class)->assertOk()->assertSee('Savings');
    EarmarkServer::actingAs($this->user)->tool(TransfersDeleteTool::class, ['id' => $outflow->id])
        ->assertHasErrors(['confirm=true']);
    expect($outflow->fresh())->not->toBeNull();

    EarmarkServer::actingAs($this->user)->tool(TransfersDeleteTool::class, ['id' => $outflow->id, 'confirm' => true])->assertOk();
    expect($outflow->fresh())->toBeNull();
});

test('transfers_delete refuses a transaction that is not a transfer', function () {
    $plain = ledgerRow($this->household, $this->account, $this->user);

    EarmarkServer::actingAs($this->user)->tool(TransfersDeleteTool::class, ['id' => $plain->id, 'confirm' => true])
        ->assertHasErrors();
    EarmarkServer::actingAs($this->user)->tool(TransfersDeleteTool::class, ['id' => $plain->id])
        ->assertHasErrors(['not a transfer']);
    expect($plain->fresh())->not->toBeNull();
});

test('categories can be created and are listed by group', function () {
    $group = $this->groceries->group;

    EarmarkServer::actingAs($this->user)->tool(CategoriesWriteTool::class, [
        'action' => 'create_category', 'name' => 'Pet food', 'category_group_id' => $group->id,
    ])->assertOk();

    EarmarkServer::actingAs($this->user)->tool(CategoriesReadTool::class)->assertOk()->assertSee('Pet food');
    EarmarkServer::actingAs($this->user)->tool(CategoriesWriteTool::class, ['action' => 'rename_everything'])
        ->assertHasErrors(['Unknown action']);
});

test('tool arguments are cleaned the way the web app cleans form input', function () {
    EarmarkServer::actingAs($this->user)->tool(AccountsWriteTool::class, [
        'action' => 'create', 'name' => '  Joint chequing  ', 'institution' => '', 'type' => 'chequing',
        'starting_balance' => 0, 'starting_balance_date' => '2026-12-01',
    ])->assertOk();

    $account = Account::query()->where('name', 'Joint chequing')->sole();
    expect($account->getRawOriginal('institution'))->toBeNull();
});
