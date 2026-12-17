<?php

namespace App\Mcp\Tools;

use App\Models\Household;
use App\Models\RecurringSchedule;
use App\Models\User;
use App\Services\Recurring\RecurringCashFlowService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('recurring_read')]
#[Description('List confirmed and paused recurring items (bills, income) ordered by next due date, plus recurring payments Earmark detected in the ledger that are not yet saved. Amounts are integer cents.')]
#[IsReadOnly]
class RecurringReadTool extends EarmarkTool
{
    public function __construct(private RecurringCashFlowService $recurring) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        return Response::structured([
            'schedules' => RecurringSchedule::query()
                ->where('household_id', $household->id)
                ->whereIn('status', ['confirmed', 'paused'])
                ->orderBy('next_due_date')
                ->get()
                ->map(fn (RecurringSchedule $schedule): array => $this->schedule($schedule))
                ->all(),
            'detected_candidates' => $this->recurring->detectCandidates($household),
            'frequencies' => RecurringSchedule::FREQUENCIES,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function schedule(RecurringSchedule $schedule): array
    {
        return [
            'id' => $schedule->id,
            'name' => $schedule->name,
            'amount_cents' => $schedule->amount,
            'frequency' => $schedule->frequency,
            'next_due_date' => $schedule->next_due_date?->toDateString(),
            'status' => $schedule->status,
            'detected' => $schedule->detected,
            'notes' => $schedule->notes,
        ];
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
