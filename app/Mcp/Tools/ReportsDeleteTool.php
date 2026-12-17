<?php

namespace App\Mcp\Tools;

use App\Actions\Reports\DeleteSavedReport;
use App\Models\Household;
use App\Models\SavedReport;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('reports_delete')]
#[Description('Delete a saved report definition by id (the underlying data is untouched). Requires confirm=true; without it, names the report and deletes nothing.')]
#[IsDestructive]
class ReportsDeleteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $report = $this->findInHousehold(SavedReport::class, $request->get('id'), $household);

        if (! $this->confirmed($request)) {
            return $this->confirmationRequired(sprintf('This would delete the saved report "%s".', $report->name));
        }

        app(DeleteSavedReport::class)->handle($report, $household);

        return Response::structured(['deleted' => true, 'id' => $report->id]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->required(),
            'confirm' => $schema->boolean()->description('Must be true to delete.'),
        ];
    }
}
