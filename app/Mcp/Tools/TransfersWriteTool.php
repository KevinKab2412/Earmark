<?php

namespace App\Mcp\Tools;

use App\Actions\Transactions\TransferFunds;
use App\Actions\Transactions\UpdateTransfer;
use App\Http\Requests\Household\StoreTransferRequest;
use App\Http\Requests\Household\UpdateTransferRequest;
use App\Models\Household;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('transfers_write')]
#[Description('Record or edit a transfer between two of the household\'s accounts (a ledger record; no real money moves). create and update take date (Y-m-d), from_account_id, to_account_id, category_id (a transfer category), amount (positive integer cents), and optional goal_id and memo. update also takes id, the outflow leg from transfers_read.')]
class TransfersWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'create' => $this->create($request, $user, $household),
            'update' => $this->update($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function create(Request $request, User $user, Household $household): ResponseFactory
    {
        $legs = app(TransferFunds::class)->handle(
            $this->validated(StoreTransferRequest::class, $this->formInput($request), $user),
            $user,
            $household,
        );

        return Response::structured(['transfer' => collect($legs)->map(fn (Transaction $leg): array => [
            'id' => $leg->id,
            'account_id' => $leg->account_id,
            'amount_cents' => $leg->amount,
            'transfer_pair_id' => $leg->transfer_pair_id,
        ])->values()->all()]);
    }

    private function update(Request $request, User $user, Household $household): ResponseFactory
    {
        $outflow = $this->findInHousehold(Transaction::class, $request->get('id'), $household);
        $data = $this->validated(UpdateTransferRequest::class, $this->formInput($request), $user, ['transaction' => $outflow], 'PATCH');

        app(UpdateTransfer::class)->handle($outflow, $data, $user);

        return Response::structured(['transfer' => $household->transactions()
            ->where('transfer_pair_id', $outflow->refresh()->transfer_pair_id)
            ->get()
            ->map(fn (Transaction $leg): array => [
                'id' => $leg->id,
                'account_id' => $leg->account_id,
                'amount_cents' => $leg->amount,
                'date' => $leg->date->toDateString(),
            ])->all()]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update'])->required(),
            'id' => $schema->string()->description('update: the transfer\'s outflow transaction id.'),
            'date' => $schema->string()->description('Y-m-d'),
            'from_account_id' => $schema->string(),
            'to_account_id' => $schema->string(),
            'category_id' => $schema->string(),
            'goal_id' => $schema->string(),
            'amount' => $schema->integer()->min(1)->description('Positive cents.'),
            'memo' => $schema->string(),
        ];
    }
}
