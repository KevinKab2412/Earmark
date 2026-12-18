<?php

namespace App\Mcp\Tools;

use App\Actions\Scenarios\DeleteScenario;
use App\Models\Household;
use App\Models\Scenario;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('scenarios_delete')]
#[Description('Delete a saved scenario by id. Requires confirm=true; without it, names the scenario and deletes nothing.')]
#[IsDestructive]
class ScenariosDeleteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $scenario = $this->findInHousehold(Scenario::class, $request->get('id'), $household);

        if (! $this->confirmed($request)) {
            return $this->confirmationRequired(sprintf('This would delete the scenario "%s".', $scenario->name));
        }

        app(DeleteScenario::class)->handle($scenario, $household);

        return Response::structured(['deleted' => true, 'id' => $scenario->id]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'confirm' => $schema->boolean()->description('Must be true to delete.'),
        ];
    }
}
