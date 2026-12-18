<?php

use App\Mcp\Servers\EarmarkServer;
use App\Mcp\Tools\AssumptionsReadTool;
use App\Mcp\Tools\AssumptionsWriteTool;
use App\Mcp\Tools\DashboardReadTool;
use App\Mcp\Tools\DashboardWriteTool;
use App\Mcp\Tools\GoalsDeleteTool;
use App\Mcp\Tools\GoalsReadTool;
use App\Mcp\Tools\GoalsWriteTool;
use App\Mcp\Tools\HoldingsDeleteTool;
use App\Mcp\Tools\HoldingsReadTool;
use App\Mcp\Tools\HoldingsWriteTool;
use App\Mcp\Tools\MembersReadTool;
use App\Mcp\Tools\NetWorthReadTool;
use App\Mcp\Tools\NetWorthWriteTool;
use App\Mcp\Tools\PlanReadTool;
use App\Mcp\Tools\PlanWriteTool;
use App\Mcp\Tools\ReconciliationReadTool;
use App\Mcp\Tools\ReconciliationWriteTool;
use App\Mcp\Tools\RecurringReadTool;
use App\Mcp\Tools\RecurringWriteTool;
use App\Mcp\Tools\RegisteredReadTool;
use App\Mcp\Tools\RegisteredWriteTool;
use App\Mcp\Tools\ReportsDeleteTool;
use App\Mcp\Tools\ReportsReadTool;
use App\Mcp\Tools\ReportsWriteTool;
use App\Mcp\Tools\ScenariosDeleteTool;
use App\Mcp\Tools\ScenariosReadTool;
use App\Mcp\Tools\ScenariosWriteTool;
use App\Models\Account;
use App\Models\FinancialPosition;
use App\Models\Goal;
use App\Models\Holding;
use App\Models\HouseholdInvitation;
use App\Models\SavedReport;
use App\Models\Scenario;
use App\Models\Transaction;
use App\Models\User;
use App\Support\Money;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->household = $this->user->household();
});

test('the dashboard reads its cards and saves the chosen ones', function () {
    EarmarkServer::actingAs($this->user)->tool(DashboardWriteTool::class, ['cards' => ['budget', 'goals']])
        ->assertOk()->assertStructuredContentPath('cards', ['budget', 'goals']);
    EarmarkServer::actingAs($this->user)->tool(DashboardReadTool::class)
        ->assertOk()->assertStructuredContentPath('stored_cards', ['budget', 'goals']);

    EarmarkServer::actingAs($this->user)->tool(DashboardWriteTool::class, ['cards' => ['horoscope']])->assertHasErrors(['cards.0']);
});

test('plan_write sets a budget that plan_read and the csv export then show', function () {
    $paychecks = $this->household->categories()->where('name', 'Paychecks')->firstOrFail();

    EarmarkServer::actingAs($this->user)->tool(PlanWriteTool::class, [
        'action' => 'set_budget', 'id' => $paychecks->id, 'amount' => '5000.00', 'amount_cents' => 500_000,
        'year' => 2026, 'month' => 12, 'apply_to_future_months' => false,
    ])->assertOk();

    EarmarkServer::actingAs($this->user)->tool(PlanReadTool::class, ['action' => 'export_csv', 'year' => 2026, 'month' => 12])
        ->assertOk()->assertSee('Paychecks');
    EarmarkServer::actingAs($this->user)->tool(PlanReadTool::class, ['action' => 'month', 'year' => 2026, 'month' => 13])
        ->assertHasErrors();
    EarmarkServer::actingAs($this->user)->tool(PlanWriteTool::class, ['action' => 'set_budget', 'id' => $paychecks->id])
        ->assertHasErrors(['amount']);
});

test('recurring schedules can be saved and read', function () {
    EarmarkServer::actingAs($this->user)->tool(RecurringWriteTool::class, [
        'action' => 'create', 'name' => 'Rent', 'amount' => -180_000, 'frequency' => 'monthly', 'next_due_date' => '2027-01-01',
    ])->assertOk();

    EarmarkServer::actingAs($this->user)->tool(RecurringReadTool::class)->assertOk()->assertSee('Rent');
    EarmarkServer::actingAs($this->user)->tool(RecurringWriteTool::class, ['action' => 'create', 'name' => 'Rent', 'amount' => -1, 'frequency' => 'hourly'])
        ->assertHasErrors(['frequency']);
});

