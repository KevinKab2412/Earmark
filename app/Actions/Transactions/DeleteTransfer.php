<?php

namespace App\Actions\Transactions;

use App\Models\Household;
use App\Models\Transaction;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Deletes one leg of a transfer. The Transaction deleting hook unlinks the
 * other leg, which stays in the ledger as an ordinary transaction.
 */
class DeleteTransfer
{
    use AsAction;

    public function handle(Transaction $transaction, Household $household): void
    {
        abort_unless($transaction->household_id === $household->id && $transaction->transfer_pair_id, 403);

        $transaction->delete();
    }
}
