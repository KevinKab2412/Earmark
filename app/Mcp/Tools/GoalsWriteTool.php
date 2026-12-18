<?php

namespace App\Mcp\Tools;

use App\Actions\Goals\CreateGoal;
use App\Actions\Goals\ReorderGoals;
use App\Actions\Goals\UpdateGoal;
use App\Http\Requests\Household\ReorderGoalsRequest;
use App\Http\Requests\Household\StoreGoalRequest;
use App\Http\Requests\Household\UpdateGoalRequest;
use App\Models\Goal;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('goals_write')]
#[Description('Create, update or reorder goals. create and update take name, type (save_up or pay_down), target_amount (cents) and optional target_date, apr_bps, required_payment, principal, linked_account_id, linked_category_id, payment_category_id, linked_position_id, status (active, achieved or archived), notes; update also takes id. A save_up goal links one category or one account; a pay_down goal links one debt account or liability. Saving a category-linked savings goal turns on that category\'s rollover. reorder takes ids in order. Archive a goal with update status archived.')]
class GoalsWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'create' => $this->shaped(app(CreateGoal::class)->handle(
                $this->validated(StoreGoalRequest::class, $this->formInput($request), $user),
                $user,
                $household,
            )),
            'update' => $this->update($request, $user, $household),
            'reorder' => $this->reorder($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function update(Request $request, User $user, Household $household): ResponseFactory
    {
        $goal = $this->findInHousehold(Goal::class, $request->get('id'), $household);
        $data = $this->validated(UpdateGoalRequest::class, $this->formInput($request), $user, ['goal' => $goal], 'PATCH');

        return $this->shaped(app(UpdateGoal::class)->handle($goal, $data, $user));
    }

    private function reorder(Request $request, User $user, Household $household): ResponseFactory
    {
        $ids = $this->validated(ReorderGoalsRequest::class, $this->formInput($request), $user)['ids'];
        app(ReorderGoals::class)->handle($household, $ids);

        return Response::structured(['reordered' => true, 'ids' => $ids]);
    }

    private function shaped(Goal $goal): ResponseFactory
    {
        $goal->refresh();

        return Response::structured(['goal' => [
            'id' => $goal->id,
            'name' => $goal->name,
            'type' => $goal->type,
            'status' => $goal->status,
            'target_cents' => $goal->target_amount,
            'target_date' => $goal->target_date?->toDateString(),
            'linked_account_id' => $goal->linked_account_id,
            'linked_category_id' => $goal->linked_category_id,
            'linked_position_id' => $goal->linked_position_id,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update', 'reorder'])->required(),
            'id' => $schema->string()->description('update: the goal id.'),
            'name' => $schema->string(),
            'type' => $schema->string()->enum(Goal::TYPES),
            'target_amount' => $schema->integer()->min(0)->description('Cents.'),
            'target_date' => $schema->string()->description('Y-m-d'),
            'apr_bps' => $schema->integer()->min(0),
            'required_payment' => $schema->integer()->min(0)->description('Cents.'),
            'principal' => $schema->integer()->description('Cents.'),
            'linked_account_id' => $schema->string(),
            'linked_category_id' => $schema->string(),
            'payment_category_id' => $schema->string(),
            'linked_position_id' => $schema->string(),
            'status' => $schema->string()->enum(['active', 'achieved', 'archived']),
            'notes' => $schema->string(),
            'ids' => $schema->array()->items($schema->string())->description('reorder: goal ids in order.'),
        ];
    }
}
