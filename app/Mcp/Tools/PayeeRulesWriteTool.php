<?php

namespace App\Mcp\Tools;

use App\Actions\Rules\CreatePayeeRule;
use App\Actions\Rules\ReorderPayeeRules;
use App\Actions\Rules\UpdatePayeeRule;
use App\Http\Requests\Household\ReorderPayeeRulesRequest;
use App\Http\Requests\Household\StorePayeeRuleRequest;
use App\Http\Requests\Household\UpdatePayeeRuleRequest;
use App\Mcp\Tools\Concerns\ShapesPayeeRules;
use App\Models\Household;
use App\Models\PayeeRule;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('payee_rules_write')]
#[Description('Create, update or reorder payee rules. A rule matches payees containing pattern and can set a category, rename the payee, hide it from reports, flag it for review, and apply automatically to new imports. create and update take pattern, enabled, hide_from_reports, mark_for_review, auto_apply and optional name, category_id, rename_to; update also takes id. reorder takes ids in priority order. Creating a rule does not change existing transactions; use payee_rules_apply for that.')]
class PayeeRulesWriteTool extends EarmarkTool
{
    use ShapesPayeeRules;

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'create' => $this->shaped(app(CreatePayeeRule::class)->handle(
                $this->validated(StorePayeeRuleRequest::class, $this->formInput($request), $user),
                $household,
            )),
            'update' => $this->update($request, $user, $household),
            'reorder' => $this->reorder($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function update(Request $request, User $user, Household $household): ResponseFactory
    {
        $rule = $this->findInHousehold(PayeeRule::class, $request->get('id'), $household);
        $data = $this->validated(UpdatePayeeRuleRequest::class, $this->formInput($request), $user, ['payeeRule' => $rule], 'PATCH');

        return $this->shaped(app(UpdatePayeeRule::class)->handle($rule, $data));
    }

    private function reorder(Request $request, User $user, Household $household): ResponseFactory
    {
        $ids = $this->validated(ReorderPayeeRulesRequest::class, $this->formInput($request), $user)['ids'];
        app(ReorderPayeeRules::class)->handle($household, $ids);

        return Response::structured(['reordered' => true, 'ids' => $ids]);
    }

    private function shaped(PayeeRule $rule): ResponseFactory
    {
        return Response::structured(['rule' => $this->payeeRuleShape($rule->refresh())]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update', 'reorder'])->required(),
            'id' => $schema->string()->description('update: the rule id.'),
            'name' => $schema->string(),
            'pattern' => $schema->string(),
            'enabled' => $schema->boolean(),
            'category_id' => $schema->string(),
            'rename_to' => $schema->string(),
            'hide_from_reports' => $schema->boolean(),
            'mark_for_review' => $schema->boolean(),
            'auto_apply' => $schema->boolean(),
            'ids' => $schema->array()->items($schema->string())->description('reorder: rule ids in priority order.'),
        ];
    }
}
