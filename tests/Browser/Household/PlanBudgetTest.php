<?php

use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryBudgetMove;
use App\Models\CategoryBudgetPlan;
use App\Models\Transaction;

it('prefills a positive source when opening move budget and saves the chosen amount', function () {
    $this->travelTo('2026-11-01 12:00:00');

    $user = actingAsOwner(['name' => 'Pixel Baseline']);
    $household = $user->household();
    $from = $household->categories()->where('name', 'Groceries')->firstOrFail();
    $to = $household->categories()->where('name', 'Restaurants')->firstOrFail();
    $account = Account::factory()->create(['household_id' => $household->id]);

    $from->budgetPlans()->whereDate('effective_month', now()->startOfMonth()->toDateString())->update([
        'planned_amount' => 33300,
    ]);
    Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => $to->id,
        'amount' => -49100,
        'date' => now()->toDateString(),
        'created_by_user_id' => $user->id,
    ]);

    visit('/household/plan')
        ->resize(1762, 1014)
        ->click('[data-category-id="'.$from->id.'"]')
        ->assertSee('Move Budget')
        ->assertSeeIn('[data-test="move-from-picker"]', 'Groceries')
        ->assertSeeIn('[data-test="move-to-picker"]', 'Choose a category')
        ->assertValue('#move-amount', '333')
        ->assertNoJavaScriptErrors()
        ->assertScreenshotMatches()
        ->assertDisabled('@submit-move-money')
        ->click('[data-test="move-to-picker"]')
        ->click('[data-test="move-to-option-'.$to->id.'"]')
        ->fill('#move-amount', '50.00')
        ->assertEnabled('@submit-move-money')
        ->click('@submit-move-money')
        ->assertSee('Funds moved between categories.')
        ->assertNoJavaScriptErrors();

    $move = CategoryBudgetMove::query()->where('household_id', $household->id)->sole();
    expect($move->from_category_id)->toBe($from->id)
        ->and($move->to_category_id)->toBe($to->id)
        ->and($move->amount)->toBe(5000);
});

it('prefills an overspent category as the destination and an available source', function () {
    $this->travelTo('2026-11-01 12:00:00');

    $user = actingAsOwner(['name' => 'Pixel Baseline']);
    $household = $user->household();
    $from = $household->categories()->where('name', 'Groceries')->firstOrFail();
    $to = $household->categories()->where('name', 'Restaurants')->firstOrFail();
    $account = Account::factory()->create(['household_id' => $household->id]);

    $from->budgetPlans()->whereDate('effective_month', now()->startOfMonth()->toDateString())->update([
        'planned_amount' => 33300,
    ]);
    Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => $to->id,
        'amount' => -49100,
        'date' => now()->toDateString(),
        'created_by_user_id' => $user->id,
    ]);

    visit('/household/plan')
        ->resize(1440, 1000)
        ->click('[data-category-id="'.$to->id.'"]')
        ->assertSeeIn('[data-test="move-from-picker"]', 'Groceries')
        ->assertSeeIn('[data-test="move-to-picker"]', 'Restaurants')
        ->assertValue('#move-amount', '333')
        ->assertNoJavaScriptErrors()
        ->assertScreenshotMatches();
});

