<?php

namespace App\Mcp\Tools;

use App\Actions\Dashboard\UpdateOverviewCards;
use App\Http\Controllers\Household\DashboardController;
use App\Http\Requests\Household\UpdateOverviewCardsRequest;
use App\Models\Household;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('dashboard_write')]
#[Description('Choose which overview cards the household dashboard shows, in order.')]
class DashboardWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $cards = $this->validated(UpdateOverviewCardsRequest::class, $this->formInput($request), $user)['cards'];
        app(UpdateOverviewCards::class)->handle($household, $cards);

        return Response::structured(['cards' => $cards]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'cards' => $schema->array()->items($schema->string()->enum(DashboardController::CARDS))->required(),
        ];
    }
}
