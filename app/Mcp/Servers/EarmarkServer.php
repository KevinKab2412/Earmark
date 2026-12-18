<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\AccountsReadTool;
use App\Mcp\Tools\AccountsWriteTool;
use App\Mcp\Tools\AssumptionsReadTool;
use App\Mcp\Tools\AssumptionsWriteTool;
use App\Mcp\Tools\BackupReadTool;
use App\Mcp\Tools\BackupRestoreTool;
use App\Mcp\Tools\CategoriesReadTool;
use App\Mcp\Tools\CategoriesWriteTool;
use App\Mcp\Tools\DashboardReadTool;
use App\Mcp\Tools\DashboardWriteTool;
use App\Mcp\Tools\GoalsDeleteTool;
use App\Mcp\Tools\GoalsReadTool;
use App\Mcp\Tools\GoalsWriteTool;
use App\Mcp\Tools\HoldingsDeleteTool;
use App\Mcp\Tools\HoldingsReadTool;
use App\Mcp\Tools\HoldingsWriteTool;
use App\Mcp\Tools\HouseholdDataWipeTool;
use App\Mcp\Tools\ImportsPromoteTool;
use App\Mcp\Tools\ImportsReadTool;
use App\Mcp\Tools\ImportsWriteTool;
use App\Mcp\Tools\MembersReadTool;
use App\Mcp\Tools\NetWorthReadTool;
use App\Mcp\Tools\NetWorthWriteTool;
use App\Mcp\Tools\PayeeRulesApplyTool;
use App\Mcp\Tools\PayeeRulesDeleteTool;
use App\Mcp\Tools\PayeeRulesReadTool;
use App\Mcp\Tools\PayeeRulesWriteTool;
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
use App\Mcp\Tools\TransactionsDeleteTool;
use App\Mcp\Tools\TransactionsMarkReviewedTool;
use App\Mcp\Tools\TransactionsReadTool;
use App\Mcp\Tools\TransactionsWriteTool;
use App\Mcp\Tools\TransfersDeleteTool;
use App\Mcp\Tools\TransfersReadTool;
use App\Mcp\Tools\TransfersWriteTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Earmark')]
#[Version('1.0.0')]
#[Instructions('Earmark is the household\'s envelope budget, ledger and net-worth planner. You act as the signed-in member, with that member\'s household and role; an advisor can only read. Earmark records money; it never moves real money. Amounts are integer cents in the account currency (CAD unless an account says otherwise); a few budget fields that mirror the web form take decimal dollar strings and say so. Tools ending in _read only read. Tools ending in _write create or change records. Tools ending in _delete, and the bulk or irreversible tools (transactions_mark_reviewed, imports_promote, payee_rules_apply, reconciliation_write, backup_restore, household_data_wipe), refuse to act until called with confirm=true: call without it first to see what would change, ask the user, and only then confirm.')]
class EarmarkServer extends Server
{
    /**
     * Every tool is listed on one tools/list page, so clients that do not page still see them all.
     */
    public int $maxPaginationLength = 100;

    public int $defaultPaginationLength = 100;

    protected array $tools = [
        AccountsReadTool::class,
        AccountsWriteTool::class,
        AssumptionsReadTool::class,
        AssumptionsWriteTool::class,
        BackupReadTool::class,
        BackupRestoreTool::class,
        CategoriesReadTool::class,
        CategoriesWriteTool::class,
        DashboardReadTool::class,
        DashboardWriteTool::class,
        GoalsDeleteTool::class,
        GoalsReadTool::class,
        GoalsWriteTool::class,
        HoldingsDeleteTool::class,
        HoldingsReadTool::class,
        HoldingsWriteTool::class,
        HouseholdDataWipeTool::class,
        ImportsPromoteTool::class,
        ImportsReadTool::class,
        ImportsWriteTool::class,
        MembersReadTool::class,
        NetWorthReadTool::class,
        NetWorthWriteTool::class,
        PayeeRulesApplyTool::class,
        PayeeRulesDeleteTool::class,
        PayeeRulesReadTool::class,
        PayeeRulesWriteTool::class,
        PlanReadTool::class,
        PlanWriteTool::class,
        ReconciliationReadTool::class,
        ReconciliationWriteTool::class,
        RecurringReadTool::class,
        RecurringWriteTool::class,
        RegisteredReadTool::class,
        RegisteredWriteTool::class,
        ReportsDeleteTool::class,
        ReportsReadTool::class,
        ReportsWriteTool::class,
        ScenariosDeleteTool::class,
        ScenariosReadTool::class,
        ScenariosWriteTool::class,
        TransactionsDeleteTool::class,
        TransactionsMarkReviewedTool::class,
        TransactionsReadTool::class,
        TransactionsWriteTool::class,
        TransfersDeleteTool::class,
        TransfersReadTool::class,
        TransfersWriteTool::class,
    ];
}
