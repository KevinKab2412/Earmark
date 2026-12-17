<?php

namespace App\Actions\Reports;

use App\Models\Category;
use App\Models\Household;
use App\Services\CategoryBudgetService;
use App\Services\NetWorth\SnapshotService;
use App\Services\Reporting\ReportingService;
use App\Support\Money;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Builds a report as CSV for the given type and filters.
 */
class ExportReportCsv
{
    use AsAction;

    public const TYPES = ['cash_flow', 'spending', 'income', 'budget', 'net_worth'];

    public function __construct(
        private ReportingService $reporting,
        private CategoryBudgetService $budget,
        private SnapshotService $snapshot,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{filename: string, csv: string}
     */
    public function handle(Household $household, string $type, array $filters): array
    {
        [$headers, $rows] = $this->csvRows($household, $type, $filters);

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return ['filename' => $type.'-report.csv', 'csv' => ''];
        }

        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return ['filename' => $type.'-report.csv', 'csv' => $csv];
    }

    /**
     * Each income and expense category with the amount still available in the filtered month.
     *
     * @param  array<string, mixed>  $filters
     * @return list<array{label: string, value: string}>
     */
    public function budgetRows(Household $household, array $filters): array
    {
        $categories = $household->categories()
            ->where('archived', false)
            ->whereHas('group', fn ($query) => $query->whereIn('direction', ['income', 'expense']))
            ->with('group:id,direction')
            ->orderBy('name')
            ->get();
        $summaries = $this->budget->summariesForMonth($categories, $filters['year'], $filters['month']);

        return array_values($categories->map(fn (Category $category): array => [
            'label' => $category->name,
            'value' => Money::format($summaries[$category->id]['available']),
        ])->all());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{0: list<string>, 1: list<list<string>>}
     */
    private function csvRows(Household $household, string $type, array $filters): array
    {
        if (in_array($type, ['spending', 'income'], true)) {
            $rows = $this->reporting->byCategory($household, $filters, $type === 'income' ? 'income' : 'expense');

            return [['Category', 'Amount'], array_values(collect($rows)->map(fn (array $r): array => [$r['category'], Money::format($r['total_cents'])])->all())];
        }

        if ($type === 'net_worth') {
            return [['Month', 'Total'], array_values(collect($this->snapshot->history($household, 12))->map(fn (array $p): array => [$p['date'], Money::format($p['total_net_worth_cents'])])->all())];
        }

        if ($type === 'budget') {
            return [['Category', 'Available'], array_map(fn (array $r): array => [$r['label'], $r['value']], $this->budgetRows($household, $filters))];
        }

        return [['Date', 'Account', 'Payee', 'Category', 'Amount'], array_values(collect($this->reporting->drilldown($household, $filters))->map(fn (array $r): array => [
            $r['date'], $r['account'] ?? '', $r['payee'], $r['category'] ?? '', Money::format($r['amount_cents']),
        ])->all())];
    }
}
