<?php

namespace App\Mcp\Tools;

use App\Actions\Categories\MoveBudgetFunds;
use App\Actions\Categories\SetCategoryBudgetPlan;
use App\Actions\Categories\SetCategoryRollover;
use App\Http\Requests\Household\MoveCategoryBudgetRequest;
use App\Http\Requests\Household\SetCategoryBudgetPlanRequest;
use App\Http\Requests\Household\SetCategoryRolloverRequest;
use App\Models\Category;
use App\Models\Household;
use App\Models\User;
use App\Services\CategoryBudgetService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('plan_write')]
#[Description('Change the budget plan. set_budget: id (category), amount as a decimal dollar string such as "250.00", year, month and apply_to_future_months; an expense plan that would exceed the expected income forecast is refused. set_rollover: id, enabled, year, month (expense categories only). move_funds: from_category_id, to_category_id, amount as a decimal dollar string, year, month and optional memo. These are budget records; no money moves.')]
class PlanWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'set_budget' => $this->setBudget($request, $user, $household),
            'set_rollover' => $this->setRollover($request, $user, $household),
            'move_funds' => $this->moveFunds($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function setBudget(Request $request, User $user, Household $household): ResponseFactory
    {
        $category = $this->findInHousehold(Category::class, $request->get('id'), $household);
        $data = $this->validated(SetCategoryBudgetPlanRequest::class, $this->formInput($request), $user, ['category' => $category]);

        app(SetCategoryBudgetPlan::class)->handle(
            $category,
            (int) $data['amount_cents'],
            (int) $data['year'],
            (int) $data['month'],
            (bool) $data['apply_to_future_months'],
            $user,
        );

        return $this->summary($category, (int) $data['year'], (int) $data['month']);
    }

    private function setRollover(Request $request, User $user, Household $household): ResponseFactory
    {
        $category = $this->findInHousehold(Category::class, $request->get('id'), $household);
        $data = $this->validated(SetCategoryRolloverRequest::class, $this->formInput($request), $user, ['category' => $category]);

        app(SetCategoryRollover::class)->handle($category, (bool) $data['enabled'], (int) $data['year'], (int) $data['month'], $user);

        return $this->summary($category, (int) $data['year'], (int) $data['month']);
    }

    private function moveFunds(Request $request, User $user, Household $household): ResponseFactory
    {
        $move = app(MoveBudgetFunds::class)->handle(
            $this->validated(MoveCategoryBudgetRequest::class, $this->formInput($request), $user),
            $user,
            $household,
        );

        return Response::structured(['move' => [
            'id' => $move->id,
            'from_category_id' => $move->from_category_id,
            'to_category_id' => $move->to_category_id,
            'amount_cents' => $move->amount,
            'effective_month' => $move->effective_month->format('Y-m'),
            'memo' => $move->memo,
        ]]);
    }

    private function summary(Category $category, int $year, int $month): ResponseFactory
    {
        $summary = app(CategoryBudgetService::class)->summaryForMonth($category->refresh(), $year, $month);

        return Response::structured([
            'category_id' => $category->id,
            'year' => $year,
            'month' => $month,
            'planned_cents' => $summary['planned_amount'],
            'available_cents' => $summary['available'],
            'rollover_enabled' => $summary['rollover_enabled'],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['set_budget', 'set_rollover', 'move_funds'])->required(),
            'id' => $schema->string()->description('Category id for set_budget and set_rollover.'),
            'amount' => $schema->string()->description('Decimal dollars, e.g. "250.00".'),
            'year' => $schema->integer()->min(2000)->max(2100),
            'month' => $schema->integer()->min(1)->max(12),
            'apply_to_future_months' => $schema->boolean(),
            'enabled' => $schema->boolean(),
            'from_category_id' => $schema->string(),
            'to_category_id' => $schema->string(),
            'memo' => $schema->string(),
        ];
    }
}
