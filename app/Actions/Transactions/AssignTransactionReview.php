<?php

namespace App\Actions\Transactions;

use App\Models\Transaction;
use App\Models\User;
use App\Services\Transaction\TransactionActivityLogger;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Assigns a transaction to a household member for review (or clears the
 * assignment) and records the change in the activity trail.
 */
class AssignTransactionReview
{
    use AsAction;

    public function __construct(private TransactionActivityLogger $activity) {}

    public function handle(Transaction $transaction, ?int $assigneeId, User $user): Transaction
    {
        $transaction->update(['review_assignee_id' => $assigneeId, 'reviewed' => false]);

        $description = $assigneeId
            ? sprintf("Assigned '%s' to %s for review", $transaction->payee, User::query()->whereKey($assigneeId)->value('name'))
            : sprintf("Cleared the review assignment on '%s'", $transaction->payee);

        $this->activity->log($transaction->household, $user, $transaction, 'assigned', $description);

        return $transaction;
    }
}
