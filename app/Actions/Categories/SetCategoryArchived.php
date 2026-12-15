<?php

namespace App\Actions\Categories;

use App\Models\Category;
use App\Models\Household;
use App\Services\Category\CategoryService;

class SetCategoryArchived
{
    public function __construct(private CategoryService $categories) {}

    public function handle(Category $category, Household $household, bool $archived): Category
    {
        return $this->categories->setArchived($category, $household, $archived);
    }
}
