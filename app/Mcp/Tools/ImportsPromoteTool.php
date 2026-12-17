<?php

namespace App\Mcp\Tools;

use App\Actions\Import\PromoteStatementImport;
use App\Models\Household;
use App\Models\StatementUpload;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('imports_promote')]
#[Description('Promote a staged statement upload into the ledger: every pending row marked accept becomes a transaction. Takes id (the upload). Requires confirm=true; without it, reports how many rows would be promoted and changes nothing.')]
class ImportsPromoteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $upload = $this->findInHousehold(StatementUpload::class, $request->get('id'), $household);

        if (! $this->confirmed($request)) {
            $pending = $upload->stagedTransactions()->where('status', 'pending');

            return $this->confirmationRequired(sprintf(
                'This would add %d accepted pending row(s) from %s to the ledger (%d pending row(s) are not accepted).',
                (clone $pending)->where('accept', true)->count(),
                $upload->original_filename,
                (clone $pending)->where('accept', false)->count(),
            ));
        }

        return Response::structured(app(PromoteStatementImport::class)->handle($upload, $user, $household));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'confirm' => $schema->boolean()->description('Must be true to promote.'),
        ];
    }
}
