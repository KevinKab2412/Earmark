<?php

namespace App\Actions\Accounts;

use App\Models\Account;
use App\Models\Household;
use App\Services\Account\AccountService;
use Lorisleiva\Actions\Concerns\AsAction;

class CreateAccount
{
    use AsAction;

    public function __construct(private AccountService $accounts) {}

    /**
     * @param  array<string, mixed>  $data  Input validated by StoreAccountRequest.
     */
    public function handle(array $data, Household $household): Account
    {
        return $this->accounts->create($data, $household);
    }
}
