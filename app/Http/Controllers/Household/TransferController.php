<?php

namespace App\Http\Controllers\Household;

use App\Actions\Transactions\TransferFunds;
use App\Actions\Transactions\UpdateTransfer;
use App\Concerns\ResolvesHousehold;
use App\Http\Controllers\Controller;
use App\Http\Requests\Household\StoreTransferRequest;
use App\Http\Requests\Household\UpdateTransferRequest;
use App\Models\Goal;
use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TransferController extends Controller
{
    use ResolvesHousehold;

    public function index(Request $request): Response
    {
        $household = $this->household($request);

        $outflows = $household->transactions()
            ->with(['account', 'category'])
            ->whereNotNull('transfer_pair_id')
            ->where('amount', '<', 0)
            ->orderBy('date', 'desc')
            ->limit(50)
            ->get();

        $siblings = Transaction::query()
            ->with(['account', 'goal:id,name,linked_account_id'])
            ->where('household_id', $household->id)
            ->whereIn('transfer_pair_id', $outflows->pluck('transfer_pair_id'))
            ->where('amount', '>', 0)
            ->get()
            ->keyBy('transfer_pair_id');

        $transfers = $outflows->map(function (Transaction $out) use ($siblings) {
            $in = $siblings->get($out->transfer_pair_id);

            return [
                'id' => $out->id,
                'date' => $out->date->toDateString(),
                'from' => $out->account?->name,
                'to' => $in?->account?->name ?? '—',
                'from_account_id' => $out->account_id,
                'to_account_id' => $in?->account_id,
                'amount' => abs($out->amount),
                'amount_formatted' => Money::format(abs($out->amount)),
                'category_id' => $out->category_id,
                'category' => $out->category?->name,
                'memo' => $out->memo,
                'goal_id' => $in?->goal_id,
                'goal' => $in?->goal?->name,
            ];
        });

        $linkedGoalIds = $siblings->pluck('goal_id')->filter()->unique();

        return Inertia::render('household/Transfers', [
            'transfers' => $transfers,
            'savingsGoals' => Goal::query()
                ->where('household_id', $household->id)
                ->where('type', 'save_up')
                ->where(fn ($query) => $query->where('status', 'active')->orWhereIn('id', $linkedGoalIds))
                ->with('account:id,name')
                ->orderBy('name')
                ->get(['id', 'name', 'linked_account_id', 'status'])
                ->map(fn (Goal $goal): array => [
                    'id' => $goal->id,
                    'name' => $goal->name,
                    'linked_account_id' => $goal->linked_account_id,
                    'status' => $goal->status,
                ]),
            'accounts' => $household->accounts()->where('archived', false)->orderBy('name')->get(['id', 'name']),
            'categories' => $household->categories()
                ->where('archived', false)
                ->whereHas('group', fn ($query) => $query->where('direction', 'transfer'))
                ->where('kind', 'standard')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->with('group:id,direction')
                ->get(['id', 'name', 'category_group_id']),
            'defaults' => [
                'date' => now()->toDateString(),
                'transfer_category_id' => $household->categories()
                    ->where('archived', false)
                    ->whereHas('group', fn ($query) => $query->where('direction', 'transfer'))
                    ->where('kind', 'standard')
                    ->orderBy('sort_order')
                    ->value('id'),
            ],
        ]);
    }

    public function store(StoreTransferRequest $request, TransferFunds $action): RedirectResponse
    {
        $action->handle($request->validated(), $request->user(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transfer created.')]);

        return to_route('household.transfers.index');
    }

    public function update(UpdateTransferRequest $request, Transaction $transaction, UpdateTransfer $action): RedirectResponse
    {
        $action->handle($transaction, $request->validated(), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transfer updated.')]);

        return to_route('household.transfers.index');
    }

    public function destroy(Request $request, Transaction $transaction): RedirectResponse
    {
        $household = $this->household($request);

        abort_unless($transaction->household_id === $household->id && $transaction->transfer_pair_id, 403);

        $transaction->delete();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Transfer deleted.')]);

        return to_route('household.transfers.index');
    }
}
