<?php

use App\Mcp\Servers\EarmarkServer;
use App\Mcp\Tools\BackupReadTool;
use App\Mcp\Tools\BackupRestoreTool;
use App\Mcp\Tools\HouseholdDataWipeTool;
use App\Models\Account;
use App\Models\User;
use App\Services\Portability\PortabilityService;

beforeEach(function (): void {
    $this->owner = User::factory()->create();
    $this->household = $this->owner->household();
    $this->account = Account::factory()->create(['household_id' => $this->household->id, 'name' => 'Backed up chequing']);
});

test('backup_read summarises and exports the household', function () {
    EarmarkServer::actingAs($this->owner)->tool(BackupReadTool::class, ['action' => 'summary'])
        ->assertOk()->assertStructuredContentPath('counts.accounts', 1)->assertStructuredContentPath('schema_version', PortabilityService::SCHEMA_VERSION);

    EarmarkServer::actingAs($this->owner)->tool(BackupReadTool::class, ['action' => 'export'])
        ->assertOk()->assertStructuredContentPath('bundle.data.accounts.0.name', 'Backed up chequing')->assertSee('Backed up chequing');
});

test('backup_restore reports what it would replace, then restores after confirmation', function () {
    $backup = json_encode(app(PortabilityService::class)->export($this->household));
    $this->account->update(['name' => 'Renamed since the backup']);

    EarmarkServer::actingAs($this->owner)->tool(BackupRestoreTool::class, ['backup' => $backup])
        ->assertHasErrors(['This would delete the household', 'confirm=true']);
    expect($this->household->accounts()->sole()->name)->toBe('Renamed since the backup');

    EarmarkServer::actingAs($this->owner)->tool(BackupRestoreTool::class, ['backup' => $backup, 'confirm' => true])
        ->assertOk()->assertStructuredContentPath('counts.accounts', 1);
    expect($this->household->accounts()->sole()->name)->toBe('Backed up chequing');
});

test('backup_restore refuses text that is not a backup', function () {
    EarmarkServer::actingAs($this->owner)->tool(BackupRestoreTool::class, ['backup' => 'not json', 'confirm' => true])
        ->assertHasErrors(['Pass the backup as a JSON string.']);
    EarmarkServer::actingAs($this->owner)->tool(BackupRestoreTool::class, ['backup' => '{"data": "nope"}', 'confirm' => true])
        ->assertHasErrors();

    expect($this->account->fresh())->not->toBeNull();
});

test('household_data_wipe needs confirm and the typed confirmation', function () {
    EarmarkServer::actingAs($this->owner)->tool(HouseholdDataWipeTool::class, ['confirm' => true])
        ->assertHasErrors(['confirmation="'.HouseholdDataWipeTool::CONFIRMATION.'"']);
    EarmarkServer::actingAs($this->owner)->tool(HouseholdDataWipeTool::class, ['confirmation' => HouseholdDataWipeTool::CONFIRMATION])
        ->assertHasErrors(['cannot be undone']);
    expect($this->account->fresh())->not->toBeNull();

    EarmarkServer::actingAs($this->owner)->tool(HouseholdDataWipeTool::class, ['confirm' => true, 'confirmation' => HouseholdDataWipeTool::CONFIRMATION])
        ->assertOk();
    expect($this->account->fresh())->toBeNull()
        ->and($this->household->categories()->count())->toBe(0);
});

test('only the owner can wipe household data', function () {
    $admin = User::factory()->create();
    $admin->households()->detach();
    $this->household->members()->attach($admin->id, ['role' => 'admin']);

    EarmarkServer::actingAs($admin->refresh())->tool(HouseholdDataWipeTool::class, ['confirm' => true, 'confirmation' => HouseholdDataWipeTool::CONFIRMATION])
        ->assertHasErrors(['Your household role does not allow this action.']);

    expect($this->account->fresh())->not->toBeNull();
});
