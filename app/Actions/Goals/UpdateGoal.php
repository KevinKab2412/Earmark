<?php

namespace App\Actions\Goals;

use App\Models\Goal;
use App\Models\User;
use Lorisleiva\Actions\Concerns\AsAction;

class UpdateGoal
{
    use AsAction;

    public function __construct(private EnableSavingsGoalRollover $enableRollover) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(Goal $goal, array $data, User $user): Goal
    {
        unset($data['household_id'], $data['created_by_user_id']);

        $goal->fill($data)->save();

        $this->enableRollover->handle($goal->refresh(), $user);

        return $goal;
    }
}
