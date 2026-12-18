<?php

namespace App\Actions\Assumptions;

use App\Models\Assumption;
use App\Models\Household;
use App\Models\User;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Records a household-specific override of a planning assumption.
 */
class OverrideAssumption
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data  Validated OverrideAssumptionRequest data.
     */
    public function handle(array $data, User $user, Household $household): Assumption
    {
        return Assumption::query()->create([
            ...$data,
            'household_id' => $household->id,
            'jurisdiction' => 'CA',
            'catalogue_version' => 'household-override',
            'created_by_user_id' => $user->id,
        ]);
    }
}
