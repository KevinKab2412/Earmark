<?php

namespace App\Http\Requests\Household;

use App\Http\Requests\Household\Concerns\AuthorizesHousehold;
use App\Models\CategoryGroup;
use App\Models\Goal;
use App\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTransferRequest extends FormRequest
{
    use AuthorizesHousehold;

    public function authorize(): bool
    {
        $transaction = $this->route('transaction');

        return $transaction instanceof Transaction
            && ($this->user()?->can('view', $this->household()) ?? false)
            && $transaction->household_id === $this->household()->id
            && $transaction->transfer_pair_id !== null
            && $transaction->amount < 0;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $householdId = $this->household()->id;
        $transferCategory = Rule::exists('categories', 'id')
            ->where('household_id', $householdId)
            ->where(fn ($query) => $query->whereIn('category_group_id', CategoryGroup::query()->where('direction', 'transfer')->select('id')->toBase()))
            ->where('kind', 'standard');

        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'from_account_id' => ['required', 'string', Rule::exists('accounts', 'id')->where('household_id', $householdId)],
            'to_account_id' => ['required', 'string', 'different:from_account_id', Rule::exists('accounts', 'id')->where('household_id', $householdId)],
            'category_id' => ['required', 'string', $transferCategory],
            'goal_id' => ['nullable', 'string', Rule::exists('goals', 'id')->where('household_id', $householdId)->where('type', 'save_up')],
            'amount' => ['required', 'integer', 'min:1'],
            'memo' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<int, \Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $goalId = $this->input('goal_id');
            $toAccountId = $this->input('to_account_id');

            if (empty($goalId) || $validator->errors()->hasAny(['goal_id', 'to_account_id'])) {
                return;
            }

            $goal = Goal::query()->where('household_id', $this->household()->id)->whereKey($goalId)->first();

            if ($goal?->linked_account_id !== null && $goal->linked_account_id !== $toAccountId) {
                $validator->errors()->add('goal_id', __('This goal is linked to a different account.'));
            }
        }];
    }
}
