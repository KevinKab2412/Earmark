<?php

namespace App\Actions\Transactions;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Transaction\TransactionService;
use Lorisleiva\Actions\Concerns\AsAction;

class CreateTransaction
{
    use AsAction;

    public function __construct(private TransactionService $transactions) {}

    /**
     * @param  array<string, mixed>  $data  Input validated by StoreTransactionRequest.
     */
    public function handle(array $data, User $user, Household $household): Transaction
    {
        return $this->transactions->create([
            ...$data,
            'source' => 'manual',
        ], $user, $household);
    }
}
