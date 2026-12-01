<?php

use App\Enums\PositionClassification;
use App\Enums\PositionPurpose;
use App\Models\FinancialPosition;
use App\Models\User;
use App\Models\Valuation;
use App\Services\NetWorth\SnapshotService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

function investablePosition(User $user, PositionPurpose $purpose = PositionPurpose::Investable, ?string $ownerId = null): FinancialPosition
{
    return FinancialPosition::factory()->create([
        'household_id' => $user->household()->id,
        'classification' => PositionClassification::Asset,
        'purpose' => $purpose,
        'owner_user_id' => $ownerId,
    ]);
}

test('a snapshot reconciles to the selected date', function () {
    $user = User::factory()->create();
    $position = investablePosition($user);
    Valuation::factory()->create(['financial_position_id' => $position->id, 'created_by_user_id' => $user->id, 'amount' => 10000, 'valued_at' => '2026-01-15']);
    Valuation::factory()->create(['financial_position_id' => $position->id, 'created_by_user_id' => $user->id, 'amount' => 20000, 'valued_at' => '2026-06-15']);

    $service = app(SnapshotService::class);

    expect($service->forHousehold($user->household(), CarbonImmutable::parse('2026-03-01'))['investable_cents'])->toBe(10000)
        ->and($service->forHousehold($user->household(), CarbonImmutable::parse('2026-07-01'))['investable_cents'])->toBe(20000);
});

test('archiving a valuation falls back to the prior one without deleting it', function () {
    $user = User::factory()->create();
    $position = investablePosition($user);
    Valuation::factory()->create(['financial_position_id' => $position->id, 'created_by_user_id' => $user->id, 'amount' => 10000, 'valued_at' => '2026-01-15']);
    $recent = Valuation::factory()->create(['financial_position_id' => $position->id, 'created_by_user_id' => $user->id, 'amount' => 20000, 'valued_at' => '2026-06-15']);

    $this->actingAs($user)
        ->post(route('household.net-worth.valuations.archive', $recent))
        ->assertSessionHasNoErrors();

    expect(app(SnapshotService::class)->forHousehold($user->household(), CarbonImmutable::parse('2026-07-01'))['investable_cents'])->toBe(10000);
    $this->assertDatabaseHas('valuations', ['id' => $recent->id, 'archived' => true]); // retained, not destroyed
});

test('a valuation can be corrected', function () {
    $user = User::factory()->create();
    $position = investablePosition($user);
    $valuation = Valuation::factory()->create(['financial_position_id' => $position->id, 'created_by_user_id' => $user->id, 'amount' => 10000, 'valued_at' => '2026-06-15']);

    $this->actingAs($user)
        ->patch(route('household.net-worth.valuations.update', $valuation), ['amount' => 12345, 'valued_at' => '2026-06-15'])
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('valuations', ['id' => $valuation->id, 'amount' => 12345]);
});

test('trends can be filtered by owner and purpose', function () {
    $this->travelTo('2026-07-15 12:00:00');
    $user = User::factory()->create();
    $mine = investablePosition($user, ownerId: $user->id);
    $joint = investablePosition($user, ownerId: null);
    $homePurchase = investablePosition($user, PositionPurpose::HomePurchase, (string) $user->id);
    Valuation::factory()->create(['financial_position_id' => $mine->id, 'created_by_user_id' => $user->id, 'amount' => 5000, 'valued_at' => '2026-01-01']);
    Valuation::factory()->create(['financial_position_id' => $joint->id, 'created_by_user_id' => $user->id, 'amount' => 9000, 'valued_at' => '2026-01-01']);
    Valuation::factory()->create(['financial_position_id' => $homePurchase->id, 'created_by_user_id' => $user->id, 'amount' => 12000, 'valued_at' => '2026-01-01']);

    $service = app(SnapshotService::class);

    expect($service->forHousehold($user->household(), null, ['owner_user_id' => (string) $user->id])['investable_cents'])->toBe(5000)
        ->and($service->forHousehold($user->household(), null)['investable_cents'])->toBe(14000);
    expect($service->history($user->household(), 1, ['owner_user_id' => (string) $user->id, 'purpose' => 'investable']))
        ->toBe([[
            'date' => '2026-07-31',
            'investable_cents' => 5000,
            'home_purchase_cents' => 0,
            'home_equity_cents' => 0,
            'total_net_worth_cents' => 5000,
        ]]);
});

