<?php

namespace App\Actions\NetWorth;

use App\Models\FinancialPosition;
use App\Models\Household;
use App\Models\User;
use App\Models\Valuation;
use Lorisleiva\Actions\Concerns\AsAction;

class RecordValuation
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data  Validated StoreValuationRequest data.
     */
    public function handle(FinancialPosition $position, array $data, User $user, Household $household): Valuation
    {
        abort_unless($position->household_id === $household->id, 403);

        return $position->valuations()->create([
            ...$data,
            'created_by_user_id' => $user->id,
        ]);
    }
}
