<?php

namespace App\Actions\NetWorth;

use App\Models\Household;
use App\Models\HouseholdPlan;
use Illuminate\Support\Facades\DB;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * Saves the household's investable-wealth plan. The latest plan is updated in
 * place and its contribution phases are replaced by the ones given.
 */
class SaveHouseholdPlan
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data  Validated StoreHouseholdPlanRequest data.
     */
    public function handle(array $data, Household $household): HouseholdPlan
    {
        return DB::transaction(function () use ($household, $data): HouseholdPlan {
            $attributes = [
                'target_cents' => $data['target_cents'],
                'target_year' => $data['target_year'],
                'inflation_bps' => $data['inflation_bps'],
                'return_bps' => $data['return_bps'],
                'windfall_cents' => $data['windfall_cents'] ?? 0,
                'windfall_year' => $data['windfall_year'] ?? null,
            ];

            $plan = $household->plans()->latest()->first();
            $plan
                ? $plan->update($attributes)
                : $plan = $household->plans()->create($attributes);

            $plan->contributionPhases()->delete();

            foreach ($data['phases'] as $index => $phase) {
                $plan->contributionPhases()->create([
                    ...$phase,
                    'sort_order' => $index,
                ]);
            }

            return $plan;
        });
    }
}
