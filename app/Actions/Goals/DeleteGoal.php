<?php

namespace App\Actions\Goals;

use App\Models\Goal;
use App\Models\Household;
use Lorisleiva\Actions\Concerns\AsAction;

class DeleteGoal
{
    use AsAction;

    public function handle(Goal $goal, Household $household): void
    {
        abort_unless($goal->household_id === $household->id, 404);

        $goal->delete();
    }
}
