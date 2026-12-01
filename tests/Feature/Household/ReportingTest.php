<?php

use App\Actions\Transactions\TransferFunds;
use App\Models\Account;
use App\Models\Category;
use App\Models\SavedReport;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\CategoryBudgetService;
use App\Services\Reporting\ReportingService;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

function reportTxn(User $user, array $attributes = []): Transaction
{
    $household = $user->household();

    return Transaction::factory()->create(array_merge([
        'household_id' => $household->id,
        'account_id' => Account::factory()->create(['household_id' => $household->id])->id,
        'category_id' => null,
        'transfer_pair_id' => null,
        'excluded_from_reports' => false,
        'created_by_user_id' => $user->id,
    ], $attributes));
}

test('cash flow totals reconcile and exclude hidden rows and transfers', function () {
    $user = User::factory()->create();
    reportTxn($user, ['amount' => 10000, 'date' => '2026-06-01']);
    reportTxn($user, ['amount' => -3000, 'date' => '2026-06-02']);
    reportTxn($user, ['amount' => -9999, 'date' => '2026-06-03', 'excluded_from_reports' => true]);
    reportTxn($user, ['amount' => -5000, 'date' => '2026-06-04', 'transfer_pair_id' => Str::ulid()]);

    $cashFlow = app(ReportingService::class)->cashFlow($user->household(), ['from' => '2026-06-01', 'to' => '2026-06-30']);

    expect($cashFlow['income_cents'])->toBe(10000)
        ->and($cashFlow['expense_cents'])->toBe(-3000)
        ->and($cashFlow['net_cents'])->toBe(7000);
});

test('cash flow pages direct and split activity while totaling the full filtered ledger', function () {
    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->for($household)->create();
    $category = $household->categories()->where('name', 'Groceries')->sole();
    $entries = Transaction::factory()->for($household)->for($account)->for($user, 'createdBy');
    $entries->count(50)->create([
        'category_id' => $category->id,
        'date' => '2026-06-30',
        'amount' => -100,
    ]);
    $splitEntry = $entries->create([
        'category_id' => null,
        'date' => '2026-06-01',
        'amount' => 2500,
        'is_split' => true,
        'payee' => 'Split refund',
    ]);
    TransactionSplit::factory()->for($splitEntry)->for($category)->create(['amount' => 2000]);
    $hiddenEntry = $entries->create([
        'category_id' => null,
        'date' => '2026-06-30',
        'amount' => -9000,
        'is_split' => true,
        'excluded_from_reports' => true,
    ]);
    TransactionSplit::factory()->for($hiddenEntry)->for($category)->create(['amount' => -9000]);
    $entries->create([
        'category_id' => $category->id,
        'date' => '2026-07-01',
        'amount' => -8000,
    ]);

    $filters = [
        'account_id' => $account->id,
        'category_id' => $category->id,
        'from' => '2026-06-01',
        'to' => '2026-06-30',
    ];
    $this->get(route('household.reports.index', $filters))
        ->assertInertia(fn (Assert $page) => $page
            ->where('result.income', '$20.00')
            ->where('result.expense', '-$50.00')
            ->where('result.net', '-$30.00')
            ->has('result.drilldown.data', 50)
            ->where('result.drilldown.data.0.date', '2026-06-30')
            ->missing('result.drilldown.data.0.account')
            ->missing('result.drilldown.data.0.amount_cents')
            ->where('result.drilldown.prev_page_url', null)
            ->where('result.drilldown.next_page_url', route('household.reports.index', [...$filters, 'page' => 2]))
        );

    $this->get(route('household.reports.index', [...$filters, 'page' => 2]))
        ->assertInertia(fn (Assert $page) => $page
            ->where('result.net', '-$30.00')
            ->has('result.drilldown.data', 1)
            ->where('result.drilldown.data.0.payee', 'Split refund')
            ->where('result.drilldown.data.0.category', 'Groceries')
            ->where('result.drilldown.data.0.amount', '$20.00')
            ->where('result.drilldown.next_page_url', null)
            ->reloadOnly('result', fn (Assert $reload) => $reload
                ->has('result.drilldown.data', 1)
                ->missing('accounts')
                ->missing('categories')
                ->missing('savedReports')
            )
        );
});

