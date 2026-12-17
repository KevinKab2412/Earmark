<?php

namespace App\Mcp\Tools;

use App\Actions\Scenarios\CreateScenario;
use App\Http\Requests\Household\StoreScenarioRequest;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('scenarios_write')]
#[Description('Save a what-if scenario: name, base_year, horizon_years, starting_investable_cents, annual_contribution_cents, contribution_years, return_bps, inflation_bps, and optional windfall_cents/windfall_year, drawdown_start_year/drawdown_annual_cents, downsizing_year/downsizing_proceeds_cents and notes. Scenarios are immutable; save a new one to change assumptions.')]
class ScenariosWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $scenario = app(CreateScenario::class)->handle(
            $this->validated(StoreScenarioRequest::class, $this->formInput($request), $user),
            $user,
            $household,
        );

        return Response::structured(['scenario' => [
            'id' => $scenario->id,
            'name' => $scenario->name,
            'assumptions' => $scenario->assumptions_snapshot,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'base_year' => $schema->integer()->min(2000)->max(2100)->required(),
            'horizon_years' => $schema->integer()->min(1)->max(80)->required(),
            'starting_investable_cents' => $schema->integer()->min(0)->required(),
            'annual_contribution_cents' => $schema->integer()->min(0)->required(),
            'contribution_years' => $schema->integer()->min(0)->max(80)->required(),
            'return_bps' => $schema->integer()->min(0)->max(30000)->required(),
            'inflation_bps' => $schema->integer()->min(0)->max(30000)->required(),
            'windfall_cents' => $schema->integer()->min(0),
            'windfall_year' => $schema->integer(),
            'drawdown_start_year' => $schema->integer(),
            'drawdown_annual_cents' => $schema->integer()->min(0),
            'downsizing_year' => $schema->integer(),
            'downsizing_proceeds_cents' => $schema->integer()->min(0),
            'notes' => $schema->string(),
        ];
    }
}
