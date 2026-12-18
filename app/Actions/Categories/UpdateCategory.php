<?php

namespace App\Actions\Categories;

use App\Models\Category;
use App\Models\Household;
use App\Services\Category\CategoryService;

class UpdateCategory
{
    public function __construct(private CategoryService $categories) {}

    /**
     * @param  array<string, mixed>  $data  Input validated by UpdateCategoryRequest.
     */
    public function handle(array $data, Category $category, Household $household): Category
    {
        return $this->categories->update($data, $category, $household);
    }
}
