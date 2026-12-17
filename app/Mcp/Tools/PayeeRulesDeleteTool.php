<?php

namespace App\Mcp\Tools;

use App\Actions\Rules\DeletePayeeRule;
use App\Models\Household;
use App\Models\PayeeRule;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('payee_rules_delete')]
#[Description('Delete a payee rule by id. Transactions it already changed stay as they are. Requires confirm=true; without it, names the rule and deletes nothing.')]
#[IsDestructive]
class PayeeRulesDeleteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $rule = $this->findInHousehold(PayeeRule::class, $request->get('id'), $household);

        if (! $this->confirmed($request)) {
            return $this->confirmationRequired(sprintf('This would delete the payee rule "%s".', $rule->label()));
        }

        app(DeletePayeeRule::class)->handle($rule);

        return Response::structured(['deleted' => true, 'id' => $rule->id]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'confirm' => $schema->boolean()->description('Must be true to delete.'),
        ];
    }
}
