<?php

namespace App\Mcp\Tools;

use App\Enums\HouseholdPermission;
use App\Models\Household;
use App\Models\User;
use App\Services\Portability\PortabilityService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('household_data_wipe')]
#[Description('Permanently delete ALL of the household\'s financial data: accounts, transactions, categories, budgets, goals, holdings, scenarios, net worth and plans. It cannot be undone; export a backup first. Only the household owner may do this. Requires confirm=true and confirmation set to the exact text "delete all household financial data"; without them, reports what would be deleted and deletes nothing.')]
#[IsDestructive]
class HouseholdDataWipeTool extends EarmarkTool
{
    public const CONFIRMATION = 'delete all household financial data';

    public function __construct(private PortabilityService $portability) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $this->requirePermission($user, $household, HouseholdPermission::DeleteHousehold);

        if (! $this->confirmed($request) || $request->get('confirmation') !== self::CONFIRMATION) {
            return $this->confirmationRequired(sprintf(
                'This would permanently delete all %d financial record(s) in this household; it cannot be undone. It needs confirm=true and confirmation="%s".',
                array_sum($this->portability->export($household)['manifest']['counts']),
                self::CONFIRMATION,
            ));
        }

        $this->portability->wipe($household);

        return Response::structured(['wiped' => true]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'confirm' => $schema->boolean()->description('Must be true to delete.'),
            'confirmation' => $schema->string()->description('Must be exactly "'.self::CONFIRMATION.'".'),
        ];
    }
}
