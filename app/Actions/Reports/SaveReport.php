<?php

namespace App\Actions\Reports;

use App\Models\Household;
use App\Models\SavedReport;
use App\Models\User;
use Lorisleiva\Actions\Concerns\AsAction;

class SaveReport
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data  Validated SaveReportRequest data.
     */
    public function handle(array $data, User $user, Household $household): SavedReport
    {
        return SavedReport::query()->create([
            ...$data,
            'household_id' => $household->id,
            'created_by_user_id' => $user->id,
        ]);
    }
}