test('credit card payments stay out of expense reports and category activity', function () {
    $user = User::factory()->create();
    $household = $user->household();
    $card = Account::factory()->create(['household_id' => $household->id, 'type' => 'credit_card']);
    $checking = Account::factory()->create(['household_id' => $household->id]);
    $food = Category::factory()->create(['household_id' => $household->id, 'name' => 'Card Purchase']);
    $food->forceFill(['created_at' => '2026-06-01 00:00:00'])->saveQuietly();
    $paymentCategory = Category::query()
        ->where('household_id', $household->id)
        ->where('name', 'Credit Card Payment')
        ->sole();

    reportTxn($user, [
        'account_id' => $card->id,
        'amount' => -12000,
        'date' => '2026-06-10',
        'category_id' => $food->id,
    ]);
    reportTxn($user, [
        'account_id' => $checking->id,
        'amount' => -12000,
        'date' => '2026-06-19',
        'category_id' => $paymentCategory->id,
    ]);
    TransferFunds::run([
        'date' => '2026-06-20',
        'from_account_id' => $checking->id,
        'to_account_id' => $card->id,
        'category_id' => $paymentCategory->id,
        'amount' => 12000,
        'memo' => null,
    ], $user, $household);

    $filters = ['from' => '2026-06-01', 'to' => '2026-06-30'];
    $cashFlow = app(ReportingService::class)->cashFlow($household, $filters);
    $category = app(CategoryBudgetService::class)->summaryForMonth($food, 2026, 6);
    $paymentCategoryActivity = app(CategoryBudgetService::class)->summaryForMonth($paymentCategory, 2026, 6);

    expect($cashFlow['expense_cents'])->toBe(-12000)
        ->and($category['activity'])->toBe(-12000)
        ->and($paymentCategoryActivity['activity'])->toBe(0)
        ->and(Transaction::query()->whereNotNull('transfer_pair_id')->count())->toBe(2);
});

test('spending by category reconciles to the filtered rows', function () {
    $user = User::factory()->create();
    $household = $user->household();
    $food = Category::factory()->create(['household_id' => $household->id, 'name' => 'Food']);
    $gas = Category::factory()->create(['household_id' => $household->id, 'name' => 'Test Fuel']);
    reportTxn($user, ['amount' => -6000, 'category_id' => $food->id, 'date' => '2026-06-01']);
    reportTxn($user, ['amount' => -2000, 'category_id' => $food->id, 'date' => '2026-06-02']);
    reportTxn($user, ['amount' => -4000, 'category_id' => $gas->id, 'date' => '2026-06-03']);

    $rows = collect(app(ReportingService::class)->byCategory($household, [], 'expense'));

    expect((int) $rows->sum('total_cents'))->toBe(-12000)
        ->and($rows->firstWhere('category', 'Food')['total_cents'])->toBe(-8000);
});

test('category reports sum matching transactions and splits on the page and in CSV', function (
    string $type,
    string $categoryName,
    string $oppositeCategoryName,
    int $sign,
    string $categoryTotal,
    string $uncategorizedTotal,
) {
    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->for($household)->create();
    $category = $household->categories()->where('name', $categoryName)->sole();
    $oppositeCategory = $household->categories()->where('name', $oppositeCategoryName)->sole();
    $uncategorized = Category::factory()->for($household)->for($category->group, 'group')->create([
        'name' => 'Uncategorized',
    ]);
    $entries = Transaction::factory()->for($household)->for($account)->for($user, 'createdBy');
    $entry = ['date' => '2026-06-01', 'category_id' => $category->id, 'amount' => $sign * 300];
    $entries->create($entry);
    $entries->create([...$entry, 'amount' => -$entry['amount']]);
    $entries->create([...$entry, 'category_id' => $oppositeCategory->id]);
    $entries->create([...$entry, 'date' => '2026-07-01']);
    $entries->create([...$entry, 'category_id' => $uncategorized->id, 'amount' => $sign * 50]);
    $otherAccount = Account::factory()->for($household)->create();
    $entries->create([...$entry, 'account_id' => $otherAccount->id]);

    $splitAttributes = ['date' => '2026-06-30', 'category_id' => null, 'amount' => $sign * 500, 'is_split' => true];
    $split = $entries->create($splitAttributes);
    TransactionSplit::factory()->for($split)->for($category)->create(['amount' => $sign * 400]);
    TransactionSplit::factory()->for($split)->create(['category_id' => null, 'amount' => $sign * 100]);

    foreach ([['excluded_from_reports' => true], ['transfer_pair_id' => (string) Str::ulid()]] as $exclusion) {
        $excluded = $entries->create([...$splitAttributes, ...$exclusion]);
        TransactionSplit::factory()->for($excluded)->for($category)->create(['amount' => $sign * 500]);
    }

    $filters = ['type' => $type, 'account_id' => $account->id, 'from' => '2026-06-01', 'to' => '2026-06-30'];
    $this->get(route('household.reports.index', $filters))
        ->assertInertia(fn (Assert $page) => $page
            ->where('result.rows', fn ($rows): bool => $rows->pluck('value', 'label')->sortKeys()->all() === [
                $categoryName => $categoryTotal,
                'Uncategorized' => $uncategorizedTotal,
            ])
        );

    $csv = $this->get(route('household.reports.export', [...$filters, 'category_id' => $category->id]))->assertOk();

    expect(trim($csv->getContent()))->toBe("Category,Amount\n{$categoryName},{$categoryTotal}");
})->with([
    'spending' => ['spending', 'Groceries', 'Paychecks', -1, '-$7.00', '-$1.50'],
    'income' => ['income', 'Paychecks', 'Groceries', 1, '$7.00', '$1.50'],
]);

