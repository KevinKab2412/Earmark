<?php

namespace App\Mcp\Tools;

use App\Actions\Rules\PreviewPayeeRule;
use App\Http\Requests\Household\PreviewPayeeRuleRequest;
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
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('payee_rules_read')]
#[Description('Read payee rules. list: every rule in priority order. preview: what a draft rule (pattern, optional category_id, rename_to, hide_from_reports, mark_for_review) would change on existing transactions, without saving anything: the total match count and up to 50 before/after rows.')]
#[IsReadOnly]
class PayeeRulesReadTool extends EarmarkTool
{
    use ShapesPayeeRules;

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'list' => Response::structured(['rules' => PayeeRule::query()
                ->where('household_id', $household->id)
                ->orderBy('priority')->orderBy('created_at')
                ->get()
                ->map(fn (PayeeRule $rule): array => $this->payeeRuleShape($rule))
                ->all()]),
            'preview' => Response::structured(app(PreviewPayeeRule::class)->handle(
                $household,
                $this->validated(PreviewPayeeRuleRequest::class, $this->formInput($request), $user),
            )),
            default => $this->unknownAction($request),
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'preview'])->required(),
            'pattern' => $schema->string()->description('preview: text the payee contains.'),
            'category_id' => $schema->string(),
            'rename_to' => $schema->string(),
            'hide_from_reports' => $schema->boolean(),
            'mark_for_review' => $schema->boolean(),
        ];
    }
}
