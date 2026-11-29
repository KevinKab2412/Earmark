<?php

namespace App\Actions\Transactions;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Lorisleiva\Actions\Concerns\AsAction;

class TransferFunds
{
    use AsAction;

    /**
     * @param  array{date: string, from_account_id: string, to_account_id: string, category_id: string, amount: int, memo: ?string, goal_id?: ?string}  $data
     * @return array{0: Transaction, 1: Transaction}
     */
    public function handle(array $data, User $user, Household $household): array
    {
        if ($data['from_account_id'] === $data['to_account_id']) {
            throw new InvalidArgumentException('Transfer source and destination must be different accounts.');
        }

        if ($data['amount'] <= 0) {
            throw new InvalidArgumentException('Transfer amount must be positive cents.');
        }

        return DB::transaction(function () use ($data, $user, $household) {
            $pairId = (string) Str::ulid();
            $payee = 'Transfer';
            $memo = $data['memo'] ?? null;

            $out = Transaction::query()->create([
                'household_id' => $household->id,
                'date' => $data['date'],
                'account_id' => $data['from_account_id'],
                'payee' => $payee,
                'category_id' => $data['category_id'],
                'amount' => -$data['amount'],
                'memo' => $memo,
                'is_split' => false,
                'source' => 'manual',
                'transfer_pair_id' => $pairId,
                'goal_id' => null,
                'created_by_user_id' => $user->id,
            ]);

            $in = Transaction::query()->create([
                'household_id' => $household->id,
                'date' => $data['date'],
                'account_id' => $data['to_account_id'],
                'payee' => $payee,
                'category_id' => $data['category_id'],
                'amount' => $data['amount'],
                'memo' => $memo,
                'is_split' => false,
                'source' => 'manual',
                'transfer_pair_id' => $pairId,
                'goal_id' => $data['goal_id'] ?? null,
                'created_by_user_id' => $user->id,
            ]);

            return [$out, $in];
        });
    }
}
