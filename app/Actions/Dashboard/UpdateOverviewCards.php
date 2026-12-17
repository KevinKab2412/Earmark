<?php

namespace App\Actions\Dashboard;

use App\Models\Household;
use Lorisleiva\Actions\Concerns\AsAction;

class UpdateOverviewCards
{
    use AsAction;

    /**
     * @param  list<string>  $cards
     */
    public function handle(Household $household, array $cards): Household
    {
        $household->update(['overview_cards' => $cards]);

        return $household;
    }
}
