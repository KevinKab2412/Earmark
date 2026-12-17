<?php

namespace App\Mcp\Tools;

use App\Models\Account;
use App\Models\Household;
use App\Models\RegisteredAccountEvent;
use App\Models\User;
use App\Services\Canadian\CanadianProgrammeService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('registered_read')]
#[Description('Registered accounts (TFSA, RRSP, FHSA, RESP, taxable investment) for the current year: contributions, estimated or authoritative contribution room, Home Buyers\' Plan balances for RRSPs, and the 20 latest events per account. Amounts are integer cents. Room is an estimate unless a room override event supplies it.')]
#[IsReadOnly]
class RegisteredReadTool extends EarmarkTool
{
    public function __construct(private CanadianProgrammeService $programme) {}

    protected function run(Request $request, User $user, Household $household): Response|ResponseFactory
    {
        $year = (int) now()->year;

        $accounts = $household->accounts()
            ->whereIn('type', CanadianProgrammeService::REGISTERED_TYPES)
            ->where('archived', false)
            ->with('owner:id,name')
            ->orderBy('name')
            ->get()
            ->map(function (Account $account) use ($year): array {
                $room = $this->programme->room($account, CanadianProgrammeService::ESTIMATED_LIMITS[$account->type] ?? 0, $year);

                return [
                    'id' => $account->id,
                    'name' => $account->name,
                    'type' => $account->type,
                    'owner' => $account->owner->name ?? 'Joint',
                    'contributions_cents' => $this->programme->contributions($account, $year),
                    'room' => ['amount_cents' => $room['amount'], 'authoritative' => $room['authoritative'], 'as_of' => $room['as_of']],
                    'hbp' => $account->type === 'rrsp' ? [
                        'withdrawn_cents' => $this->programme->hbpWithdrawn($account),
                        'repaid_cents' => $this->programme->hbpRepaid($account),
                        'outstanding_cents' => $this->programme->hbpOutstanding($account),
                        'required_annual_cents' => $this->programme->hbpRequiredAnnualRepayment($account),
                    ] : null,
                    'events' => RegisteredAccountEvent::query()
                        ->where('account_id', $account->id)
                        ->orderByDesc('occurred_on')
                        ->limit(20)
                        ->get()
                        ->map(fn (RegisteredAccountEvent $event): array => [
                            'id' => $event->id,
                            'type' => $event->type,
                            'amount_cents' => $event->amount,
                            'occurred_on' => $event->occurred_on->toDateString(),
                            'plan_year' => $event->plan_year,
                        ])->all(),
                ];
            })->all();

        return Response::structured(['year' => $year, 'accounts' => $accounts, 'event_types' => RegisteredAccountEvent::TYPES]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [];
    }
}
