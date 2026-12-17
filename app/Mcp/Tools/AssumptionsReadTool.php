<?php

namespace App\Mcp\Tools;

use App\Models\Assumption;
use App\Models\Household;
use App\Models\User;
use App\Services\Canadian\CanadianAssumptionCatalogue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('assumptions_read')]
#[Description('The Canadian planning assumptions in effect for a year (TFSA/RRSP/FHSA limits, inflation, CPP/OAS maximums): value, unit (cents, bps or count), source, whether it is a household override and whether it is stale. year defaults to the current year.')]
#[IsReadOnly]
class AssumptionsReadTool extends EarmarkTool
{
    public function __construct(private CanadianAssumptionCatalogue $catalogue) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $year = $this->intArgument($request, 'year') ?? (int) now()->year;

        return Response::structured([
            'year' => $year,
            'assumptions' => collect($this->catalogue->all($household, $year))->map(function (array $entry): array {
                /** @var Assumption|null $assumption */
                $assumption = $entry['assumption'];

                return [
                    'key' => $entry['key'],
                    'value' => $assumption?->value,
                    'unit' => $assumption?->unit,
                    'effective_year' => $assumption?->effective_year,
                    'source_url' => $assumption?->source_url,
                    'source_date' => $assumption?->source_date?->toDateString(),
                    'is_override' => $assumption?->isOverride() ?? false,
                    'stale' => $entry['stale'],
                ];
            })->values()->all(),
            'keys' => CanadianAssumptionCatalogue::KEYS,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'year' => $schema->integer()->min(1990)->max(2100),
        ];
    }
}
