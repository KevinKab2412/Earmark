<?php

namespace App\Mcp\Tools;

use App\Models\Household;
use App\Models\User;
use App\Services\Portability\PortabilityService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('backup_read')]
#[Description('summary: how many records of each kind the household holds and the backup schema version. export: the full household backup, the same JSON bundle the web app downloads, as a structured bundle; encode it as JSON to pass it to backup_restore later. The export contains all of the household\'s financial data.')]
#[IsReadOnly]
class BackupReadTool extends EarmarkTool
{
    public function __construct(private PortabilityService $portability) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'summary' => Response::structured([
                'counts' => $this->portability->export($household)['manifest']['counts'],
                'schema_version' => PortabilityService::SCHEMA_VERSION,
            ]),
            'export' => $this->export($household),
            default => $this->unknownAction($request),
        };
    }

    private function export(Household $household): ResponseFactory
    {
        $bundle = $this->portability->export($household, now()->toIso8601String());

        return Response::structured([
            'filename' => 'earmark-backup.json',
            'bundle' => $bundle,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['summary', 'export'])->required(),
        ];
    }
}
