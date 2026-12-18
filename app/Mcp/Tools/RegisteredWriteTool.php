<?php

namespace App\Mcp\Tools;

use App\Actions\Registered\RecordRegisteredEvent;
use App\Http\Requests\Household\StoreRegisteredEventRequest;
use App\Models\Household;
use App\Models\RegisteredAccountEvent;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('registered_write')]
#[Description('Record a registered-account event: account_id, type (contribution, hbp_withdrawal, hbp_repayment or room_override), amount (integer cents, not negative), occurred_on (Y-m-d), plan_year, optional owner_user_id and notes; room_override also needs as_of (Y-m-d).')]
class RegisteredWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $event = app(RecordRegisteredEvent::class)->handle(
            $this->validated(StoreRegisteredEventRequest::class, $this->formInput($request), $user),
            $user,
            $household,
        );

        return Response::structured(['event' => [
            'id' => $event->id,
            'account_id' => $event->account_id,
            'type' => $event->type,
            'amount_cents' => $event->amount,
            'occurred_on' => $event->occurred_on->toDateString(),
            'plan_year' => $event->plan_year,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'account_id' => $schema->string()->required(),
            'type' => $schema->string()->enum(RegisteredAccountEvent::TYPES)->required(),
            'amount' => $schema->integer()->min(0)->required(),
            'occurred_on' => $schema->string()->required()->description('Y-m-d'),
            'plan_year' => $schema->integer()->min(1990)->max(2100)->required(),
            'as_of' => $schema->string()->description('Y-m-d; required for room_override.'),
            'owner_user_id' => $schema->integer(),
            'notes' => $schema->string(),
        ];
    }
}
