<?php

namespace App\Mcp\Tools;

use App\Actions\Assumptions\OverrideAssumption;
use App\Http\Requests\Household\OverrideAssumptionRequest;
use App\Models\Household;
use App\Models\User;
use App\Services\Canadian\CanadianAssumptionCatalogue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('assumptions_write')]
#[Description('Record a household override for a planning assumption: key, value (integer), unit (cents, bps or count), effective_year, and optional source_url, source_date (Y-m-d) and notes. The newest override for a key and year wins.')]
class AssumptionsWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $assumption = app(OverrideAssumption::class)->handle(
            $this->validated(OverrideAssumptionRequest::class, $this->formInput($request), $user),
            $user,
            $household,
        );

        return Response::structured(['assumption' => [
            'id' => $assumption->id,
            'key' => $assumption->key,
            'value' => $assumption->value,
            'unit' => $assumption->unit,
            'effective_year' => $assumption->effective_year,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->enum(CanadianAssumptionCatalogue::KEYS)->required(),
            'value' => $schema->integer()->required(),
            'unit' => $schema->string()->enum(['cents', 'bps', 'count'])->required(),
            'effective_year' => $schema->integer()->min(1990)->max(2100)->required(),
            'source_url' => $schema->string(),
            'source_date' => $schema->string()->description('Y-m-d'),
            'notes' => $schema->string(),
        ];
    }
}
