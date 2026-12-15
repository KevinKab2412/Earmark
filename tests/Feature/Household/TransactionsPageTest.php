<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\PayeeRule;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

test('transactions index renders', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('household.transactions.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('household/Transactions')->has('transactions'));
});

test('transaction detail shows one household transaction and its matching payee rule', function () {
    $user = User::factory()->create();
    $household = $user->household();
    $account = Account::factory()->create(['household_id' => $household->id]);
    $category = Category::factory()->create(['household_id' => $household->id]);
    $transaction = Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'payee' => 'Loblaws #5025',
        'created_by_user_id' => $user->id,
    ]);
    $rule = PayeeRule::factory()->create([
        'household_id' => $household->id,
        'pattern' => 'loblaws',
        'category_id' => $category->id,
    ]);

    $this->actingAs($user)
        ->get(route('household.transactions.show', [
            'transaction' => $transaction->id,
            'from_category_id' => $category->id,
            'year' => 2026,
            'month' => 8,
            'page' => 2,
        ]))
        ->assertInertia(fn (Assert $page) => $page
            ->component('household/TransactionDetail')
            ->where('transaction.id', $transaction->id)
            ->where('transaction.payee', 'Loblaws #5025')
            ->where('transaction.categoryId', $category->id)
            ->where('matchingRule.id', $rule->id)
            ->where('matchingRule.categoryId', $category->id)
            ->where('backHref', route('household.plan.categories.show', [
                'category' => $category->id,
                'year' => 2026,
                'month' => 8,
                'page' => 2,
            ]))
        );
});

test('transaction detail shows the category allocations for a split transaction', function () {
    $user = User::factory()->create();
    $household = $user->household();
    $account = Account::factory()->create(['household_id' => $household->id]);
    $category = Category::factory()->create(['household_id' => $household->id]);
    $transaction = Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => null,
        'is_split' => true,
        'amount' => -5000,
        'created_by_user_id' => $user->id,
    ]);
    TransactionSplit::factory()->create([
        'transaction_id' => $transaction->id,
        'category_id' => $category->id,
        'amount' => -3000,
    ]);
    TransactionSplit::factory()->create([
        'transaction_id' => $transaction->id,
        'category_id' => null,
        'amount' => -2000,
    ]);

    $this->actingAs($user)
        ->get(route('household.transactions.show', $transaction))
        ->assertInertia(fn (Assert $page) => $page
            ->component('household/TransactionDetail')
            ->where('transaction.isSplit', true)
            ->has('transaction.splits', 2)
            ->where('transaction.splits.0.categoryId', $category->id)
            ->where('transaction.splits.1.categoryId', null)
        );
});

test('transaction detail provides the paired transfer for either side of the transfer', function () {
    $user = User::factory()->create();
    $household = $user->household();
    $from = Account::factory()->create(['household_id' => $household->id, 'name' => 'Chequing']);
    $to = Account::factory()->create(['household_id' => $household->id, 'name' => 'Savings']);
    $category = $household->categories()
        ->whereHas('group', fn ($query) => $query->where('direction', 'transfer'))
        ->firstOrFail();
    $pairId = (string) Str::ulid();
    $outflow = Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $from->id,
        'category_id' => $category->id,
        'transfer_pair_id' => $pairId,
        'amount' => -25000,
        'created_by_user_id' => $user->id,
    ]);
    $inflow = Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $to->id,
        'category_id' => $category->id,
        'transfer_pair_id' => $pairId,
        'amount' => 25000,
        'created_by_user_id' => $user->id,
    ]);

    $this->actingAs($user)
        ->get(route('household.transactions.show', $inflow))
        ->assertInertia(fn (Assert $page) => $page
            ->component('household/TransactionDetail')
            ->where('transfer.id', $outflow->id)
            ->where('transfer.from', 'Chequing')
            ->where('transfer.to', 'Savings')
            ->where('transfer.categoryId', $category->id)
            ->where('transfer.amount', 25000)
        );
});

test('transaction detail returns not found for another household transaction', function () {
    $user = User::factory()->create();
    $foreignTransaction = Transaction::factory()->create();

    $this->actingAs($user)
        ->get(route('household.transactions.show', $foreignTransaction))
        ->assertNotFound();
});

test('transactions index lists household transactions newest-first', function () {
    $user = User::factory()->create();
    $household = $user->household();
    $account = Account::factory()->create(['household_id' => $household->id]);

    Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'payee' => 'Older',
        'date' => '2026-01-01',
        'created_by_user_id' => $user->id,
    ]);
    Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'payee' => 'Newer',
        'date' => '2026-06-01',
        'created_by_user_id' => $user->id,
    ]);
    Transaction::factory()->create(['payee' => 'Other House']);

    $this->actingAs($user)
        ->get(route('household.transactions.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('household/Transactions')
            ->has('transactions.data', 2)
            ->where('transactions.data.0.payee', 'Newer')
            ->where('transactions.data.1.payee', 'Older')
        );
});

test('creating a transaction assigns its spending category', function () {
    $user = User::factory()->create();
    $household = $user->household();
    $account = Account::factory()->create(['household_id' => $household->id]);
    $category = Category::factory()->create(['household_id' => $household->id]);

    $this->actingAs($user)
        ->post(route('household.transactions.store'), [
            'date' => '2026-06-23',
            'account_id' => $account->id,
            'payee' => 'Loblaws',
            'category_id' => $category->id,
            'amount' => -7250,
            'memo' => 'Weekly groceries',
        ])
        ->assertRedirect(route('household.transactions.index'));

    $this->assertDatabaseHas('transactions', [
        'household_id' => $household->id,
        'payee' => 'Loblaws',
        'account_id' => $account->id,
        'category_id' => $category->id,
        'amount' => -7250,
        'source' => 'manual',
        'created_by_user_id' => $user->id,
    ]);
});

test('income without a category stays unassigned to a budget category', function () {
    $user = User::factory()->create();
    $household = $user->household();
    $account = Account::factory()->create(['household_id' => $household->id]);

    $this->actingAs($user)
        ->post(route('household.transactions.store'), [
            'date' => '2026-06-23',
            'account_id' => $account->id,
            'payee' => 'Salary',
            'amount' => 200000,
        ])
        ->assertRedirect(route('household.transactions.index'));

    $this->assertDatabaseHas('transactions', [
        'payee' => 'Salary',
        'amount' => 200000,
        'category_id' => null,
        'household_id' => $household->id,
    ]);
});

test('create transaction fails for unknown account', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->from(route('household.transactions.index'))
        ->post(route('household.transactions.store'), [
            'date' => '2026-06-23',
            'account_id' => 'does-not-exist',
            'payee' => 'X',
            'amount' => -100,
        ])
        ->assertSessionHasErrors(['account_id']);
});

test('payee suggestion returns its matching category', function () {
    $user = User::factory()->create();
    $household = $user->household();
    $category = Category::factory()->create(['household_id' => $household->id]);
    $rule = PayeeRule::factory()->create([
        'household_id' => $household->id,
        'pattern' => 'loblaws',
        'category_id' => $category->id,
    ]);

    $this->actingAs($user)
        ->get(route('household.transactions.suggest', ['payee' => 'LOBLAWS #5025']))
        ->assertOk()
        ->assertJson(['rule_id' => $rule->id, 'category_id' => $category->id]);
});

test('guests are redirected from the transactions page', function () {
    $this->get(route('household.transactions.index'))
        ->assertRedirect(route('login'));
});
