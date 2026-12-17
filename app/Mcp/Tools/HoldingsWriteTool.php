<?php

namespace App\Mcp\Tools;

use App\Actions\Holdings\CreateHolding;
use App\Actions\Holdings\UpdateHolding;
use App\Http\Requests\Household\StoreHoldingRequest;
use App\Http\Requests\Household\UpdateHoldingRequest;
use App\Models\Holding;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('holdings_write')]
#[Description('Add or update an investment holding (a record; nothing is bought or sold). create and update take name, asset_class, cost_basis_cents, market_value_cents and optional symbol, target_allocation_bps (0-10000), account_id, notes; update also takes id.')]
class HoldingsWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'create' => $this->shaped(app(CreateHolding::class)->handle(
                $this->validated(StoreHoldingRequest::class, $this->formInput($request), $user),
                $user,
                $household,
            )),
            'update' => $this->update($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function update(Request $request, User $user, Household $household): ResponseFactory
    {
        $holding = $this->findInHousehold(Holding::class, $request->get('id'), $household);
        $data = $this->validated(UpdateHoldingRequest::class, $this->formInput($request), $user, ['holding' => $holding], 'PATCH');

        return $this->shaped(app(UpdateHolding::class)->handle($holding, $data));
    }

    private function shaped(Holding $holding): ResponseFactory
    {
        $holding->refresh();

        return Response::structured(['holding' => [
            'id' => $holding->id,
            'name' => $holding->name,
            'symbol' => $holding->symbol,
            'asset_class' => $holding->asset_class,
            'cost_basis_cents' => $holding->cost_basis_cents,
            'market_value_cents' => $holding->market_value_cents,
            'target_allocation_bps' => $holding->target_allocation_bps,
            'account_id' => $holding->account_id,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update'])->required(),
            'id' => $schema->string()->description('update: the holding id.'),
            'name' => $schema->string(),
            'symbol' => $schema->string(),
            'asset_class' => $schema->string()->enum(Holding::ASSET_CLASSES),
            'cost_basis_cents' => $schema->integer()->min(0),
            'market_value_cents' => $schema->integer()->min(0),
            'target_allocation_bps' => $schema->integer()->min(0)->max(10000),
            'account_id' => $schema->string(),
            'notes' => $schema->string(),
        ];
    }
}
