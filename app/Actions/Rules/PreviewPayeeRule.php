<?php

namespace App\Actions\Rules;

use App\Models\Household;
use App\Models\PayeeRule;
use App\Models\Transaction;
use App\Services\Payee\PayeeRuleService;
use App\Support\Money;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Shows what a draft payee rule would change on existing transactions, without
 * saving the rule or touching the ledger.
 */
class PreviewPayeeRule
{
    use AsAction;

    public function __construct(private PayeeRuleService $rules) {}

    /**
     * @param  array<string, mixed>  $data  Validated PreviewPayeeRuleRequest data.
     * @return array{total: int, rows: list<array{id: string, date: string, amount: string, payee_before: string, payee_after: string, category_before: ?string, category_after: ?string, hidden: bool, needs_review: bool}>}
     */
    public function handle(Household $household, array $data): array
    {
        $draft = new PayeeRule([
            'pattern' => $data['pattern'],
            'category_id' => $data['category_id'] ?? null,
            'rename_to' => $data['rename_to'] ?? null,
            'hide_from_reports' => (bool) ($data['hide_from_reports'] ?? false),
            'mark_for_review' => (bool) ($data['mark_for_review'] ?? false),
        ]);

        $categories = $household->categories()->pluck('name', 'id');

        $matches = $this->rules->matchingTransactions($household, $data['pattern']);

        $rows = array_values($matches->take(50)->map(function (Transaction $transaction) use ($draft, $categories): array {
            $after = $transaction->replicate();
            $this->rules->applyTo($draft, $after);

            return [
                'id' => $transaction->id,
                'date' => $transaction->date->toDateString(),
                'amount' => Money::format($transaction->amount),
                'payee_before' => $transaction->payee,
                'payee_after' => $after->payee,
                'category_before' => $transaction->category_id ? $categories[$transaction->category_id] ?? null : null,
                'category_after' => $after->category_id ? $categories[$after->category_id] ?? null : null,
                'hidden' => $after->excluded_from_reports,
                'needs_review' => ! $after->reviewed,
            ];
        })->all());

        return [
            'total' => $matches->count(),
            'rows' => $rows,
        ];
    }
}
