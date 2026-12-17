<?php

namespace App\Actions\Holdings;

use App\Models\Holding;
use App\Models\Household;
use App\Models\User;
use Lorisleiva\Actions\Concerns\AsAction;

class CreateHolding
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data  Validated StoreHoldingRequest data.
     */
    public function handle(array $data, User $user, Household $household): Holding
    {
        return Holding::query()->create([
            ...$data,
            'household_id' => $household->id,
            'currency' => 'CAD',
            'created_by_user_id' => $user->id,
        ]);
    }
}
