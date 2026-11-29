<?php

namespace App\Http\Requests\Household;

use App\Http\Requests\Household\Concerns\AuthorizesHousehold;
use App\Models\Account;
use App\Models\CategoryGroup;
use App\Models\Goal;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateGoalRequest extends FormRequest
{
    use AuthorizesHousehold;

    public function authorize(): bool
    {
        $goal = $this->route('goal');

        return $goal instanceof Goal
            && ($this->user()?->can('view', $this->household()) ?? false)
            && $goal->household_id === $this->household()->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $householdId = $this->household()->id;

        return [
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(Goal::TYPES)],
            'target_amount' => ['required', 'integer', 'min:0'],
            'target_date' => ['nullable', 'date_format:Y-m-d'],
            'apr_bps' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'required_payment' => ['nullable', 'integer', 'min:0'],
            'principal' => ['nullable', 'integer'],
            'linked_account_id' => ['nullable', 'string', Rule::exists('accounts', 'id')->where('household_id', $householdId)->whereIn('type', $this->input('type') === 'save_up' ? Account::SAVINGS_GOAL_TYPES : ['credit_card', 'mortgage', 'loan'])],
            'linked_category_id' => ['nullable', 'string', Rule::exists('categories', 'id')->where('household_id', $householdId)->where('kind', 'standard')->where(fn ($query) => $query->whereIn('category_group_id', CategoryGroup::query()->where('direction', 'expense')->select('id')->toBase()))],
            'payment_category_id' => ['nullable', 'string', Rule::exists('categories', 'id')->where('household_id', $householdId)->where('kind', 'standard')->where(fn ($query) => $query->whereIn('category_group_id', CategoryGroup::query()->whereIn('direction', ['expense', 'transfer'])->select('id')->toBase()))],
            'linked_position_id' => ['nullable', 'string', Rule::exists('financial_positions', 'id')->where('household_id', $householdId)->where('classification', 'liability')],
            'status' => ['nullable', Rule::in(['active', 'achieved', 'archived'])],
            'notes' => ['nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<int, \Closure> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $type = $this->input('type');
            $categoryId = $this->input('linked_category_id');
            $accountId = $this->input('linked_account_id');
            $positionId = $this->input('linked_position_id');

            if ($type === 'save_up' && empty($categoryId) && empty($accountId)) {
                $validator->errors()->add('linked_category_id', __('Choose a category or account for this savings goal.'));
            }

            if ($type === 'pay_down' && empty($accountId) && empty($positionId)) {
                $validator->errors()->add('linked_position_id', __('Choose the debt account or liability this goal will track.'));
            }

            if ($type === 'pay_down' && ! empty($accountId) && ! empty($positionId)) {
                $validator->errors()->add('linked_position_id', __('Link one debt balance only.'));
            }

            if ($type === 'save_up' && ! empty($categoryId) && ! empty($accountId)) {
                $validator->errors()->add('linked_account_id', __('Link one savings source only.'));
            }

            if ($type === 'save_up' && ! empty($positionId)) {
                $validator->errors()->add('linked_position_id', __('Savings goals track one category or account.'));
            }

            if ($type === 'save_up' && ! $validator->errors()->has('target_amount') && $this->integer('target_amount') <= 0) {
                $validator->errors()->add('target_amount', __('Enter a target amount greater than zero.'));
            }

            $status = $this->input('status', 'active');
            $goal = $this->route('goal');
            $exceptGoalId = $goal instanceof Goal ? $goal->id : null;

            if ($type === 'save_up' && $status === 'active' && is_string($categoryId) && $categoryId !== '' && empty($accountId)) {
                if (Goal::anotherActiveSavingsGoalExists($this->household()->id, $categoryId, $exceptGoalId)) {
                    $validator->errors()->add('linked_category_id', __('This category already has an active savings goal.'));
                }
            }

            if ($type === 'save_up' && $status === 'active' && is_string($accountId) && $accountId !== '' && empty($categoryId) && ! $validator->errors()->has('linked_account_id')) {
                if (Goal::anotherActiveSavingsGoalExistsForAccount($this->household()->id, $accountId, $exceptGoalId)) {
                    $validator->errors()->add('linked_account_id', __('This account already has an active savings goal.'));
                }
            }
        }];
    }
}