it('keeps the move budget panel inside phone and tablet viewports', function () {
    $this->travelTo('2026-11-01 12:00:00');

    $user = actingAsOwner(['name' => 'Pixel Baseline']);
    $category = $user->household()->categories()->where('name', 'Groceries')->firstOrFail();
    $group = $category->group;

    $page = visit('/household/plan')
        ->resize(390, 844)
        ->click('[data-test="show-unbudgeted-'.$group->id.'"]')
        ->click('[data-category-id="'.$category->id.'"]')
        ->assertSee('Move Budget')
        ->assertNoJavaScriptErrors()
        ->assertScreenshotMatches(false);

    foreach ([[320, 420], [390, 844], [768, 1024], [1440, 1000], [1762, 1014]] as [$width, $height]) {
        $page->resize($width, $height);
        $geometry = $page->script('JSON.stringify({left: document.querySelector("[data-test=move-budget]").getBoundingClientRect().left, right: document.querySelector("[data-test=move-budget]").getBoundingClientRect().right, top: document.querySelector("[data-test=move-budget]").getBoundingClientRect().top, bottom: document.querySelector("[data-test=move-budget]").getBoundingClientRect().bottom, width: window.innerWidth, height: window.innerHeight, panelWidth: document.querySelector("[data-test=move-budget]").offsetWidth, panelHeight: document.querySelector("[data-test=move-budget]").offsetHeight})');
        $metrics = is_string($geometry) ? json_decode($geometry, true) : null;

        expect($metrics)->toBeArray()
            ->and($metrics['left'])->toBeGreaterThanOrEqual(0)
            ->and($metrics['right'])->toBeLessThanOrEqual($metrics['width'])
            ->and($metrics['top'])->toBeGreaterThanOrEqual(0)
            ->and($metrics['bottom'])->toBeLessThanOrEqual($metrics['height'])
            ->and($metrics['panelWidth'])->toBeLessThanOrEqual(384)
            ->and($metrics['panelHeight'])->toBeLessThan(400);
    }
});

it('uses the expected income warning for current months and the actual warning for past months', function () {
    $this->travelTo('2026-11-01 12:00:00');

    $user = actingAsOwner();
    $household = $user->household();
    $paychecks = $household->categories()->where('name', 'Paychecks')->firstOrFail();
    $travel = $household->categories()->where('name', 'Travel')->firstOrFail();
    $paychecks->budgetPlans()->whereDate('effective_month', '2026-11-01')->update(['planned_amount' => 50000]);
    $travel->budgetPlans()->whereDate('effective_month', '2026-11-01')->update(['planned_amount' => 51000]);
    $account = Account::factory()->create(['household_id' => $household->id]);

    Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => $paychecks->id,
        'amount' => 10000,
        'date' => '2026-11-01',
        'created_by_user_id' => $user->id,
    ]);

    $budgetUrl = '/household/plan?year=2026&month=11';
    $expectedIncomeWarning = 'Expected expenses exceed expected and received income for November 2026.';
    $actualSpendingForecastWarning = 'Actual expenses exceed expected and received income in November 2026.';
    $actualSpendingWarning = 'You’ve spent more than you’ve earned in November 2026.';

    visit($budgetUrl)
        ->assertAttribute('@left-to-budget-amount', 'class', 'mt-1 text-3xl font-semibold tabular-nums text-red-700 dark:text-red-400')
        ->assertSeeIn('[data-test="planned-expenses-summary-value"]', '$510.00')
        ->assertAttribute('@planned-expenses-summary-value', 'class', 'tabular-nums font-semibold text-red-700 dark:text-red-400')
        ->assertSeeIn('@income-forecast-status', '$400.00 of expected income has not been received yet.')
        ->assertVisible('@month-overspending-warning')
        ->assertSeeIn('@month-overspending-warning', $expectedIncomeWarning);

    $travel->budgetPlans()->whereDate('effective_month', '2026-11-01')->update(['planned_amount' => 49000]);

    Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => $travel->id,
        'amount' => -12000,
        'date' => '2026-11-02',
        'created_by_user_id' => $user->id,
    ]);

    visit($budgetUrl)
        ->assertDontSee($expectedIncomeWarning)
        ->assertSeeIn('@monthly-spent-actual', '-$120.00')
        ->assertAttribute('@monthly-spent-actual', 'class', 'tabular-nums')
        ->assertDontSee($actualSpendingForecastWarning);

    Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => $travel->id,
        'amount' => -40000,
        'date' => '2026-11-03',
        'created_by_user_id' => $user->id,
    ]);

    visit($budgetUrl)
        ->assertSeeIn('@month-overspending-warning', $actualSpendingForecastWarning)
        ->assertSeeIn('@monthly-spent-actual', '-$520.00')
        ->assertAttribute('@monthly-spent-actual', 'class', 'tabular-nums font-semibold text-red-700 dark:text-red-400');

    $this->travelTo('2026-12-01 12:00:00');

    visit($budgetUrl)
        ->assertVisible('@month-overspending-warning')
        ->assertSeeIn('@month-overspending-warning', $actualSpendingWarning)
        ->assertSeeIn('@monthly-spent-actual', '-$120.00')
        ->assertAttribute('@monthly-spent-actual', 'class', 'tabular-nums font-semibold text-red-700 dark:text-red-400')
        ->assertNoJavaScriptErrors();
});

