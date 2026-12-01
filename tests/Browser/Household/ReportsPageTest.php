<?php

use App\Models\Account;
use App\Models\Transaction;

it('shows a cash-flow report with drilldown', function () {
    $user = actingAsOwner();
    $account = Account::factory()->create(['household_id' => $user->household()->id]);
    Transaction::factory()->create([
        'household_id' => $user->household()->id,
        'account_id' => $account->id,
        'amount' => -3000,
        'payee' => 'Loblaws',
        'category_id' => null,
        'created_by_user_id' => $user->id,
    ]);

    visit('/household/reports')
        ->assertSee('Reports')
        ->assertSee('Loblaws')
        ->assertNoJavaScriptErrors();
});

it('pages cash-flow transactions and returns to the first page when filters change', function () {
    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->for($household)->create();
    $entries = Transaction::factory()->for($household)->for($account)->for($user, 'createdBy');
    $entries->count(50)->create([
        'category_id' => null,
        'date' => '2026-06-30',
        'payee' => 'June purchase',
        'amount' => -100,
    ]);
    $entries->create([
        'category_id' => null,
        'date' => '2026-06-01',
        'payee' => 'Early June purchase',
        'amount' => -300,
    ]);

    visit('/household/reports')
        ->assertSee('June purchase')
        ->assertSee('-$53.00')
        ->assertDontSee('Early June purchase')
        ->click('Next page')
        ->assertSee('Early June purchase')
        ->assertSee('-$53.00')
        ->click('Previous page')
        ->assertDontSee('Early June purchase')
        ->click('Next page')
        ->assertSee('Early June purchase')
        ->fill('#r-from', '2026-06-15')
        ->click('@run-report')
        ->assertQueryStringHas('from', '2026-06-15')
        ->assertQueryStringMissing('page')
        ->assertSee('June purchase')
        ->assertDontSee('Early June purchase')
        ->assertDontSee('Previous page')
        ->assertSee('-$50.00')
        ->assertNoJavaScriptErrors();
});

it('keeps one request in flight for the same report and shows which result is displayed', function () {
    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->for($household)->create();
    $category = $household->categories()->where('name', 'Groceries')->sole();
    Transaction::factory()->for($household)->for($account)->for($user, 'createdBy')->for($category)->create([
        'payee' => 'Market purchase',
        'amount' => -3000,
    ]);

    $page = visit('/household/reports')->assertSee('Market purchase')->select('@report-type', 'spending');
    $page->script(<<<'JS'
        () => {
            window.reportRuns = 0;
            const send = XMLHttpRequest.prototype.send;
            XMLHttpRequest.prototype.send = function (body) {
                if (++window.reportRuns === 1) {
                    const onload = this.onload;
                    this.onload = event => {
                        window.finishReport = () => onload.call(this, event);
                    };
                }
                return send.call(this, body);
            };
        }
        JS);

    $page->click('@run-report')->assertScript('typeof window.finishReport === "function"');
    $page->script('document.querySelector("[data-test=run-report]").click()');

    expect($page->script('window.reportRuns'))->toBe(1);
    $page->assertSee('Running…')
        ->assertSeeIn('[data-test=report-result] h2', 'Cash flow')
        ->assertAttribute('@report-result', 'aria-busy', 'true')
        ->assertSee('Market purchase');

    $page->script('window.finishReport()');
    $page->assertQueryStringHas('type', 'spending')
        ->assertSeeIn('[data-test=report-result] h2', 'Spending')
        ->assertSeeIn('@report-result', 'Groceries')
        ->assertDontSee('Market purchase')
        ->assertAttribute('@report-result', 'aria-busy', 'false')
        ->assertNoJavaScriptErrors();

    $page->click('@run-report')->assertScript('window.reportRuns', 2);
});
