<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\Transaction;

trait ShapesTransactions
{
    /**
     * @return array<string, mixed>
     */
    protected function transactionShape(Transaction $transaction): array
    {
        return [
            'id' => $transaction->id,
            'date' => $transaction->date->toDateString(),
            'account_id' => $transaction->account_id,
            'account' => $transaction->account?->name,
            'payee' => $transaction->payee,
            'category_id' => $transaction->category_id,
            'category' => $transaction->category?->name,
            'amount_cents' => $transaction->amount,
            'memo' => $transaction->memo,
            'cleared' => $transaction->cleared,
            'reviewed' => $transaction->reviewed,
            'reconciled' => $transaction->reconciled,
            'review_assignee_id' => $transaction->review_assignee_id,
            'source' => $transaction->source,
            'is_split' => $transaction->is_split,
            'goal_id' => $transaction->goal_id,
            'transfer_pair_id' => $transaction->transfer_pair_id,
        ];
    }
}
