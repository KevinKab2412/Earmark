<?php

namespace App\Http\Controllers\Household;

use App\Actions\Reports\DeleteSavedReport;
use App\Actions\Reports\ExportReportCsv;
use App\Actions\Reports\SaveReport;
use App\Concerns\ResolvesHousehold;
use App\Http\Controllers\Controller;
use App\Http\Requests\Household\SaveReportRequest;
use App\Models\Household;
use App\Models\SavedReport;
use App\Services\NetWorth\SnapshotService;
use App\Services\Reporting\ReportingService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

class ReportController extends Controller
{
    use ResolvesHousehold;

    public function __construct(
        private ReportingService $reporting,
        private SnapshotService $snapshot,
        private ExportReportCsv $exportCsv,
    ) {}

    public function index(Request $request): Response
    {
        $household = $this->household($request);
        $type = in_array($request->query('type'), ExportReportCsv::TYPES, true) ? $request->query('type') : 'cash_flow';
        $filters = $this->filters($request);

        return Inertia::render('household/Reports', [
            'type' => $type,
            'filters' => $filters,
            'result' => fn (): array => $this->result($household, $type, $filters),
            'savedReports' => fn () => SavedReport::query()
                ->where('household_id', $household->id)
                ->orderBy('name')
                ->get()
                ->map(fn (SavedReport $report): array => [
                    'id' => $report->id,
                    'name' => $report->name,
                    'type' => $report->type,
                    'filters' => $report->filters,
                ]),
            'accounts' => fn () => $household->accounts()->where('archived', false)->orderBy('name')->get(['id', 'name']),
            'categories' => fn () => $household->categories()
                ->where('archived', false)
                ->whereHas('group', fn ($query) => $query->whereIn('direction', ['income', 'expense']))
                ->orderBy('name')
                ->toBase()
                ->get(['id', 'name']),
            'types' => ExportReportCsv::TYPES,
        ]);
    }

    public function export(Request $request): HttpResponse
    {
        $household = $this->household($request);
        $type = in_array($request->query('type'), ExportReportCsv::TYPES, true) ? $request->query('type') : 'cash_flow';
        $filters = $this->filters($request);

        ['filename' => $filename, 'csv' => $csv] = $this->exportCsv->handle($household, $type, $filters);

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    public function store(SaveReportRequest $request, SaveReport $action): RedirectResponse
    {
        $action->handle($request->validated(), $request->user(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Report saved.')]);

        return back();
    }

    public function destroy(Request $request, SavedReport $savedReport, DeleteSavedReport $action): RedirectResponse
    {
        $action->handle($savedReport, $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved report removed.')]);

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request): array
    {
        return [
            'from' => $request->string('from')->toString() ?: null,
            'to' => $request->string('to')->toString() ?: null,
            'account_id' => $request->string('account_id')->toString() ?: null,
            'category_id' => $request->string('category_id')->toString() ?: null,
            'year' => (int) $request->integer('year', now()->year),
            'month' => (int) $request->integer('month', now()->month),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function result(Household $household, string $type, array $filters): array
    {
        return match ($type) {
            'spending' => ['rows' => $this->formatCategory($this->reporting->byCategory($household, $filters, 'expense'))],
            'income' => ['rows' => $this->formatCategory($this->reporting->byCategory($household, $filters, 'income'))],
            'budget' => ['rows' => $this->exportCsv->budgetRows($household, $filters)],
            'net_worth' => ['rows' => collect($this->snapshot->history($household, 12))->map(fn (array $p): array => [
                'label' => $p['date'],
                'value' => Money::format($p['total_net_worth_cents']),
            ])->all()],
            default => $this->cashFlowResult($household, $filters),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function cashFlowResult(Household $household, array $filters): array
    {
        $totals = $this->reporting->cashFlow($household, $filters);
        $entries = $this->reporting->cashFlowPage($household, $filters);

        return [
            'income' => Money::format($totals['income_cents']),
            'expense' => Money::format($totals['expense_cents']),
            'net' => Money::format($totals['net_cents']),
            'drilldown' => [
                'data' => array_map(fn (stdClass $entry): array => [
                    'id' => $entry->split_row ? 'split-'.$entry->id : $entry->id,
                    'date' => substr($entry->date, 0, 10),
                    'payee' => $entry->payee,
                    'category' => $entry->category,
                    'amount' => Money::format((int) $entry->amount),
                ], $entries->items()),
                'prev_page_url' => $entries->previousPageUrl(),
                'next_page_url' => $entries->nextPageUrl(),
            ],
        ];
    }

    /**
     * @param  list<array{category: string, total_cents: int}>  $rows
     * @return list<array{label: string, value: string}>
     */
    private function formatCategory(array $rows): array
    {
        return array_values(collect($rows)->map(fn (array $r): array => [
            'label' => $r['category'],
            'value' => Money::format($r['total_cents']),
        ])->all());
    }
}
