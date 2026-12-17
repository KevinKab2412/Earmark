<?php

namespace App\Mcp\Tools;

use App\Enums\PositionClassification;
use App\Enums\PositionPurpose;
use App\Models\ContributionPhase;
use App\Models\FinancialPosition;
use App\Models\Household;
use App\Models\User;
use App\Models\Valuation;
use App\Services\NetWorth\ProjectionService;
use App\Services\NetWorth\SnapshotService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('net_worth_read')]
#[Description('snapshot: current net worth (total, investable, home equity) with each position\'s latest valuation, 12 months of history, the household plan and its projection; optional owner_user_id and purpose filters. positions: every financial position with all its valuations (ids for net_worth_write). Amounts are integer cents.')]
#[IsReadOnly]
class NetWorthReadTool extends EarmarkTool
{
    public function __construct(
        private SnapshotService $snapshot,
        private ProjectionService $projection,
    ) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'snapshot' => $this->snapshot($request, $household),
            'positions' => Response::structured(['positions' => $household->financialPositions()
                ->with(['valuations' => fn ($query) => $query->orderByDesc('valued_at')])
                ->orderBy('name')
                ->get()
                ->map(fn (FinancialPosition $position): array => [
                    'id' => $position->id,
                    'name' => $position->name,
                    'classification' => $position->classification->value,
                    'purpose' => $position->purpose->value,
                    'owner_user_id' => $position->owner_user_id,
                    'archived' => $position->archived,
                    'valuations' => $position->valuations->map(fn (Valuation $valuation): array => [
                        'id' => $valuation->id,
                        'amount_cents' => $valuation->amount,
                        'valued_at' => $valuation->valued_at->toDateString(),
                        'archived' => $valuation->archived,
                    ])->values()->all(),
                ])->all()]),
            default => $this->unknownAction($request),
        };
    }

    private function snapshot(Request $request, Household $household): ResponseFactory
    {
        $owner = $request->get('owner_user_id');
        $filters = [
            'owner_user_id' => is_int($owner) || (is_string($owner) && $owner !== '') ? (string) $owner : null,
            'purpose' => $this->stringArgument($request, 'purpose'),
        ];
        $snapshot = $this->snapshot->forHousehold($household, null, $filters);
        $plan = $household->plans()->with('contributionPhases')->latest()->first();

        return Response::structured([
            'snapshot' => $snapshot,
            'history' => $this->snapshot->history($household, 12, $filters),
            'plan' => $plan ? [
                'target_cents' => $plan->target_cents,
                'target_year' => $plan->target_year,
                'inflation_bps' => $plan->inflation_bps,
                'return_bps' => $plan->return_bps,
                'windfall_cents' => $plan->windfall_cents,
                'windfall_year' => $plan->windfall_year,
                'phases' => $plan->contributionPhases->map(fn (ContributionPhase $phase): array => [
                    'start_year' => $phase->start_year,
                    'end_year' => $phase->end_year,
                    'annual_contribution_cents' => $phase->annual_contribution_cents,
                ])->values()->all(),
            ] : null,
            'projection' => $snapshot['has_positions'] && $plan
                ? $this->projection->project($snapshot['investable_cents'], $plan, (int) now()->year)
                : null,
            'classifications' => array_map(fn (PositionClassification $case): string => $case->value, PositionClassification::cases()),
            'purposes' => array_map(fn (PositionPurpose $case): string => $case->value, PositionPurpose::cases()),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['snapshot', 'positions'])->required(),
            'owner_user_id' => $schema->integer()->description('snapshot: only this member\'s positions.'),
            'purpose' => $schema->string()->enum(array_map(fn (PositionPurpose $case): string => $case->value, PositionPurpose::cases())),
        ];
    }
}
