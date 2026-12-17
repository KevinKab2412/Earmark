<?php

namespace App\Mcp\Tools;

use App\Http\Requests\Household\RestoreBackupRequest;
use App\Models\Household;
use App\Models\User;
use App\Services\Portability\PortabilityService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('backup_restore')]
#[Description('Restore a household backup. This deletes the household\'s current financial data and replaces it with the backup\'s. backup is the backup JSON as a string (from backup_read export or the web app\'s download). Requires confirm=true; without it, reports what would be deleted and restored and changes nothing.')]
#[IsDestructive]
class BackupRestoreTool extends EarmarkTool
{
    public function __construct(private PortabilityService $portability) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $backup = $request->get('backup');
        $bundle = is_string($backup) ? json_decode($backup, true) : null;

        if (! is_array($bundle)) {
            throw ValidationException::withMessages(['backup' => 'Pass the backup as a JSON string.']);
        }

        $bundle = $this->validated(RestoreBackupRequest::class, ['bundle' => $bundle], $user)['bundle'];

        if (! $this->confirmed($request)) {
            $current = array_sum($this->portability->export($household)['manifest']['counts']);
            $incoming = array_sum(array_map(fn (mixed $rows): int => is_array($rows) ? count($rows) : 0, $bundle['data']));

            return $this->confirmationRequired(sprintf(
                'This would delete the household\'s %d current financial record(s) and restore %d record(s) from the backup.',
                $current,
                $incoming,
            ));
        }

        $counts = $this->portability->restore($household, $bundle, $user);

        return Response::structured(['restored' => array_sum($counts), 'counts' => $counts]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'backup' => $schema->string()->required()->description('The backup bundle as a JSON string.'),
            'confirm' => $schema->boolean()->description('Must be true to restore.'),
        ];
    }
}
