<?php

namespace App\Actions\Goals;

use App\Models\Goal;
use App\Models\Household;
use Lorisleiva\Actions\Concerns\AsAction;

class ReorderGoals
{
    use AsAction;

    /**
     * @param  list<string>  $orderedIds
     */
    public function handle(Household $household, array $orderedIds): void
    {
        foreach ($orderedIds as $position => $id) {
            Goal::query()->where('household_id', $household->id)->whereKey($id)->update(['sort_order' => $position]);
        }
    }
}