test('an assumption can be overridden for a year', function () {
    EarmarkServer::actingAs($this->user)->tool(AssumptionsWriteTool::class, [
        'key' => 'tfsa_limit', 'value' => 700_000, 'unit' => 'cents', 'effective_year' => 2026,
    ])->assertOk();

    EarmarkServer::actingAs($this->user)->tool(AssumptionsReadTool::class, ['year' => 2026])->assertOk()->assertSee('700000');
    EarmarkServer::actingAs($this->user)->tool(AssumptionsWriteTool::class, ['key' => 'lottery_odds', 'value' => 1, 'unit' => 'count', 'effective_year' => 2026])
        ->assertHasErrors(['key']);
});

test('a registered account event is recorded and shown with the account', function () {
    $tfsa = Account::factory()->create(['household_id' => $this->household->id, 'type' => 'tfsa', 'name' => 'My TFSA']);

    EarmarkServer::actingAs($this->user)->tool(RegisteredWriteTool::class, [
        'account_id' => $tfsa->id, 'type' => 'contribution', 'amount' => 100_000, 'occurred_on' => '2026-03-01', 'plan_year' => 2026,
    ])->assertOk();

    EarmarkServer::actingAs($this->user)->tool(RegisteredReadTool::class, ['year' => 2026])->assertOk()->assertSee('My TFSA');
    EarmarkServer::actingAs($this->user)->tool(RegisteredWriteTool::class, [
        'account_id' => $tfsa->id, 'type' => 'room_override', 'amount' => 1, 'occurred_on' => '2026-03-01', 'plan_year' => 2026,
    ])->assertHasErrors(['as of']);
});

test('reports run, export as csv, save, and delete after confirmation', function () {
    $account = Account::factory()->create(['household_id' => $this->household->id]);
    Transaction::factory()->create([
        'household_id' => $this->household->id, 'account_id' => $account->id, 'created_by_user_id' => $this->user->id,
        'category_id' => $this->household->categories()->where('name', 'Groceries')->value('id'),
        'date' => '2026-12-03', 'amount' => -3_000, 'payee' => 'Market',
    ]);
    $filters = ['from' => '2026-12-01', 'to' => '2026-12-31'];

    EarmarkServer::actingAs($this->user)->tool(ReportsReadTool::class, ['action' => 'run', 'type' => 'cash_flow', ...$filters])
        ->assertOk()->assertStructuredContentPath('expense_cents', -3_000);
    EarmarkServer::actingAs($this->user)->tool(ReportsReadTool::class, ['action' => 'export_csv', 'type' => 'spending', ...$filters])
        ->assertOk()->assertStructuredContentPath('filename', 'spending-report.csv')->assertSee('Groceries');

    EarmarkServer::actingAs($this->user)->tool(ReportsWriteTool::class, ['name' => 'December', 'type' => 'cash_flow', 'filters' => $filters])->assertOk();
    $report = SavedReport::query()->sole();

    EarmarkServer::actingAs($this->user)->tool(ReportsDeleteTool::class, ['id' => $report->id])->assertHasErrors(['"December"', 'confirm=true']);
    expect($report->fresh())->not->toBeNull();
    EarmarkServer::actingAs($this->user)->tool(ReportsDeleteTool::class, ['id' => $report->id, 'confirm' => true])->assertOk();
    expect($report->fresh())->toBeNull();
});

test('holdings are added, updated, read, and deleted after confirmation', function () {
    EarmarkServer::actingAs($this->user)->tool(HoldingsWriteTool::class, [
        'action' => 'create', 'name' => 'Index fund', 'asset_class' => 'equity', 'cost_basis_cents' => 100_000, 'market_value_cents' => 120_000,
    ])->assertOk();
    $holding = Holding::query()->sole();

    EarmarkServer::actingAs($this->user)->tool(HoldingsWriteTool::class, [
        'action' => 'update', 'id' => $holding->id, 'name' => 'Index fund', 'asset_class' => 'equity', 'cost_basis_cents' => 100_000, 'market_value_cents' => 130_000,
    ])->assertOk()->assertStructuredContentPath('holding.market_value_cents', 130_000);
    EarmarkServer::actingAs($this->user)->tool(HoldingsReadTool::class)->assertOk()->assertSee('Index fund');
    EarmarkServer::actingAs($this->user)->tool(HoldingsWriteTool::class, ['action' => 'create', 'name' => 'Bad', 'asset_class' => 'tulips'])
        ->assertHasErrors(['asset class']);

    EarmarkServer::actingAs($this->user)->tool(HoldingsDeleteTool::class, ['id' => $holding->id])->assertHasErrors(['confirm=true']);
    EarmarkServer::actingAs($this->user)->tool(HoldingsDeleteTool::class, ['id' => $holding->id, 'confirm' => true])->assertOk();
    expect($holding->fresh())->toBeNull();
});

