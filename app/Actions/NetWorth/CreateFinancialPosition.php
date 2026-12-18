<?php

namespace App\Actions\NetWorth;

use App\Models\FinancialPosition;
use App\Models\Household;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Adds an asset or liability to net worth together with its first valuation.
 */
class CreateFinancialPosition
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data  Validated StoreFinancialPositionRequest data.
     */
    public function handle(array $data, User $user, Household $household): FinancialPosition
    {
        return DB::transaction(function () use ($household, $data, $user): FinancialPosition {
            $position = FinancialPosition::query()->create([
                'household_id' => $household->id,
                'name' => $data['name'],
                'classification' => $data['classification'],
                'purpose' => $data['purpose'],
                'owner_user_id' => $data['owner_user_id'] ?? null,
            ]);

            $position->valuations()->create([
                'amount' => $data['amount'],
                'valued_at' => $data['valued_at'],
                'created_by_user_id' => $user->id,
            ]);

            return $position;
        });
    }
}
