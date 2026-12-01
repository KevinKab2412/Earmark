<?php

it('opens the import page from the sidebar', function () {
    actingAsOwner();

    visit('/household/dashboard')
        ->assertSee('Dashboard')
        ->assertSee('Budget')
        ->assertSee('Reports')
        ->assertSee('Goals')
        ->assertSee('Forecasting')
        ->click('Import')
        ->assertPathIs('/household/import')
        ->assertSee('Import statement')
        ->assertNoJavaScriptErrors();
});

it('opens the budget from the sidebar in the same document', function () {
    actingAsOwner();

    $page = visit('/household/dashboard')
        ->click('Budget')
        ->assertPathIs('/household/plan')
        ->assertNoJavaScriptErrors();

    expect($page->script("new URL(performance.getEntriesByType('navigation')[0].name).pathname"))
        ->toBe('/household/dashboard');
});
