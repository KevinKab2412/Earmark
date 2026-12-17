<?php

namespace App\Mcp\Tools;

use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('transfers_read')]
#[Description('List transfers between the household\'s own accounts, newest first. The id is the outflow leg, which transfers_write and transfers_delete take. Also lists the transfer categories a new transfer can use. Amounts are positive integer cents.')]
#[IsReadOnly]
class TransfersReadTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $outflows = $household->transactions()
            ->with(['account:id,name', 'category:id,name'])
            ->whereNotNull('transfer_pair_id')
            ->where('amount', '<', 0)
            ->orderBy('date', 'desc')
            ->limit($this->limit($request))
            ->get();

        $inflows = Transaction::query()
            ->with(['account:id,name', 'goal:id,name'])
            ->where('household_id', $household->id)
            ->whereIn('transfer_pair_id', $outflows->pluck('transfer_pair_id'))
            ->where('amount', '>', 0)
            ->get()
            ->keyBy('transfer_pair_id');

        return Response::structured([
            'transfers' => $outflows->map(function (Transaction $out) use ($inflows): array {
                $in = $inflows->get($out->transfer_pair_id);

                return [
                    'id' => $out->id,
                    'date' => $out->date->toDateString(),
                    'from_account_id' => $out->account_id,
                    'from' => $out->account?->name,
                    'to_account_id' => $in?->account_id,
                    'to' => $in?->account?->name,
                    'amount_cents' => abs($out->amount),
                    'category_id' => $out->category_id,
                    'category' => $out->category?->name,
                    'memo' => $out->memo,
                    'goal_id' => $in?->goal_id,
                    'goal' => $in?->goal?->name,
                ];
            })->values()->all(),
            'transfer_categories' => $household->categories()
                ->where('archived', false)
                ->whereHas('group', fn ($query) => $query->where('direction', 'transfer'))
                ->where('kind', 'standard')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn ($category): array => ['id' => $category->id, 'name' => $category->name])
                ->all(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(200)->description('Default 50.'),
        ];
    }
}
