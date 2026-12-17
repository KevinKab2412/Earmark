<?php

namespace App\Mcp\Tools;

use App\Actions\Reports\ExportReportCsv;
use App\Actions\Reports\SaveReport;
use App\Http\Requests\Household\SaveReportRequest;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('reports_write')]
#[Description('Save a report definition: name, type and filters {from, to (Y-m-d), account_id, category_id} (filters may be empty).')]
class ReportsWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $report = app(SaveReport::class)->handle(
            $this->validated(SaveReportRequest::class, $this->formInput($request), $user),
            $user,
            $household,
        );

        return Response::structured(['saved_report' => [
            'id' => $report->id,
            'name' => $report->name,
            'type' => $report->type,
            'filters' => $report->filters,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
            'type' => $schema->string()->enum(ExportReportCsv::TYPES)->required(),
            'filters' => $schema->object([
                'from' => $schema->string(),
                'to' => $schema->string(),
                'account_id' => $schema->string(),
                'category_id' => $schema->string(),
            ])->required(),
        ];
    }
}
