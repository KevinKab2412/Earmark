<?php

namespace App\Mcp\Tools;

use App\Models\Holding;
use App\Models\Household;
use App\Models\User;
use App\Services\Investment\InvestmentPortfolioService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('holdings_read')]
#[Description('The household\'s investment holdings with cost basis and market value (integer cents, entered by hand; no live prices), allocation by asset class against targets (basis points), and overall simple return.')]
#[IsReadOnly]
class HoldingsReadTool extends EarmarkTool
{
    public function __construct(private InvestmentPortfolioService $portfolio) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return Response::structured([
            'holdings' => Holding::query()
                ->where('household_id', $household->id)
                ->orderBy('asset_class')->orderBy('name')
                ->get()
                ->map(fn (Holding $holding): array => [
                    'id' => $holding->id,
                    'name' => $holding->name,
                    'symbol' => $holding->symbol,
                    'asset_class' => $holding->asset_class,
                    'cost_basis_cents' => $holding->cost_basis_cents,
                    'market_value_cents' => $holding->market_value_cents,
                    'target_allocation_bps' => $holding->target_allocation_bps,
                    'account_id' => $holding->account_id,
                    'notes' => $holding->notes,
                ])->all(),
            'allocation' => $this->portfolio->allocation($household),
            'performance' => $this->portfolio->performance($household),
            'methodology' => InvestmentPortfolioService::METHODOLOGY,
            'asset_classes' => Holding::ASSET_CLASSES,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
