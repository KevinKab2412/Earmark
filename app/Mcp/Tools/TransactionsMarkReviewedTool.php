<?php

namespace App\Mcp\Tools;

use App\Actions\Transactions\MarkTransactionsReviewed;
use App\Http\Requests\Household\BulkReviewRequest;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;

#[Name('transactions_mark_reviewed')]
#[Description('Bulk-set the reviewed flag on many transactions at once. Takes ids and reviewed (true or false). Requires confirm=true; without it, reports how many transactions would change and changes nothing.')]
#[IsIdempotent]
class TransactionsMarkReviewedTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $data = $this->validated(BulkReviewRequest::class, $this->formInput($request), $user);

        if (! $this->confirmed($request)) {
            return $this->confirmationRequired(sprintf(
                'This would mark %d transaction(s) as %s.',
                count($data['ids']),
                $data['reviewed'] ? 'reviewed' : 'not reviewed',
            ));
        }

        $count = app(MarkTransactionsReviewed::class)->handle($data['ids'], (bool) $data['reviewed'], $user, $household);

        return Response::structured(['updated' => $count, 'reviewed' => (bool) $data['reviewed']]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ids' => $schema->array()->items($schema->string())->required(),
            'reviewed' => $schema->boolean()->required(),
            'confirm' => $schema->boolean()->description('Must be true to apply the change.'),
        ];
    }
}