test('goals are created, reordered, read, and deleted after confirmation', function () {
    $savings = Account::factory()->create(['household_id' => $this->household->id, 'type' => 'savings']);

    EarmarkServer::actingAs($this->user)->tool(GoalsWriteTool::class, [
        'action' => 'create', 'name' => 'Emergency fund', 'type' => 'save_up', 'target_amount' => 1_000_000, 'linked_account_id' => $savings->id,
    ])->assertOk();
    $goal = Goal::query()->where('household_id', $this->household->id)->sole();

    EarmarkServer::actingAs($this->user)->tool(GoalsWriteTool::class, ['action' => 'reorder', 'ids' => [$goal->id]])->assertOk();
    EarmarkServer::actingAs($this->user)->tool(GoalsReadTool::class)->assertOk()->assertStructuredContentPath('goals.0.name', 'Emergency fund');
    EarmarkServer::actingAs($this->user)->tool(GoalsWriteTool::class, ['action' => 'create', 'name' => 'Odd', 'type' => 'wish', 'target_amount' => 1])
        ->assertHasErrors(['type']);

    EarmarkServer::actingAs($this->user)->tool(GoalsDeleteTool::class, ['id' => $goal->id])->assertHasErrors(['"Emergency fund"']);
    EarmarkServer::actingAs($this->user)->tool(GoalsDeleteTool::class, ['id' => $goal->id, 'confirm' => true])->assertOk();
    expect($goal->fresh())->toBeNull();
});

test('reconciliation previews a statement and locks cleared rows only after confirmation', function () {
    $account = Account::factory()->create(['household_id' => $this->household->id, 'starting_balance' => 10_000, 'starting_balance_date' => '2026-11-01']);
    $cleared = Transaction::factory()->create([
        'household_id' => $this->household->id, 'account_id' => $account->id, 'category_id' => null, 'created_by_user_id' => $this->user->id,
        'date' => '2026-11-15', 'amount' => -2_500, 'cleared' => true,
    ]);
    $statement = ['account_id' => $account->id, 'statement_date' => '2026-11-30', 'statement_balance' => 7_500];

    EarmarkServer::actingAs($this->user)->tool(ReconciliationReadTool::class, ['action' => 'preview', ...$statement])
        ->assertOk()->assertStructuredContentPath('matched', true);
    EarmarkServer::actingAs($this->user)->tool(ReconciliationWriteTool::class, $statement)->assertHasErrors(['The balances match']);
    expect($cleared->fresh()->reconciled)->toBeFalse();

    EarmarkServer::actingAs($this->user)->tool(ReconciliationWriteTool::class, [...$statement, 'confirm' => true])
        ->assertOk()->assertStructuredContentPath('matched', true);
    expect($cleared->fresh()->reconciled)->toBeTrue();
    EarmarkServer::actingAs($this->user)->tool(ReconciliationReadTool::class, ['action' => 'history'])->assertOk()->assertSee('matched');
});

test('scenarios are saved, projected, and deleted after confirmation', function () {
    $assumptions = [
        'base_year' => 2026, 'horizon_years' => 20, 'starting_investable_cents' => 5_000_000, 'annual_contribution_cents' => 1_000_000,
        'contribution_years' => 15, 'return_bps' => 500, 'inflation_bps' => 200,
    ];

    EarmarkServer::actingAs($this->user)->tool(ScenariosWriteTool::class, ['name' => 'Steady', ...$assumptions])->assertOk();
    EarmarkServer::actingAs($this->user)->tool(ScenariosWriteTool::class, ['name' => 'Bold', ...$assumptions, 'return_bps' => 700])->assertOk();
    [$steady, $bold] = [Scenario::query()->where('name', 'Steady')->sole(), Scenario::query()->where('name', 'Bold')->sole()];

    EarmarkServer::actingAs($this->user)->tool(ScenariosReadTool::class, ['action' => 'list'])->assertOk()->assertSee('Steady');
    EarmarkServer::actingAs($this->user)->tool(ScenariosReadTool::class, ['action' => 'compare', 'a' => $steady->id, 'b' => $bold->id])->assertOk();
    EarmarkServer::actingAs($this->user)->tool(ScenariosWriteTool::class, ['name' => 'Broken', ...$assumptions, 'horizon_years' => 500])
        ->assertHasErrors(['horizon']);

    EarmarkServer::actingAs($this->user)->tool(ScenariosDeleteTool::class, ['id' => $bold->id])->assertHasErrors(['"Bold"']);
    EarmarkServer::actingAs($this->user)->tool(ScenariosDeleteTool::class, ['id' => $bold->id, 'confirm' => true])->assertOk();
    expect($bold->fresh())->toBeNull();
});