test('primary residence and home-purchase assets never seed investable', function () {
    $user = User::factory()->create();
    $home = investablePosition($user, PositionPurpose::PrimaryResidence);
    $fund = investablePosition($user, PositionPurpose::HomePurchase);
    Valuation::factory()->create(['financial_position_id' => $home->id, 'created_by_user_id' => $user->id, 'amount' => 500000, 'valued_at' => '2026-01-01']);
    Valuation::factory()->create(['financial_position_id' => $fund->id, 'created_by_user_id' => $user->id, 'amount' => 50000, 'valued_at' => '2026-01-01']);

    $snapshot = app(SnapshotService::class)->forHousehold($user->household());

    expect($snapshot['investable_cents'])->toBe(0)
        ->and($snapshot['home_equity_cents'])->toBe(500000)
        ->and($snapshot['home_purchase_cents'])->toBe(50000);
});

test('history returns a twelve-point month-end series', function () {
    $user = User::factory()->create();
    $position = investablePosition($user);
    Valuation::factory()->create(['financial_position_id' => $position->id, 'created_by_user_id' => $user->id, 'amount' => 10000, 'valued_at' => now()->subMonths(6)->toDateString()]);

    $history = app(SnapshotService::class)->history($user->household(), 12);

    expect($history)->toHaveCount(12)
        ->and($history[11]['investable_cents'])->toBe(10000); // most recent point sees the valuation
});

test('the net worth report and CSV use consecutive month ends and the latest active valuation', function () {
    $this->travelTo('2026-08-31 12:00:00');
    $user = actingAsOwner();
    $household = $user->household();
    $asset = investablePosition($user);
    $debt = FinancialPosition::factory()->for($household)->create([
        'classification' => PositionClassification::Liability,
        'purpose' => PositionPurpose::PrimaryResidence,
    ]);
    $values = Valuation::factory()->for($user, 'createdBy');
    $values->for($asset)->create(['amount' => 10000, 'valued_at' => '2025-08-31']);
    $values->for($debt)->create(['amount' => -3000, 'valued_at' => '2026-06-30']);
    $values->for($asset)->create(['id' => '01k00000000000000000000001', 'amount' => 20000, 'valued_at' => '2026-07-31']);
    $correction = $values->for($asset)->create(['id' => '01k00000000000000000000002', 'amount' => 25000, 'valued_at' => '2026-07-31']);
    DB::table('valuations')->where('id', $correction->id)->update(['valued_at' => '2026-07-31']);
    $restored = $values->for($asset)->create(['amount' => 27000, 'valued_at' => '2026-08-15']);
    DB::table('valuations')->where('id', $restored->id)->update(['valued_at' => '2026-8-15']);
    $values->for($asset)->create(['amount' => 90000, 'valued_at' => '2026-08-20', 'archived' => true]);
    $values->for($asset)->create(['amount' => 50000, 'valued_at' => '2026-09-01']);

    $this->get(route('household.reports.index', ['type' => 'net_worth']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('result.rows', 12)
            ->where('result.rows.0', ['label' => '2025-09-30', 'value' => '$100.00'])
            ->where('result.rows.9', ['label' => '2026-06-30', 'value' => '$70.00'])
            ->where('result.rows.10', ['label' => '2026-07-31', 'value' => '$220.00'])
            ->where('result.rows.11', ['label' => '2026-08-31', 'value' => '$240.00'])
        );

    $csv = $this->get(route('household.reports.export', ['type' => 'net_worth']))->assertOk();

    expect($csv->getContent())->toContain("2026-06-30,\$70.00\n2026-07-31,\$220.00\n2026-08-31,\$240.00\n");
});

test('a user cannot edit another household valuation', function () {
    $user = User::factory()->create();
    $other = Valuation::factory()->create([
        'financial_position_id' => FinancialPosition::factory()->create()->id,
    ]);

    $this->actingAs($user)
        ->patch(route('household.net-worth.valuations.update', $other), ['amount' => 1, 'valued_at' => '2026-01-01'])
        ->assertNotFound();
});
