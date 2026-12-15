<?php

use App\Models\Account;
use App\Models\PayeeRule;
use App\Models\Transaction;

it('creates, previews, and applies a payee rule', function () {
    $user = actingAsOwner();
    $household = $user->household();
    $account = Account::factory()->create(['household_id' => $household->id]);
    Transaction::factory()->create([
        'household_id' => $household->id,
        'account_id' => $account->id,
        'payee' => 'LOBLAWS #5025',
        'category_id' => null,
        'created_by_user_id' => $user->id,
    ]);

    visit('/household/rules')
        ->click('@open-create-rule')
        ->assertVisible('[role="dialog"]')
        ->fill('rule-pattern', 'loblaws')
        ->fill('rule-rename', 'Loblaws')
        ->click('@preview-rule')
        ->assertSee('LOBLAWS #5025')
        ->click('@submit-rule')
        ->assertSee('loblaws')
        ->click('@apply-rule')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('transactions', ['payee' => 'Loblaws']);
});

it('opens a past rule in a modal and saves its changes', function () {
    $user = actingAsOwner();
    $rule = PayeeRule::factory()->create([
        'household_id' => $user->household()->id,
        'pattern' => 'loblaws',
        'rename_to' => 'Loblaws',
        'category_id' => null,
    ]);

    visit('/household/rules')
        ->assertDontSee('Edit rule')
        ->click('@edit-rule')
        ->assertVisible('[role="dialog"]')
        ->assertSee('Edit rule')
        ->fill('rule-pattern', 'loblaws market')
        ->click('@submit-rule')
        ->assertDontSee('Edit rule')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('payee_rules', [
        'id' => $rule->id,
        'pattern' => 'loblaws market',
    ]);
});
