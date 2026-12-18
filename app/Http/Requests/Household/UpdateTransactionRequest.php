<?php

namespace App\Http\Requests\Household;

use App\Http\Requests\Household\Concerns\AuthorizesHousehold;
use App\Models\Category;
use App\Models\Goal;
use App\Models\Transaction;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateTransactionRequest extends FormRequest
{
    use AuthorizesHousehold;

    public function authorize(): bool
    {
        $transaction = $this->route('transaction');

        return $transaction instanceof Transaction
            && ($this->user()?->can('view', $this->household()) ?? false)
            && $transaction->household_id === $this->household()->id
            && $transaction->transfer_pair_id === null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $householdId = $this->household()->id;

        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'account_id' => ['required', 'string', Rule::exists('accounts', 'id')->where('household_id', $householdId)],
            'payee' => ['required', 'string', 'max:255'],
            'category_id' => ['nullable', 'string', Rule::exists('categories', 'id')->where('household_id', $householdId)],
            'goal_id' => ['nullable', 'string', Rule::exists('goals', 'id')->where('household_id', $householdId)->where('type', 'save_up')],
            'amount' => ['required', 'integer'],
            'memo' => ['nullable', 'string', 'max:255'],
            'cleared' => ['required', 'boolean'],
            'reviewed' => ['required', 'boolean'],
        ];
    }

    /** @return array<int, \Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $goalId = $this->input('goal_id');

            if (empty($goalId) || $validator->errors()->hasAny(['goal_id', 'category_id', 'account_id', 'amount'])) {
                return;
            }

            $transaction = $this->route('transaction');
            $category = Category::query()->with('group')->whereKey($this->input('category_id'))->first();

            if ($transaction instanceof Transaction && $transaction->is_split) {
                $validator->errors()->add('goal_id', __('Split transactions cannot be linked to a savings goal.'));

                return;
            }

            if ($this->integer('amount') <= 0 || $category?->direction !== 'transfer') {
                $validator->errors()->add('goal_id', __('Only positive transfer inflows can count toward a savings goal.'));

                return;
            }

            $goal = Goal::query()->where('household_id', $this->household()->id)->whereKey($goalId)->first();

            if ($goal?->linked_account_id !== null && $goal->linked_account_id !== $this->input('account_id')) {
                $validator->errors()->add('goal_id', __('This goal is linked to a different account.'));
            }
        }];
    }
}
