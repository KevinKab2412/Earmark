<?php

namespace App\Mcp\Tools;

use App\Actions\Goals\DeleteGoal;
use App\Models\Goal;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('goals_delete')]
#[Description('Permanently delete a goal by id (to keep its history, update it with status archived instead). Requires confirm=true; without it, names the goal and deletes nothing.')]
#[IsDestructive]
class GoalsDeleteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $goal = $this->findInHousehold(Goal::class, $request->get('id'), $household);

        if (! $this->confirmed($request)) {
            return $this->confirmationRequired(sprintf('This would permanently delete the goal "%s".', $goal->name));
        }

        app(DeleteGoal::class)->handle($goal, $household);

        return Response::structured(['deleted' => true, 'id' => $goal->id]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'confirm' => $schema->boolean()->description('Must be true to delete.'),
        ];
    }
}
