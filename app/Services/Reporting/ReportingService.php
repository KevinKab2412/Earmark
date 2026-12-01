<?php

namespace App\Services\Reporting;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Canonical, server-side reporting queries. Totals are computed from the same
 * filtered transaction rows the drilldown returns, so a report always reconciles
 * to its rows. Transfers and rows hidden by rules (excluded_from_reports) are
 * omitted (task #1255).
 */
class ReportingService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{income_cents: int, expense_cents: int, net_cents: int}
     */
    public function cashFlow(Household $household, array $filters): array
    {
        $totals = DB::query()
            ->fromSub($this->cashFlowEntries($household, $filters), 'entries')
            ->selectRaw('SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS income')
            ->selectRaw('SUM(CASE WHEN amount < 0 THEN amount ELSE 0 END) AS expense')
            ->first();
        $income = (int) ($totals->income ?? 0);
        $expense = (int) ($totals->expense ?? 0);

        return [
            'income_cents' => $income,
            'expense_cents' => $expense,
            'net_cents' => $income + $expense,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Paginator<int, stdClass>
     */
    public function cashFlowPage(Household $household, array $filters): Paginator
    {
        return DB::query()
            ->fromSub($this->cashFlowEntries($household, $filters), 'entries')
            ->leftJoin('categories', 'categories.id', '=', 'entries.category_id')
            ->orderByDesc('entries.date')
            ->orderBy('entries.split_row')
            ->orderByDesc('entries.created_at')
            ->orderByDesc('entries.id')
            ->simplePaginate(50, ['entries.id', 'entries.date', 'entries.payee', 'entries.amount', 'entries.split_row', 'categories.name as category'])
            ->withQueryString();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function cashFlowEntries(Household $household, array $filters): QueryBuilder
    {
        $transactions = $this->query($household, $filters)
            ->select(['id', 'date', 'created_at', 'payee', 'category_id', 'amount'])
            ->selectRaw('0 AS split_row');

        if (empty($filters['category_id'])) {
            return $transactions->toBase();
        }

        $splits = $this->reportableTransactions($household, $filters)
            ->join('transaction_splits', 'transaction_splits.transaction_id', '=', 'transactions.id')
            ->where('transaction_splits.category_id', $filters['category_id'])
            ->select([
                'transaction_splits.id',
                'transactions.date',
                'transaction_splits.created_at',
                'transactions.payee',
                'transaction_splits.category_id',
                'transaction_splits.amount',
            ])
            ->selectRaw('1 AS split_row');

        return $transactions->where('is_split', false)->toBase()->unionAll($splits->toBase());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  'expense'|'income'  $direction
     * @return list<array{category: string, total_cents: int}>
     */
    public function byCategory(Household $household, array $filters, string $direction): array
    {
        $comparison = $direction === 'income' ? '>' : '<';
        $categoryId = $filters['category_id'] ?? null;
        $ledger = $this->reportableTransactions($household, $filters);
        $transactions = (clone $ledger)
            ->where('transactions.is_split', false)
            ->where('transactions.amount', $comparison, 0)
            ->when(! empty($categoryId), fn (Builder $query) => $query->where('transactions.category_id', $categoryId))
            ->selectRaw('transactions.category_id, SUM(transactions.amount) AS total_cents')
            ->groupBy('transactions.category_id')
            ->toBase();

        $splits = $ledger->join('transaction_splits', 'transaction_splits.transaction_id', '=', 'transactions.id')
            ->where('transaction_splits.amount', $comparison, 0)
            ->when(! empty($categoryId), fn (Builder $query) => $query->where('transaction_splits.category_id', $categoryId))
            ->selectRaw('transaction_splits.category_id, SUM(transaction_splits.amount) AS total_cents')
            ->groupBy('transaction_splits.category_id')
            ->toBase();

        return DB::query()
            ->fromSub($transactions->unionAll($splits), 'category_totals')
            ->leftJoin('categories', 'categories.id', '=', 'category_totals.category_id')
            ->leftJoin('category_groups', 'category_groups.id', '=', 'categories.category_group_id')
            ->where(fn (QueryBuilder $query) => $query
                ->whereNull('category_totals.category_id')
                ->orWhere('category_groups.direction', $direction))
            ->get(['categories.name as category', 'category_totals.total_cents'])
            ->groupBy(fn (stdClass $row): string => $row->category ?? 'Uncategorized')
            ->map(fn ($totals, string $name): array => [
                'category' => $name,
                'total_cents' => (int) $totals->sum('total_cents'),
            ])
            ->sortBy('total_cents')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<array{id: string, date: string, account: ?string, payee: string, category: ?string, amount_cents: int}>
     */
    public function drilldown(Household $household, array $filters, int $limit = 500): array
    {
        if (empty($filters['category_id'])) {
            return $this->query($household, $filters)
                ->with(['account:id,name', 'category:id,name'])
                ->orderBy('date', 'desc')
                ->orderBy('created_at', 'desc')
                ->limit($limit)
                ->get()
                ->map(fn (Transaction $t): array => [
                    'id' => $t->id,
                    'date' => $t->date->toDateString(),
                    'account' => $t->account?->name,
                    'payee' => $t->payee,
                    'category' => $t->category?->name,
                    'amount_cents' => $t->amount,
                ])
                ->all();
        }

        $transactions = $this->query($household, $filters)
            ->where('is_split', false)
            ->with(['account:id,name', 'category:id,name'])
            ->orderBy('date', 'desc')
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get()
            ->map(fn (Transaction $transaction): array => [
                'id' => $transaction->id,
                'date' => $transaction->date->toDateString(),
                'account' => $transaction->account?->name,
                'payee' => $transaction->payee,
                'category' => $transaction->category?->name,
                'amount_cents' => $transaction->amount,
            ]);

        $splits = TransactionSplit::query()
            ->where('category_id', $filters['category_id'])
            ->whereHas('transaction', function ($query) use ($household, $filters): void {
                $query->where('household_id', $household->id)
                    ->whereNull('transfer_pair_id')
                    ->where('excluded_from_reports', false)
                    ->when(! empty($filters['from']), fn ($q) => $q->whereDate('date', '>=', $filters['from']))
                    ->when(! empty($filters['to']), fn ($q) => $q->whereDate('date', '<=', $filters['to']))
                    ->when(! empty($filters['account_id']), fn ($q) => $q->where('account_id', $filters['account_id']));
            })
            ->with(['transaction.account:id,name', 'transaction', 'category:id,name'])
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get()
            ->map(fn (TransactionSplit $split): array => [
                'id' => $split->id,
                'date' => $split->transaction?->date->toDateString() ?? '',
                'account' => $split->transaction?->account?->name,
                'payee' => $split->transaction?->payee ?? '',
                'category' => $split->category?->name,
                'amount_cents' => $split->amount,
            ]);

        return $transactions->concat($splits)
            ->sortByDesc('date')
            ->take($limit)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Transaction>
     */
    private function query(Household $household, array $filters): Builder
    {
        return $this->reportableTransactions($household, $filters)
            ->where(function (Builder $query): void {
                $query->whereNull('category_id')
                    ->orWhereHas('category.group', fn (Builder $groupQuery) => $groupQuery->whereIn('direction', ['income', 'expense']));
            })
            ->when(! empty($filters['category_id']), fn (Builder $q) => $q->where('category_id', $filters['category_id']));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Transaction>
     */
    private function reportableTransactions(Household $household, array $filters): Builder
    {
        return Transaction::query()
            ->where('transactions.household_id', $household->id)
            ->whereNull('transactions.transfer_pair_id')
            ->where('transactions.excluded_from_reports', false)
            ->when(! empty($filters['from']), fn (Builder $query) => $query->whereDate('transactions.date', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn (Builder $query) => $query->whereDate('transactions.date', '<=', $filters['to']))
            ->when(! empty($filters['account_id']), fn (Builder $query) => $query->where('transactions.account_id', $filters['account_id']));
    }
}
