<?php

namespace App\Mcp\Tools;

use App\Actions\Rules\ApplyPayeeRule;
use App\Models\Household;
use App\Models\PayeeRule;
use App\Models\User;
use App\Services\Payee\PayeeRuleService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('payee_rules_apply')]
#[Description('Apply a saved payee rule to every existing matching transaction (bulk: can recategorize, rename, hide or flag many rows). Takes id. Requires confirm=true; without it, reports how many transactions match and changes nothing. Use payee_rules_read preview to see the before/after rows first.')]
#[IsDestructive]
class PayeeRulesApplyTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $rule = $this->findInHousehold(PayeeRule::class, $request->get('id'), $household);

        if (! $this->confirmed($request)) {
            return $this->confirmationRequired(sprintf(
                'This would apply the rule "%s" to %d existing transaction(s).',
                $rule->label(),
                app(PayeeRuleService::class)->matchingTransactions($household, $rule->pattern)->count(),
            ));
        }

        return Response::structured([
            'rule_id' => $rule->id,
            'applied_to' => app(ApplyPayeeRule::class)->handle($rule, $user),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'confirm' => $schema->boolean()->description('Must be true to apply.'),
        ];
    }
}