test('a report can be exported as CSV', function () {
    $user = User::factory()->create();
    reportTxn($user, ['amount' => -3000, 'payee' => 'Loblaws', 'date' => '2026-06-01']);

    $response = $this->actingAs($user)->get(route('household.reports.export', ['type' => 'cash_flow']));

    $response->assertOk();
    expect($response->headers->get('Content-Type'))->toContain('text/csv');
    expect($response->getContent())->toContain('Loblaws');
});

test('a saved report can be created and reopened', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->post(route('household.reports.store'), [
        'name' => 'Q2 spending',
        'type' => 'spending',
        'filters' => ['from' => '2026-04-01', 'to' => '2026-06-30'],
    ])->assertSessionHasNoErrors();

    $this->actingAs($user)->get(route('household.reports.index'))
        ->assertInertia(fn ($page) => $page->component('household/Reports')->has('savedReports', 1));
});

test('the budget report reconciles to the budget service', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('household.reports.index', ['type' => 'budget']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->where('type', 'budget')->has('result.rows'));
});

test('the budget report and CSV carry only the balance after the most recent rollover reset', function () {
    $this->travelTo('2026-06-15 12:00:00');
    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->for($household)->create();
    $category = Category::factory()->for($household)->create([
        'name' => 'Rollover probe',
        'starting_month' => '2026-01-01',
        'starting_balance' => 3000,
    ]);
    $category->budgetPlans()->create(['effective_month' => '2025-12-01', 'planned_amount' => 1000]);
    $category->budgetPlans()->create(['effective_month' => '2026-05-01', 'planned_amount' => 1500]);
    foreach (['01-01' => true, '03-01' => false, '03-15' => true, '05-01' => true, '06-01' => false, '07-01' => true] as $date => $enabled) {
        $category->rolloverSettings()->create(['effective_month' => "2026-{$date}", 'enabled' => $enabled]);
    }
    $entries = Transaction::factory()->for($household)->for($account)->for($user, 'createdBy')->for($category);
    $entries->create(['date' => '2026-03-20', 'amount' => -8000]);
    $entries->create(['date' => '2026-04-10', 'amount' => -2000]);
    $entries->create(['date' => '2026-06-10', 'amount' => -300]);

    $filters = ['type' => 'budget', 'year' => 2026, 'month' => 6];
    $this->get(route('household.reports.index', $filters))
        ->assertInertia(fn (Assert $page) => $page
            ->where('result.rows', fn ($rows): bool => $rows->firstWhere('label', 'Rollover probe')['value'] === '$17.00')
        );

    $csv = $this->get(route('household.reports.export', [...$filters, 'month' => 7]))->assertOk();

    expect($csv->getContent())->toContain('"Rollover probe",$15.00');
});

test('a user cannot delete another household saved report', function () {
    $user = User::factory()->create();
    $other = SavedReport::factory()->create();

    $this->actingAs($user)->delete(route('household.reports.destroy', $other))->assertNotFound();
});