test('net worth positions, valuations, and the plan are maintained through net_worth_write', function () {
    EarmarkServer::actingAs($this->user)->tool(NetWorthWriteTool::class, [
        'action' => 'add_position', 'name' => 'Brokerage', 'classification' => 'asset', 'purpose' => 'investable', 'amount' => 2_000_000, 'valued_at' => '2026-11-30',
    ])->assertOk();
    $position = FinancialPosition::query()->sole();

    EarmarkServer::actingAs($this->user)->tool(NetWorthWriteTool::class, ['action' => 'add_valuation', 'id' => $position->id, 'amount' => 2_100_000, 'valued_at' => '2026-12-15'])
        ->assertOk();
    $latest = $position->valuations()->where('amount', 2_100_000)->sole();
    EarmarkServer::actingAs($this->user)->tool(NetWorthWriteTool::class, ['action' => 'toggle_valuation_archived', 'id' => $latest->id])
        ->assertOk()->assertStructuredContentPath('valuation.archived', true);
    EarmarkServer::actingAs($this->user)->tool(NetWorthWriteTool::class, [
        'action' => 'save_plan', 'target_cents' => 100_000_000, 'target_year' => 2050, 'inflation_bps' => 200, 'return_bps' => 500,
        'phases' => [['start_year' => 2027, 'end_year' => 2040, 'annual_contribution_cents' => 1_200_000]],
    ])->assertOk();

    EarmarkServer::actingAs($this->user)->tool(NetWorthReadTool::class, ['action' => 'snapshot'])
        ->assertOk()->assertStructuredContentPath('snapshot.total_net_worth_cents', 2_000_000)->assertStructuredContentPath('plan.target_year', 2050);
    EarmarkServer::actingAs($this->user)->tool(NetWorthWriteTool::class, ['action' => 'add_position', 'name' => 'Odd', 'classification' => 'mystery', 'purpose' => 'other', 'amount' => 1, 'valued_at' => '2026-12-01'])
        ->assertHasErrors(['classification']);
});

test('members_read lists members and pending invitations without invite links', function () {
    HouseholdInvitation::factory()->create(['household_id' => $this->household->id, 'email' => 'partner@example.test', 'invited_by' => $this->user->id]);

    EarmarkServer::actingAs($this->user)->tool(MembersReadTool::class)
        ->assertOk()
        ->assertStructuredContentPath('your_role', 'owner')
        ->assertStructuredContentPath('pending_invitations.0.email', 'partner@example.test')
        ->assertStructuredContentMissingPath('pending_invitations.0.code');
});

test('plan_read and dashboard_read report the same budget figures as the web pages', function () {
    $month = now()->startOfMonth();
    $paychecks = $this->household->categories()->where('name', 'Paychecks')->firstOrFail();
    $expense = $this->household->categories()
        ->where('archived', false)
        ->whereHas('group', fn ($query) => $query->where('direction', 'expense'))
        ->firstOrFail();

    foreach ([[$paychecks, 500_000], [$expense, 120_000]] as [$category, $cents]) {
        EarmarkServer::actingAs($this->user)->tool(PlanWriteTool::class, [
            'action' => 'set_budget', 'id' => $category->id, 'amount' => number_format($cents / 100, 2, '.', ''), 'amount_cents' => $cents,
            'year' => $month->year, 'month' => $month->month, 'apply_to_future_months' => false,
        ])->assertOk();
    }

    $this->actingAs($this->user);
    $plan = $this->get(route('household.plan.index'))->viewData('page')['props']['budgetSummary'];
    $budgetCard = $this->get(route('dashboard'))->viewData('page')['props']['cards']['budget'];

    expect($plan['left_to_budget_cents'])->toBe(380_000)
        ->and($budgetCard['groups'][0]['planned'])->toBe(Money::format(500_000))
        ->and($budgetCard['groups'][1]['planned'])->toBe(Money::format(120_000));

    EarmarkServer::actingAs($this->user)->tool(PlanReadTool::class, ['action' => 'month', 'year' => $month->year, 'month' => $month->month])
        ->assertOk()
        ->assertStructuredContentPath('summary.left_to_budget_cents', $plan['left_to_budget_cents'])
        ->assertStructuredContentPath('summary.income_planned_cents', $plan['income']['planned_cents'])
        ->assertStructuredContentPath('summary.expense_planned_cents', $plan['expenses']['planned_cents']);
    EarmarkServer::actingAs($this->user)->tool(DashboardReadTool::class)
        ->assertOk()
        ->assertStructuredContentPath('budget.income.planned_cents', 500_000)
        ->assertStructuredContentPath('budget.expense.planned_cents', 120_000);
});
