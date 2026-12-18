<?php

namespace App\Mcp\Tools;

use App\Models\Category;
use App\Models\CategoryGroup;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('categories_read')]
#[Description('List the household\'s category groups (income, expense or transfer) with their active categories, plus archived categories. Use the ids with plan_*, transactions_* and payee_rules_* tools.')]
#[IsReadOnly]
class CategoriesReadTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $groups = $household->categoryGroups()
            ->where('archived', false)
            ->with(['categories' => fn ($query) => $query->where('archived', false)->orderBy('sort_order')->orderBy('name')])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->map(fn (CategoryGroup $group): array => [
                'id' => $group->id,
                'name' => $group->name,
                'direction' => $group->direction,
                'categories' => $group->categories->map(fn (Category $category): array => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'icon' => $category->icon,
                    'kind' => $category->kind,
                    'budgetable' => $category->isBudgetable(),
                    'starting_month' => $category->starting_month?->format('Y-m'),
                    'starting_balance_cents' => $category->starting_balance,
                ])->values()->all(),
            ])->values()->all();

        $archived = $household->categories()
            ->where('archived', true)
            ->with('group:id,name,direction')
            ->orderBy('name')
            ->get()
            ->map(fn (Category $category): array => [
                'id' => $category->id,
                'name' => $category->name,
                'group' => $category->group?->name,
                'direction' => $category->group?->direction,
            ])->values()->all();

        return Response::structured(['groups' => $groups, 'archived_categories' => $archived]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
