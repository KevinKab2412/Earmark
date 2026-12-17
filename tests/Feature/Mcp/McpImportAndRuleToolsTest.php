<?php

use App\Mcp\Servers\EarmarkServer;
use App\Mcp\Tools\ImportsPromoteTool;
use App\Mcp\Tools\ImportsReadTool;
use App\Mcp\Tools\ImportsWriteTool;
use App\Mcp\Tools\PayeeRulesApplyTool;
use App\Mcp\Tools\PayeeRulesDeleteTool;
use App\Mcp\Tools\PayeeRulesReadTool;
use App\Mcp\Tools\PayeeRulesWriteTool;
use App\Models\Account;
use App\Models\PayeeRule;
use App\Models\StatementUpload;
use App\Models\Transaction;
use App\Models\User;

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->household = $this->user->household();
    $this->account = Account::factory()->create(['household_id' => $this->household->id]);
});

function mcpCsvStatement(): string
{
    return "Posted,Description,Amount\r\n2026-12-01,\"LOBLAWS, #5025\",-72.50\r\n\r\n2026-12-02,PAYROLL DEPOSIT,2000.00\r\n";
}

function mcpOfxStatement(): string
{
    return <<<'OFX'
        OFXHEADER:100
        DATA:OFXSGML
        VERSION:102

        <OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><BANKTRANLIST>
        <STMTTRN><DTPOSTED>20261201<TRNAMT>-72.50<FITID>2026120101<NAME>LOBLAWS #5025</STMTTRN>
        </BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>
        OFX;
}

test('imports_write stages a csv statement from its text without touching the ledger', function () {
    EarmarkServer::actingAs($this->user)->tool(ImportsWriteTool::class, [
        'action' => 'stage_csv', 'account_id' => $this->account->id, 'filename' => 'december.csv', 'content' => mcpCsvStatement(),
        'columns' => ['date' => 'Posted', 'payee' => 'Description', 'amount' => 'Amount'],
        'date_format' => 'YYYY-MM-DD', 'amount_mode' => 'single', 'sign' => 'negative_is_outflow',
    ])->assertOk()->assertStructuredContentPath('upload.staged', 2);

    $this->assertDatabaseHas('staged_transactions', ['payee' => 'LOBLAWS, #5025', 'amount' => -7_250]);
    $this->assertDatabaseCount('transactions', 0);
});

test('imports_write refuses a csv column that is not in the header', function () {
    EarmarkServer::actingAs($this->user)->tool(ImportsWriteTool::class, [
        'action' => 'stage_csv', 'account_id' => $this->account->id, 'filename' => 'december.csv', 'content' => mcpCsvStatement(),
        'columns' => ['date' => 'Date', 'payee' => 'Description', 'amount' => 'Amount'],
        'date_format' => 'YYYY-MM-DD', 'amount_mode' => 'single', 'sign' => 'negative_is_outflow',
    ])->assertHasErrors();

    $this->assertDatabaseCount('statement_uploads', 0);
});

test('an ofx statement can be staged, reviewed, and promoted after confirmation', function () {
    EarmarkServer::actingAs($this->user)->tool(ImportsWriteTool::class, [
        'action' => 'stage_structured', 'account_id' => $this->account->id, 'source' => 'ofx',
        'filename' => 'statement.ofx', 'content' => mcpOfxStatement(),
    ])->assertOk()->assertStructuredContentPath('upload.staged', 1);
    $upload = StatementUpload::query()->sole();

    EarmarkServer::actingAs($this->user)->tool(ImportsReadTool::class, ['action' => 'review', 'id' => $upload->id])
        ->assertOk()->assertSee('LOBLAWS #5025');

    EarmarkServer::actingAs($this->user)->tool(ImportsPromoteTool::class, ['id' => $upload->id])
        ->assertHasErrors(['This would add 1 accepted pending row(s) from statement.ofx to the ledger']);
    $this->assertDatabaseCount('transactions', 0);

    EarmarkServer::actingAs($this->user)->tool(ImportsPromoteTool::class, ['id' => $upload->id, 'confirm' => true])->assertOk();
    $this->assertDatabaseHas('transactions', ['payee' => 'LOBLAWS #5025', 'amount' => -7_250, 'account_id' => $this->account->id]);
});

test('payee rules can be created, previewed, applied after confirmation, and deleted', function () {
    $groceries = $this->household->categories()->where('name', 'Groceries')->firstOrFail();
    $match = Transaction::factory()->create([
        'household_id' => $this->household->id, 'account_id' => $this->account->id, 'category_id' => null,
        'payee' => 'LOBLAWS #5025', 'created_by_user_id' => $this->user->id,
    ]);
    $rule = [
        'pattern' => 'LOBLAWS', 'enabled' => true, 'category_id' => $groceries->id, 'rename_to' => 'Loblaws',
        'hide_from_reports' => false, 'mark_for_review' => false, 'auto_apply' => false,
    ];

    EarmarkServer::actingAs($this->user)->tool(PayeeRulesReadTool::class, ['action' => 'preview', ...$rule])
        ->assertOk()->assertStructuredContentPath('total', 1)->assertStructuredContentPath('rows.0.payee_after', 'Loblaws');

    EarmarkServer::actingAs($this->user)->tool(PayeeRulesWriteTool::class, ['action' => 'create', ...$rule])->assertOk();
    $saved = PayeeRule::query()->sole();

    EarmarkServer::actingAs($this->user)->tool(PayeeRulesApplyTool::class, ['id' => $saved->id])
        ->assertHasErrors(['to 1 existing transaction(s)']);
    expect($match->fresh()->payee)->toBe('LOBLAWS #5025');

    EarmarkServer::actingAs($this->user)->tool(PayeeRulesApplyTool::class, ['id' => $saved->id, 'confirm' => true])->assertOk();
    expect($match->fresh())->payee->toBe('Loblaws')->category_id->toBe($groceries->id);

    EarmarkServer::actingAs($this->user)->tool(PayeeRulesDeleteTool::class, ['id' => $saved->id])->assertHasErrors(['confirm=true']);
    EarmarkServer::actingAs($this->user)->tool(PayeeRulesDeleteTool::class, ['id' => $saved->id, 'confirm' => true])->assertOk();
    expect($saved->fresh())->toBeNull();
});
