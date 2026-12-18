<?php

namespace App\Actions\Reports;

use App\Models\Household;
use App\Models\SavedReport;
use Lorisleiva\Actions\Concerns\AsAction;

class DeleteSavedReport
{
    use AsAction;

    public function handle(SavedReport $savedReport, Household $household): void
    {
        abort_unless($savedReport->household_id === $household->id, 404);

        $savedReport->delete();
    }
}
