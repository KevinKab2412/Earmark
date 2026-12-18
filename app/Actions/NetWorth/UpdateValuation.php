<?php

namespace App\Actions\NetWorth;

use App\Models\Household;
use App\Models\Valuation;
use Lorisleiva\Actions\Concerns\AsAction;

class UpdateValuation
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data  Validated UpdateValuationRequest data.
     */
    public function handle(Valuation $valuation, array $data, Household $household): Valuation
    {
        abort_unless($valuation->financialPosition->household_id === $household->id, 404);

        $valuation->update($data);

        return $valuation;
    }
}
