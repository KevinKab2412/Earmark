<?php

namespace App\Actions\Holdings;

use App\Models\Holding;
use App\Models\Household;
use Lorisleiva\Actions\Concerns\AsAction;

class DeleteHolding
{
    use AsAction;

    public function handle(Holding $holding, Household $household): void
    {
        abort_unless($holding->household_id === $household->id, 404);

        $holding->delete();
    }
}
