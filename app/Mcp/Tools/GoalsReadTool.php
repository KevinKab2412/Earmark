<?php

namespace App\Mcp\Tools;

use App\Models\Goal;
use App\Models\Household;
use App\Models\User;
use App\Services\Goal\GoalService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('goals_read')]
#[Description('List goals: save_up goals with progress (current, remaining, percent) and pay_down goals with principal and payoff projection. status is active (default; includes achieved) or archived. Amounts are integer cents; apr_bps is basis points.')]
#[IsReadOnly]
class GoalsReadTool extends EarmarkTool
{
    public function __construct(private GoalService $goals) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $archived = $request->get('status') === 'archived';

        return Response::structured(['goals' => Goal::query()
            ->where('household_id', $household->id)
            ->when($archived,
                fn ($query) => $query->where('status', 'archived'),
                fn ($query) => $query->whereIn('status', ['active', 'achieved']))
            ->with(['account:id,name', 'category:id,name', 'position:id,name'])
            ->orderBy('sort_order')->orderBy('created_at')
            ->get()
            ->map(fn (Goal $goal): array => [
                'id' => $goal->id,
                'name' => $goal->name,
                'type' => $goal->type,
                'status' => $goal->status,
                'target_cents' => $goal->target_amount,
                'target_date' => $goal->target_date?->toDateString(),
                'apr_bps' => $goal->apr_bps,
                'required_payment_cents' => $goal->required_payment,
                'linked_account_id' => $goal->linked_account_id,
                'linked_category_id' => $goal->linked_category_id,
                'payment_category_id' => $goal->payment_category_id,
                'linked_position_id' => $goal->linked_position_id,
                'linked_to' => $goal->category->name ?? $goal->account->name ?? $goal->position->name,
                ...($goal->type === 'pay_down'
                    ? ['principal_cents' => $this->goals->principal($goal), 'payoff' => $this->goals->payoff($goal)]
                    : ['progress' => $this->goals->progress($goal)]),
            ])->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()->enum(['active', 'archived']),
        ];
    }
}