it('moves budget from an income category to an expense category', function () {
    $user = actingAsOwner();
    $household = $user->household();
    $incomeGroup = $household->categoryGroups()->where('direction', 'income')->firstOrFail();
    $income = Category::factory()->create([
        'household_id' => $household->id,
        'name' => 'Paycheck',
        'category_group_id' => $incomeGroup->id,
        'starting_month' => now()->startOfMonth()->toDateString(),
    ]);
    $expense = $household->categories()->where('name', 'Groceries')->firstOrFail();
    CategoryBudgetPlan::query()->create([
        'category_id' => $income->id,
        'effective_month' => now()->startOfMonth()->toDateString(),
        'planned_amount' => 10000,
    ]);

    visit('/household/plan')
        ->click('[data-category-id="'.$income->id.'"]')
        ->click('[data-test="move-to-picker"]')
        ->click('[data-test="move-to-option-'.$expense->id.'"]')
        ->fill('#move-amount', '50.00')
        ->click('@submit-move-money')
        ->assertSee('Funds moved between categories.')
        ->assertNoJavaScriptErrors();

    $move = CategoryBudgetMove::query()->where('household_id', $household->id)->sole();

    expect($move->from_category_id)->toBe($income->id)
        ->and($move->to_category_id)->toBe($expense->id)
        ->and($move->amount)->toBe(5000);
});

it('opens a category in the budget month and changes the transactions with the month', function () {
    $user = actingAsOwner();
    $household = $user->household();
    $category = $household->categories()->where('name', 'Groceries')->firstOrFail();
    $account = Account::factory()->create(['household_id' => $household->id]);
    $transactions = Transaction::factory()->state([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'category_id' => $category->id,
        'created_by_user_id' => $user->id,
    ]);
    $transactions->create(['date' => now()->startOfMonth(), 'payee' => 'This month shop', 'amount' => -1234]);
    $previous = now()->startOfMonth()->subMonth();
    $transactions->create(['date' => $previous, 'payee' => 'Last month shop', 'amount' => -4567]);

    visit('/household/plan?'.http_build_query(['year' => now()->year, 'month' => now()->month]))
        ->resize(390, 844)
        ->click('a[href*="/household/plan/categories/'.$category->id.'"]')
        ->waitForText('This month shop')
        ->assertSeeIn('#budget-category-name', 'Groceries')
        ->assertSee(now()->format('F Y'))
        ->assertSee('This month shop')
        ->assertDontSee('Last month shop')
        ->click('[aria-label="Previous month"]')
        ->waitForText('Last month shop')
        ->assertSee($previous->format('F Y'))
        ->assertSee('Last month shop')
        ->assertDontSee('This month shop')
        ->click('[aria-label="Next month"]')
        ->assertSee('This month shop')
        ->assertNoJavaScriptErrors();
});

it('keeps a long budget form usable in a short phone viewport', function () {
    actingAsOwner();

    $page = visit('/household/plan')
        ->resize(320, 350)
        ->click('button:visible:has-text("Add category")')
        ->assertSee('Add a category')
        ->assertNoJavaScriptErrors();

    $geometry = $page->script('JSON.stringify((() => {
        const dialog = document.querySelector("[role=dialog]");
        const bounds = dialog.getBoundingClientRect();
        return { top: bounds.top, bottom: bounds.bottom, left: bounds.left, right: bounds.right,
            width: innerWidth, height: innerHeight, scrollable: dialog.scrollHeight > dialog.clientHeight };
    })())');
    $metrics = json_decode($geometry, true);

    expect($metrics['top'])->toBeGreaterThan(0)
        ->and($metrics['bottom'])->toBeLessThan($metrics['height'])
        ->and($metrics['left'])->toBeGreaterThan(0)
        ->and($metrics['right'])->toBeLessThan($metrics['width'])
        ->and($metrics['scrollable'])->toBeTrue();

    $page->click('[role=dialog] button:has-text("Cancel")')->assertDontSee('Add a category');
});
