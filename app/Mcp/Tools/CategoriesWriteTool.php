<?php

namespace App\Mcp\Tools;

use App\Actions\Categories\CreateCategory;
use App\Actions\Categories\CreateCategoryGroup;
use App\Actions\Categories\SetCategoryArchived;
use App\Actions\Categories\UpdateCategory;
use App\Actions\Categories\UpdateCategoryGroup;
use App\Http\Requests\Household\StoreCategoryGroupRequest;
use App\Http\Requests\Household\StoreCategoryRequest;
use App\Http\Requests\Household\UpdateCategoryGroupRequest;
use App\Http\Requests\Household\UpdateCategoryRequest;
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

#[Name('categories_write')]
#[Description('Create or update categories and category groups, and archive or restore a category. create_category takes name, category_group_id, optional icon, starting_month (Y-m) and starting_balance as a decimal dollar string such as "120.00". update_category takes id plus the same fields. create_group takes name and direction; update_group takes id and name. archive_category and restore_category take id.')]
class CategoriesWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'create_category' => $this->category(app(CreateCategory::class)->handle(
                $this->validated(StoreCategoryRequest::class, $this->formInput($request), $user),
                $household,
            )),
            'update_category' => $this->updateCategory($request, $user, $household),
            'archive_category' => $this->category(app(SetCategoryArchived::class)->handle($this->findInHousehold(Category::class, $request->get('id'), $household), $household, true)),
            'restore_category' => $this->category(app(SetCategoryArchived::class)->handle($this->findInHousehold(Category::class, $request->get('id'), $household), $household, false)),
            'create_group' => $this->group(app(CreateCategoryGroup::class)->handle(
                $this->validated(StoreCategoryGroupRequest::class, $this->formInput($request), $user),
                $household,
            )),
            'update_group' => $this->updateGroup($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function updateCategory(Request $request, User $user, Household $household): ResponseFactory
    {
        $category = $this->findInHousehold(Category::class, $request->get('id'), $household);
        $data = $this->validated(UpdateCategoryRequest::class, $this->formInput($request), $user, ['category' => $category], 'PATCH');

        return $this->category(app(UpdateCategory::class)->handle($data, $category, $household));
    }

    private function updateGroup(Request $request, User $user, Household $household): ResponseFactory
    {
        $group = $this->findInHousehold(CategoryGroup::class, $request->get('id'), $household);
        $data = $this->validated(UpdateCategoryGroupRequest::class, $this->formInput($request), $user, ['categoryGroup' => $group], 'PATCH');

        return $this->group(app(UpdateCategoryGroup::class)->handle($data, $group, $household));
    }

    private function category(Category $category): ResponseFactory
    {
        $category->refresh();

        return Response::structured(['category' => [
            'id' => $category->id,
            'name' => $category->name,
            'category_group_id' => $category->category_group_id,
            'icon' => $category->icon,
            'starting_month' => $category->starting_month?->format('Y-m'),
            'starting_balance_cents' => $category->starting_balance,
            'archived' => $category->archived,
        ]]);
    }

    private function group(CategoryGroup $group): ResponseFactory
    {
        $group->refresh();

        return Response::structured(['group' => [
            'id' => $group->id,
            'name' => $group->name,
            'direction' => $group->direction,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create_category', 'update_category', 'archive_category', 'restore_category', 'create_group', 'update_group'])->required(),
            'id' => $schema->string()->description('Category id, or group id for update_group.'),
            'name' => $schema->string(),
            'category_group_id' => $schema->string(),
            'icon' => $schema->string(),
            'starting_month' => $schema->string()->description('Y-m'),
            'starting_balance' => $schema->string()->description('Decimal dollars, e.g. "120.00".'),
            'direction' => $schema->string()->enum(CategoryGroup::DIRECTIONS)->description('create_group only.'),
        ];
    }
}
