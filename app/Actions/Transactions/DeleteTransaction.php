<?php

namespace App\Actions\Transactions;

use App\Models\Transaction;
use App\Models\User;
use App\Services\Transaction\TransactionActivityLogger;
use App\Support\Money;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Deletes a ledger transaction and records the deletion in the activity trail.
 * The audit entry keeps a description of what was removed even though the row is
 * gone (task #1246). Transfer legs are managed as transfers, and reconciled rows
 * are locked, so both are refused here for every caller.
 */
class DeleteTransaction
{
    use AsAction;

    public function __construct(private TransactionActivityLogger $activity) {}

    /**
     * Why this transaction cannot be deleted, or null when it can.
     */
    public static function refusal(Transaction $transaction): ?string
    {
        return match (true) {
            $transaction->transfer_pair_id !== null => 'Transfers are managed on the transfers page.',
            (bool) $transaction->reconciled => 'Reconciled transactions cannot be deleted.',
            default => null,
        };
    }

    public function handle(Transaction $transaction, User $user): void
    {
        $refusal = self::refusal($transaction);
        abort_if($refusal !== null, 422, (string) $refusal);

        $household = $transaction->household;

        $description = sprintf(
            "Deleted '%s' for %s on %s",
            $transaction->payee,
            Money::format($transaction->amount),
            $transaction->date->toDateString(),
        );

        $transaction->delete();

        $this->activity->log($household, $user, null, 'deleted', $description);
    }
}
