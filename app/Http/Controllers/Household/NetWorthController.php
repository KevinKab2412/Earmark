<?php

namespace App\Http\Controllers\Household;

use App\Actions\NetWorth\CreateFinancialPosition;
use App\Actions\NetWorth\RecordValuation;
use App\Actions\NetWorth\SaveHouseholdPlan;
use App\Actions\NetWorth\ToggleValuationArchived;
use App\Actions\NetWorth\UpdateValuation;
use App\Concerns\ResolvesHousehold;
use App\Enums\PositionClassification;
use App\Enums\PositionPurpose;
use App\Http\Controllers\Controller;
use App\Http\Requests\Household\StoreFinancialPositionRequest;
use App\Http\Requests\Household\StoreHouseholdPlanRequest;
use App\Http\Requests\Household\StoreValuationRequest;
use App\Http\Requests\Household\UpdateValuationRequest;
use App\Models\FinancialPosition;
use App\Models\Valuation;
use App\Services\NetWorth\ProjectionService;
use App\Services\NetWorth\SnapshotService;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NetWorthController extends Controller
{
    use ResolvesHousehold;

    public function __construct(
        private SnapshotService $snapshot,
        private ProjectionService $projection,
    ) {}

    public function show(Request $request): Response
    {
        $household = $this->household($request);

        $filters = [
            'owner_user_id' => $request->string('owner_user_id')->toString() ?: null,
            'purpose' => $request->string('purpose')->toString() ?: null,
        ];

        $snapshot = $this->snapshot->forHousehold($household, null, $filters);
        $history = $this->snapshot->history($household, 12, $filters);
        $plan = $household->plans()->with('contributionPhases')->latest()->first();

        $projection = $snapshot['has_positions'] && $plan
            ? $this->projection->project($snapshot['investable_cents'], $plan, (int) now()->year)
            : null;

        $targetGap = $plan
            ? Money::format($plan->target_cents - $snapshot['investable_cents'])
            : null;

        return Inertia::render('household/NetWorth', [
            'snapshot' => $snapshot,
            'plan' => $plan ? [
                'target_cents' => $plan->target_cents,
                'target_year' => $plan->target_year,
                'inflation_bps' => $plan->inflation_bps,
                'return_bps' => $plan->return_bps,
                'windfall_cents' => $plan->windfall_cents,
                'windfall_year' => $plan->windfall_year,
                'phases' => $plan->contributionPhases->map(fn ($phase) => [
                    'start_year' => $phase->start_year,
                    'end_year' => $phase->end_year,
                    'annual_contribution_cents' => $phase->annual_contribution_cents,
                ])->values(),
            ] : null,
            'projection' => $projection,
            'targetGap' => $targetGap,
            'history' => collect($history)->map(fn (array $point): array => [
                'date' => $point['date'],
                'total' => Money::format($point['total_net_worth_cents']),
                'total_cents' => $point['total_net_worth_cents'],
                'investable' => Money::format($point['investable_cents']),
            ])->values(),
            'filters' => $filters,
            'members' => $household->members()->get(['users.id', 'users.name'])
                ->map(fn ($member): array => ['id' => $member->id, 'name' => $member->name]),
            'defaults' => [
                'valued_at' => now()->toDateString(),
                'target_year' => now()->addYears(30)->year,
                'phase_start' => now()->year,
                'phase_end' => now()->addYears(30)->year,
            ],
            'classifications' => collect(PositionClassification::cases())->map(fn ($case) => [
                'value' => $case->value,
                'label' => ucfirst($case->value),
            ]),
            'purposes' => collect(PositionPurpose::cases())->map(fn ($case) => [
                'value' => $case->value,
                'label' => str_replace('_', ' ', $case->value),
            ]),
        ]);
    }

    public function storePosition(StoreFinancialPositionRequest $request, CreateFinancialPosition $action): RedirectResponse
    {
        $action->handle($request->validated(), $request->user(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Financial position added.')]);

        return to_route('household.net-worth.show');
    }

    public function storeValuation(StoreValuationRequest $request, FinancialPosition $position, RecordValuation $action): RedirectResponse
    {
        $action->handle($position, $request->validated(), $request->user(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Valuation recorded.')]);

        return to_route('household.net-worth.show');
    }

    public function updateValuation(UpdateValuationRequest $request, Valuation $valuation, UpdateValuation $action): RedirectResponse
    {
        $action->handle($valuation, $request->validated(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Valuation corrected.')]);

        return back();
    }

    public function archiveValuation(Request $request, Valuation $valuation, ToggleValuationArchived $action): RedirectResponse
    {
        $action->handle($valuation, $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Valuation updated.')]);

        return back();
    }

    public function storePlan(StoreHouseholdPlanRequest $request, SaveHouseholdPlan $action): RedirectResponse
    {
        $action->handle($request->validated(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Household plan saved.')]);

        return to_route('household.net-worth.show');
    }
}
