<?php

namespace App\Mcp\Tools;

use App\Models\Household;
use App\Models\Scenario;
use App\Models\User;
use App\Services\NetWorth\ScenarioService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('scenarios_read')]
#[Description('list: saved what-if retirement scenarios with their projected ending balances (nominal and real, integer cents) under conservative, base and optimistic returns. compare: the assumption changes between scenarios a and b (ids).')]
#[IsReadOnly]
class ScenariosReadTool extends EarmarkTool
{
    public function __construct(private ScenarioService $scenarios) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'list' => Response::structured(['scenarios' => Scenario::query()
                ->where('household_id', $household->id)
                ->orderBy('name')
                ->get()
                ->map(function (Scenario $scenario): array {
                    $projection = $this->scenarios->project($scenario);

                    return [
                        'id' => $scenario->id,
                        'name' => $scenario->name,
                        'formula_version' => $projection['formula_version'],
                        'assumptions' => $scenario->assumptions_snapshot,
                        'ending' => $projection['ending'],
                    ];
                })->all()]),
            'compare' => Response::structured([
                'changes' => $this->scenarios->compare(
                    $this->findInHousehold(Scenario::class, $request->get('a'), $household),
                    $this->findInHousehold(Scenario::class, $request->get('b'), $household),
                ),
            ]),
            default => $this->unknownAction($request),
        };
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['list', 'compare'])->required(),
            'a' => $schema->string()->description('compare: first scenario id.'),
            'b' => $schema->string()->description('compare: second scenario id.'),
        ];
    }
}
