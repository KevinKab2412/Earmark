<?php

namespace App\Actions\Goals;

use App\Actions\Categories\SetCategoryRollover;
use App\Models\Category;
use App\Models\Goal;
use App\Models\User;
use Lorisleiva\Actions\Concerns\AsAction;

/**
 * A savings goal tracked by a category needs that category's balance to carry
 * forward, so saving one turns on the category's rollover from this month.
 */
class EnableSavingsGoalRollover
{
    use AsAction;

    public function __construct(private SetCategoryRollover $setCategoryRollover) {}

    public function handle(Goal $goal, User $user): void
    {
        if ($goal->type !== 'save_up' || $goal->linked_category_id === null) {
            return;
        }

        $category = Category::query()->find($goal->linked_category_id);
        if (! $category) {
            return;
        }

        $now = now();
        $this->setCategoryRollover->handle($category, true, $now->year, $now->month, $user);
    }
}
