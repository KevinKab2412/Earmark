<?php

namespace App\Mcp\Tools;

use App\Actions\Holdings\DeleteHolding;
use App\Models\Holding;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('holdings_delete')]
#[Description('Remove an investment holding record by id. Requires confirm=true; without it, names the holding and deletes nothing.')]
#[IsDestructive]
class HoldingsDeleteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $holding = $this->findInHousehold(Holding::class, $request->get('id'), $household);

        if (! $this->confirmed($request)) {
            return $this->confirmationRequired(sprintf('This would delete the holding "%s".', $holding->name));
        }

        app(DeleteHolding::class)->handle($holding, $household);

        return Response::structured(['deleted' => true, 'id' => $holding->id]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'confirm' => $schema->boolean()->description('Must be true to delete.'),
        ];
    }
}
