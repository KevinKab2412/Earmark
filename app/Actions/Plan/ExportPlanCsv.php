<?php

namespace App\Actions\Plan;

use App\Models\CategoryGroup;
use App\Models\Household;
use App\Services\CategoryBudgetService;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Builds the budget plan for one month as CSV: one row per active category with
 * its planned, actual and remaining amounts.
 */
class ExportPlanCsv
{
    use AsAction;

    public function __construct(private CategoryBudgetService $budget) {}

    /**
     * @return array{filename: string, csv: string}
     */
    public function handle(Household $household, CarbonImmutable $month): array
    {
        $groups = $household->categoryGroups()
            ->where('archived', false)
            ->with(['categories' => function ($query): void {
                $query->where('archived', false)->with('group:id,direction')->orderBy('sort_order')->orderBy('name');
            }])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            return ['filename' => $this->filename($month), 'csv' => ''];
        }

        fputcsv($handle, ['Section', 'Group', 'Category', 'Planned', 'Actual', 'Remaining']);

        $summaries = $this->budget->summariesForMonth(
            $groups->flatMap(fn (CategoryGroup $group) => $group->categories),
            $month->year,
            $month->month,
        );

        foreach ($groups as $group) {
            foreach ($group->categories as $category) {
                $summary = $summaries[$category->id];
                $budgetable = $category->isBudgetable();
                $section = match ($category->direction) {
                    'income' => 'Income',
                    'expense' => 'Expenses',
                    default => 'Transfers',
                };

                fputcsv($handle, [
                    $section,
                    $group->name,
                    $category->name,
                    Money::format($summary['planned_amount']),
                    Money::format($summary['activity']),
                    $budgetable ? Money::format($summary['available']) : '',
                ]);
            }
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return ['filename' => $this->filename($month), 'csv' => $csv];
    }

    private function filename(CarbonImmutable $month): string
    {
        return sprintf('plan-%04d-%02d.csv', $month->year, $month->month);
    }
}
