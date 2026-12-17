<?php

namespace App\Mcp\Tools;

use App\Actions\Reports\ExportReportCsv;
use App\Models\Category;
use App\Models\Household;
use App\Models\SavedReport;
use App\Models\User;
use App\Services\CategoryBudgetService;
use App\Services\NetWorth\SnapshotService;
use App\Services\Reporting\ReportingService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('reports_read')]
#[Description('Run household reports. run: a report of type cash_flow (income, expense, net and matching transactions), spending or income (totals by category), budget (available per category for year/month) or net_worth (12 months of history), filtered by from, to (Y-m-d), account_id, category_id, year and month. export_csv: the same report as the CSV the web app downloads. saved: the saved report definitions. Amounts are integer cents.')]
#[IsReadOnly]
class ReportsReadTool extends EarmarkTool
{
    public function __construct(
        private ReportingService $reporting,
        private CategoryBudgetService $budget,
        private SnapshotService $snapshot,
    ) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $type = in_array($request->get('type'), ExportReportCsv::TYPES, true) ? (string) $request->get('type') : 'cash_flow';
        $filters = [
            'from' => $this->stringArgument($request, 'from'),
            'to' => $this->stringArgument($request, 'to'),
            'account_id' => $this->stringArgument($request, 'account_id'),
            'category_id' => $this->stringArgument($request, 'category_id'),
            'year' => $this->intArgument($request, 'year') ?? (int) now()->year,
            'month' => $this->intArgument($request, 'month') ?? (int) now()->month,
        ];

        return match ($this->action($request)) {
            'run' => Response::structured(['type' => $type, 'filters' => $filters, ...$this->report($request, $household, $type, $filters)]),
            'export_csv' => Response::structured(app(ExportReportCsv::class)->handle($household, $type, $filters)),
            'saved' => Response::structured(['saved_reports' => SavedReport::query()
                ->where('household_id', $household->id)
                ->orderBy('name')
                ->get()
                ->map(fn (SavedReport $report): array => ['id' => $report->id, 'name' => $report->name, 'type' => $report->type, 'filters' => $report->filters])
                ->all()]),
            default => $this->unknownAction($request),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function report(Request $request, Household $household, string $type, array $filters): array
    {
        return match ($type) {
            'spending' => ['rows' => $this->reporting->byCategory($household, $filters, 'expense')],
            'income' => ['rows' => $this->reporting->byCategory($household, $filters, 'income')],
            'budget' => ['rows' => $this->budgetRows($household, $filters)],
            'net_worth' => ['rows' => array_map(fn (array $point): array => [
                'date' => $point['date'],
                'total_net_worth_cents' => $point['total_net_worth_cents'],
                'investable_cents' => $point['investable_cents'],
            ], $this->snapshot->history($household, 12))],
            default => [
                ...$this->reporting->cashFlow($household, $filters),
                'transactions' => $this->reporting->drilldown($household, $filters, $this->limit($request)),
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{category_id: string, category: string, available_cents: int}>
     */
    private function budgetRows(Household $household, array $filters): array
    {
        $categories = $household->categories()
            ->where('archived', false)
            ->whereHas('group', fn ($query) => $query->whereIn('direction', ['income', 'expense']))
            ->with('group:id,direction')
            ->orderBy('name')
            ->get();
        $summaries = $this->budget->summariesForMonth($categories, $filters['year'], $filters['month']);

        return array_values($categories->map(fn (Category $category): array => [
            'category_id' => $category->id,
            'category' => $category->name,
            'available_cents' => $summaries[$category->id]['available'],
        ])->all());
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['run', 'export_csv', 'saved'])->required(),
            'type' => $schema->string()->enum(ExportReportCsv::TYPES)->description('Default cash_flow.'),
            'from' => $schema->string()->description('Y-m-d'),
            'to' => $schema->string()->description('Y-m-d'),
            'account_id' => $schema->string(),
            'category_id' => $schema->string(),
            'year' => $schema->integer()->min(2000)->max(2100),
            'month' => $schema->integer()->min(1)->max(12),
            'limit' => $schema->integer()->min(1)->max(200)->description('cash_flow: most transactions to return (default 50).'),
        ];
    }
}
