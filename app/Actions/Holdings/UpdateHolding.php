<?php

namespace App\Actions\Holdings;

use App\Models\Holding;
use Lorisleiva\Actions\Concerns\AsAction;

class UpdateHolding
{
    use AsAction;

    /**
     * @param  array<string, mixed>  $data  Validated UpdateHoldingRequest data.
     */
    public function handle(Holding $holding, array $data): Holding
    {
        $holding->update($data);

        return $holding;
    }
}
