<?php

namespace App\Actions\NetWorth;

use App\Models\Household;
use App\Models\Valuation;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Archives an active valuation, or restores an archived one.
 */
class ToggleValuationArchived
{
    use AsAction;

    public function handle(Valuation $valuation, Household $household): Valuation
    {
        abort_unless($valuation->financialPosition->household_id === $household->id, 404);

        $valuation->update(['archived' => ! $valuation->archived]);

        return $valuation;
    }
}
