<?php

namespace App\Actions\Registered;

use App\Models\Household;
use App\Models\RegisteredAccountEvent;
use App\Models\User;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Records a registered-account event: a contribution, a Home Buyers' Plan
 * withdrawal or repayment, or a contribution-room override.
 */
class RecordRegisteredEvent
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data  Validated StoreRegisteredEventRequest data.
     */
    public function handle(array $data, User $user, Household $household): RegisteredAccountEvent
    {
        return RegisteredAccountEvent::query()->create([
            ...$data,
            'household_id' => $household->id,
            'created_by_user_id' => $user->id,
        ]);
    }
}
