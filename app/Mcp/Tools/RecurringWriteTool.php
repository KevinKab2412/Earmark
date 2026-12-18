<?php

namespace App\Mcp\Tools;

use App\Actions\Recurring\SaveRecurringSchedule;
use App\Actions\Recurring\UpdateRecurringSchedule;
use App\Http\Requests\Household\StoreRecurringScheduleRequest;
use App\Http\Requests\Household\UpdateRecurringScheduleRequest;
use App\Models\Household;
use App\Models\RecurringSchedule;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('recurring_write')]
#[Description('Save or update a recurring item. create: name, amount (integer cents, negative for a bill), frequency, optional next_due_date (Y-m-d), status (confirmed, paused or dismissed), detected, notes. update: id plus name, amount, frequency, status and optional next_due_date and notes. Dismissing (status dismissed) hides an item; there is no delete.')]
class RecurringWriteTool extends EarmarkTool
{
    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return match ($this->action($request)) {
            'create' => $this->shaped(app(SaveRecurringSchedule::class)->handle(
                $this->validated(StoreRecurringScheduleRequest::class, $this->formInput($request), $user),
                $user,
                $household,
            )),
            'update' => $this->update($request, $user, $household),
            default => $this->unknownAction($request),
        };
    }

    private function update(Request $request, User $user, Household $household): ResponseFactory
    {
        $schedule = $this->findInHousehold(RecurringSchedule::class, $request->get('id'), $household);
        $data = $this->validated(UpdateRecurringScheduleRequest::class, $this->formInput($request), $user, ['recurringSchedule' => $schedule], 'PATCH');

        return $this->shaped(app(UpdateRecurringSchedule::class)->handle($schedule, $data));
    }

    private function shaped(RecurringSchedule $schedule): ResponseFactory
    {
        $schedule->refresh();

        return Response::structured(['schedule' => [
            'id' => $schedule->id,
            'name' => $schedule->name,
            'amount_cents' => $schedule->amount,
            'frequency' => $schedule->frequency,
            'next_due_date' => $schedule->next_due_date?->toDateString(),
            'status' => $schedule->status,
            'notes' => $schedule->notes,
        ]]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(['create', 'update'])->required(),
            'id' => $schema->string()->description('update: the schedule id.'),
            'name' => $schema->string(),
            'amount' => $schema->integer()->description('Cents; negative for money out.'),
            'frequency' => $schema->string()->enum(RecurringSchedule::FREQUENCIES),
            'next_due_date' => $schema->string()->description('Y-m-d'),
            'status' => $schema->string()->enum(['confirmed', 'paused', 'dismissed']),
            'detected' => $schema->boolean(),
            'notes' => $schema->string(),
        ];
    }
}
