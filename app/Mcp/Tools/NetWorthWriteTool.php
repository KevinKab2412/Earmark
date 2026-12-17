<?php

namespace App\Mcp\Tools;

use App\Actions\NetWorth\CreateFinancialPosition;
use App\Actions\NetWorth\RecordValuation;
use App\Actions\NetWorth\SaveHouseholdPlan;
use App\Actions\NetWorth\ToggleValuationArchived;
use App\Actions\NetWorth\UpdateValuation;
use App\Http\Requests\Household\StoreFinancialPositionRequest;
use App\Http\Requests\Household\StoreHouseholdPlanRequest;
use App\Http\Requests\Household\StoreValuationRequest;
use App\Http\Requests\Household\UpdateValuationRequest;
use App\Models\FinancialPosition;
use App\Models\Household;
use App\Models\User;
use App\Models\Valuation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('net_worth_write')]
#[Description('Maintain net worth records (amounts in integer cents). add_position: name, classification, purpose, amount, valued_at (Y-m-d), optional owner_user_id; creates the position with its first valuation. add_valuation: id (position), amount, valued_at. update_valuation: id (valuation), amount, valued_at. toggle_valuation_archived: id (valuation); archives it, or restores it if archived. save_plan: target_cents, target_year, inflation_bps, return_bps, optional windfall_cents and windfall_year, and phases [{start_year, end_year, annual_contribution_cents}], which replace the plan\'s existing phases.')]
class NetWorthWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'add_position' => $this->position(app(CreateFinancialPosition::class)->handle(
                $this->validated(StoreFinancialPositionRequest::class, $this->formInput($request), $user),
                $user,
                $household,
            )),
            'add_valuation' => $this->addValuation($request, $user, $household),
            'update_valuation' => $this->updateValuation($request, $user, $household),
            'toggle_valuation_archived' => $this->valuation(app(ToggleValuationArchived::class)->handle($this->findValuation($request, $household), $household)),
            'save_plan' => $this->savePlan($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function addValuation(Request $request, User $user, Household $household): ResponseFactory
    {
        $position = $this->findInHousehold(FinancialPosition::class, $request->get('id'), $household);
        $data = $this->validated(StoreValuationRequest::class, $this->formInput($request), $user, ['position' => $position]);

        return $this->valuation(app(RecordValuation::class)->handle($position, $data, $user, $household));
    }

    private function updateValuation(Request $request, User $user, Household $household): ResponseFactory
    {
        $valuation = $this->findValuation($request, $household);
        $data = $this->validated(UpdateValuationRequest::class, $this->formInput($request), $user, ['valuation' => $valuation], 'PATCH');

        return $this->valuation(app(UpdateValuation::class)->handle($valuation, $data, $household));
    }

    private function savePlan(Request $request, User $user, Household $household): ResponseFactory
    {
        $plan = app(SaveHouseholdPlan::class)->handle(
            $this->validated(StoreHouseholdPlanRequest::class, $this->formInput($request), $user),
            $household,
        );

        return Response::structured(['plan' => [
            'id' => $plan->id,
            'target_cents' => $plan->target_cents,
            'target_year' => $plan->target_year,
            'phases' => $plan->contributionPhases()->count(),
        ]]);
    }

    /**
     * Valuations belong to the household through their financial position.
     */
    private function findValuation(Request $request, Household $household): Valuation
    {
        $id = $request->get('id');

        if (! is_string($id) && ! is_int($id)) {
            throw (new ModelNotFoundException)->setModel(Valuation::class);
        }

        return Valuation::query()
            ->whereKey($id)
            ->whereHas('financialPosition', fn ($query) => $query->where('household_id', $household->id))
            ->firstOrFail();
    }

    private function position(FinancialPosition $position): ResponseFactory
    {
        return Response::structured(['position' => [
            'id' => $position->id,
            'name' => $position->name,
            'classification' => $position->classification->value,
            'purpose' => $position->purpose->value,
        ]]);
    }

    private function valuation(Valuation $valuation): ResponseFactory
    {
        $valuation->refresh();

        return Response::structured(['valuation' => [
            'id' => $valuation->id,
            'financial_position_id' => $valuation->financial_position_id,
            'amount_cents' => $valuation->amount,
            'valued_at' => $valuation->valued_at->toDateString(),
            'archived' => $valuation->archived,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['add_position', 'add_valuation', 'update_valuation', 'toggle_valuation_archived', 'save_plan'])->required(),
            'id' => $schema->string()->description('Position id for add_valuation; valuation id for update_valuation and toggle_valuation_archived.'),
            'name' => $schema->string(),
            'classification' => $schema->string()->enum(['asset', 'liability']),
            'purpose' => $schema->string(),
            'owner_user_id' => $schema->integer(),
            'amount' => $schema->integer()->description('Cents.'),
            'valued_at' => $schema->string()->description('Y-m-d'),
            'target_cents' => $schema->integer()->min(0),
            'target_year' => $schema->integer(),
            'inflation_bps' => $schema->integer()->min(0)->max(2000),
            'return_bps' => $schema->integer()->min(0)->max(3000),
            'windfall_cents' => $schema->integer()->min(0),
            'windfall_year' => $schema->integer(),
            'phases' => $schema->array()->items($schema->object([
                'start_year' => $schema->integer()->required(),
                'end_year' => $schema->integer()->required(),
                'annual_contribution_cents' => $schema->integer()->min(0)->required(),
            ])),
        ];
    }
}
