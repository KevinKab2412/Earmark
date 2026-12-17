<?php

namespace App\Actions\Scenarios;

use App\Models\Household;
use App\Models\Scenario;
use Lorisleiva\Actions\Concerns\AsAction;

class DeleteScenario
{
    use AsAction;

    public function handle(Scenario $scenario, Household $household): void
    {
        abort_unless($scenario->household_id === $household->id, 404);

        $scenario->delete();
    }
}
