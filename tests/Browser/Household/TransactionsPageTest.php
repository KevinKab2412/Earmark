<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\PayeeRule;
use App\Models\Transaction;

it('creates an expense with a category and memo', function () {
    $this->travelTo('2026-09-07 12:00:00');

    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->create([
        'household_id' => $household->id,
        'name' => 'Daily Chequing',
    ]);
    $category = $household->categories()->where('name', 'Groceries')->firstOrFail();

    visit('/household/transactions')
        ->click('@open-create-transaction')
        ->select('account_id', $account->id)
        ->fill('payee', 'Loblaws')
        ->select('category_id', $category->id)
        ->fill('amount', '-7250')
        ->fill('memo', 'Weekly shop')
        ->click('@submit-create-transaction')
        ->assertSee('Loblaws')
        ->assertSee('Groceries')
        ->assertSee('-$72.50');

    $this->assertDatabaseHas('transactions', [
        'household_id' => $household->id,
        'payee' => 'Loblaws',
        'amount' => -7250,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'memo' => 'Weekly shop',
    ]);
});

it('opens a budget transaction and edits its category and matching rule', function () {
    $this->travelTo('2026-11-01 12:00:00');

    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->create(['household_id' => $household->id, 'name' => 'Daily Chequing']);
    $groceries = $household->categories()->where('name', 'Groceries')->firstOrFail();
    $restaurants = $household->categories()->where('name', 'Restaurants')->firstOrFail();
    $ruleCategory = Category::factory()->create([
        'household_id' => $household->id,
        'category_group_id' => $groceries->category_group_id,
        'name' => 'Rule Test Category',
        'starting_month' => now()->startOfMonth()->toDateString(),
    ]);
    $transaction = Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => $groceries->id,
        'payee' => 'Loblaws #5025',
        'amount' => -7250,
        'date' => '2026-11-01',
        'created_by_user_id' => $user->id,
    ]);
    $rule = PayeeRule::factory()->create([
        'household_id' => $household->id,
        'pattern' => 'loblaws',
        'category_id' => $groceries->id,
    ]);

    visit('/household/plan?year=2026&month=11')
        ->resize(1440, 1000)
        ->click('a[href*="/household/plan/categories/'.$groceries->id.'"]')
        ->waitForText('Loblaws #5025')
        ->click('@budget-transaction-link')
        ->assertSee('Loblaws #5025')
        ->assertSee('Active rule “loblaws” currently matches this payee.')
        ->screenshot(false, 'budget-transaction-detail')
        ->select('#transaction-category', $restaurants->id)
        ->click('@save-transaction-category')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('transactions', [
        'id' => $transaction->id,
        'category_id' => $restaurants->id,
    ]);

    $page = visit(route('household.transactions.show', [
        'transaction' => $transaction->id,
        'from_category_id' => $groceries->id,
        'year' => 2026,
        'month' => 11,
    ]))
        ->click('@edit-matching-rule')
        ->select('#rule-category', $ruleCategory->id)
        ->screenshot(false, 'budget-transaction-rule-editor')
        ->click('@save-payee-rule')
        ->assertSee('Active rule “loblaws” currently matches this payee.')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('payee_rules', [
        'id' => $rule->id,
        'category_id' => $ruleCategory->id,
    ]);
    $this->assertDatabaseHas('transactions', [
        'id' => $transaction->id,
        'category_id' => $restaurants->id,
    ]);
});

it('posts income without assigning it to a category', function () {
    $this->travelTo('2026-09-07 12:00:00');

    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->create([
        'household_id' => $household->id,
        'name' => 'Daily Chequing',
    ]);
    visit('/household/transactions')
        ->click('@open-create-transaction')
        ->select('account_id', $account->id)
        ->fill('payee', 'Payroll')
        ->fill('amount', '200000')
        ->click('@submit-create-transaction')
        ->assertSee('Payroll')
        ->assertSee('$2,000.00');

    $this->assertDatabaseHas('transactions', [
        'household_id' => $household->id,
        'payee' => 'Payroll',
        'amount' => 200000,
        'category_id' => null,
    ]);
});

it('prefills category from a payee rule', function () {
    $this->travelTo('2026-09-07 12:00:00');

    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->create([
        'household_id' => $household->id,
        'name' => 'Daily Chequing',
    ]);
    $category = $household->categories()->where('name', 'Groceries')->firstOrFail();
    PayeeRule::factory()->create([
        'household_id' => $household->id,
        'pattern' => 'loblaws',
        'category_id' => $category->id,
    ]);

    visit('/household/transactions')
        ->click('@open-create-transaction')
        ->select('account_id', $account->id)
        ->fill('payee', 'LOBLAWS #5025')
        ->fill('amount', '-7250')
        ->assertSee('Prefilled from payee rule')
        ->click('@submit-create-transaction')
        ->assertSee('LOBLAWS #5025')
        ->assertSee('Groceries')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('transactions', [
        'household_id' => $household->id,
        'payee' => 'LOBLAWS #5025',
        'category_id' => $category->id,
        'amount' => -7250,
    ]);
});

it('opens the transfers page from transactions', function () {
    actingAsOwner();

    visit('/household/transactions')
        ->click('Transfers')
        ->assertPathIs('/household/transfers')
        ->assertSee('No transfers yet');
});
