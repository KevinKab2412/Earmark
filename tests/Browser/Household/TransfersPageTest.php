<?php

use App\Models\Account;
use App\Models\Goal;
use App\Models\Transaction;

it('creates a transfer between two accounts', function () {
    $this->travelTo('2026-09-07 12:00:00');

    $user = actingAsOwner();
    $household = $user->household();
    $checking = Account::factory()->create([
        'household_id' => $household->id,
        'name' => 'Chequing',
    ]);
    $savings = Account::factory()->create([
        'household_id' => $household->id,
        'name' => 'Savings',
        'type' => 'savings',
    ]);
    $otherSavings = Account::factory()->create([
        'household_id' => $household->id,
        'name' => 'Other savings',
        'type' => 'savings',
    ]);
    $goal = Goal::factory()->create([
        'household_id' => $household->id,
        'name' => 'Emergency fund',
        'type' => 'save_up',
        'linked_account_id' => $savings->id,
        'linked_category_id' => null,
        'created_by_user_id' => $user->id,
    ]);
    $otherGoal = Goal::factory()->create([
        'household_id' => $household->id,
        'name' => 'Car fund',
        'type' => 'save_up',
        'linked_account_id' => $otherSavings->id,
        'linked_category_id' => null,
        'created_by_user_id' => $user->id,
    ]);

    $page = visit('/household/transfers');

    $page
        ->click('@open-create-transfer')
        ->assertSee('Account-linked goals use the destination balance. Category-linked goals add this transfer to the category amount.')
        ->select('from_account_id', $checking->id)
        ->select('to_account_id', $savings->id)
        ->assertScript('!Array.from(document.querySelector("#goal_id").options).some((option) => option.value === "'.$otherGoal->id.'")')
        ->select('goal_id', $goal->id)
        ->fill('amount', '50000')
        ->fill('memo', 'Monthly savings')
        ->click('@submit-create-transfer')
        ->assertSee('Chequing')
        ->assertSee('Savings')
        ->assertSee('$500.00')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('transactions', [
        'household_id' => $household->id,
        'account_id' => $checking->id,
        'amount' => -50000,
        'memo' => 'Monthly savings',
    ]);
    $this->assertDatabaseHas('transactions', [
        'household_id' => $household->id,
        'account_id' => $savings->id,
        'amount' => 50000,
        'memo' => 'Monthly savings',
        'goal_id' => $goal->id,
    ]);

    $page->click('Edit')
        ->select('#edit-to', $otherSavings->id)
        ->assertScript('document.querySelector("#edit-goal").value === ""')
        ->assertScript('!Array.from(document.querySelector("#edit-goal").options).some((option) => option.value === "'.$goal->id.'")')
        ->click('@save-transfer')
        ->assertNoJavaScriptErrors();

    $this->assertDatabaseHas('transactions', [
        'household_id' => $household->id,
        'account_id' => $otherSavings->id,
        'amount' => 50000,
        'goal_id' => null,
    ]);
});

it('deletes a transfer from the transfers screen', function () {
    $this->travelTo('2026-09-07 12:00:00');

    $user = actingAsOwner();
    $household = $user->household();
    $checking = Account::factory()->create([
        'household_id' => $household->id,
        'name' => 'Chequing',
    ]);
    $savings = Account::factory()->create([
        'household_id' => $household->id,
        'name' => 'Savings',
    ]);

    $page = visit('/household/transfers');

    $page->click('@open-create-transfer')
        ->select('from_account_id', $checking->id)
        ->select('to_account_id', $savings->id)
        ->fill('amount', '25000')
        ->click('@submit-create-transfer')
        ->assertSee('$250.00');

    $outflow = Transaction::query()
        ->where('household_id', $household->id)
        ->whereNotNull('transfer_pair_id')
        ->where('amount', '<', 0)
        ->sole();

    $page->click('@destroy-transfer-'.$outflow->id)
        ->assertDontSee('$250.00');

    $survivor = Transaction::query()->where('household_id', $household->id)->sole();

    expect($survivor->id)->not->toBe($outflow->id)
        ->and($survivor->transfer_pair_id)->toBeNull();
});
