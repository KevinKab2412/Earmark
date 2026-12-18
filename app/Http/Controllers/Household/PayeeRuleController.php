<?php

namespace App\Http\Controllers\Household;

use App\Actions\Rules\ApplyPayeeRule;
use App\Actions\Rules\CreatePayeeRule;
use App\Actions\Rules\DeletePayeeRule;
use App\Actions\Rules\PreviewPayeeRule;
use App\Actions\Rules\ReorderPayeeRules;
use App\Actions\Rules\UpdatePayeeRule;
use App\Concerns\ResolvesHousehold;
use App\Http\Controllers\Controller;
use App\Http\Requests\Household\PreviewPayeeRuleRequest;
use App\Http\Requests\Household\ReorderPayeeRulesRequest;
use App\Http\Requests\Household\StorePayeeRuleRequest;
use App\Http\Requests\Household\UpdatePayeeRuleRequest;
use App\Models\PayeeRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PayeeRuleController extends Controller
{
    use ResolvesHousehold;

    public function index(Request $request): Response
    {
        $household = $this->household($request);

        $rules = PayeeRule::query()
            ->where('household_id', $household->id)
            ->with('category:id,name')
            ->orderBy('priority')->orderBy('created_at')
            ->get()
            ->map(fn (PayeeRule $rule): array => [
                'id' => $rule->id,
                'name' => $rule->name,
                'label' => $rule->label(),
                'pattern' => $rule->pattern,
                'enabled' => $rule->enabled,
                'category_id' => $rule->category_id,
                'category' => $rule->category?->name,
                'rename_to' => $rule->rename_to,
                'hide_from_reports' => $rule->hide_from_reports,
                'mark_for_review' => $rule->mark_for_review,
                'auto_apply' => $rule->auto_apply,
            ]);

        return Inertia::render('household/Rules', [
            'rules' => $rules,
            'categories' => $household->categories()->where('archived', false)->with('group:id,direction')->orderBy('name')->get(['id', 'name', 'category_group_id']),
        ]);
    }

    public function store(StorePayeeRuleRequest $request, CreatePayeeRule $action): RedirectResponse
    {
        $action->handle($request->validated(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule created.')]);

        return to_route('household.rules.index');
    }

    /**
     * Create a rule and return to the caller's page, so screens like the import
     * review can turn a row into a rule inline without navigating to the Rules page.
     */
    public function storeInline(StorePayeeRuleRequest $request, CreatePayeeRule $action): RedirectResponse
    {
        $action->handle($request->validated(), $this->household($request));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule created.')]);

        return back();
    }

    public function update(UpdatePayeeRuleRequest $request, PayeeRule $payeeRule, UpdatePayeeRule $action): RedirectResponse
    {
        $action->handle($payeeRule, $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule updated.')]);

        return back();
    }

    public function destroy(Request $request, PayeeRule $payeeRule, DeletePayeeRule $action): RedirectResponse
    {
        abort_unless($payeeRule->household_id === $this->household($request)->id, 404);

        $action->handle($payeeRule);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Rule deleted.')]);

        return back();
    }

    public function reorder(ReorderPayeeRulesRequest $request, ReorderPayeeRules $action): RedirectResponse
    {
        $action->handle($this->household($request), $request->validated('ids'));

        return back();
    }

    public function apply(Request $request, PayeeRule $payeeRule, ApplyPayeeRule $action): RedirectResponse
    {
        abort_unless($payeeRule->household_id === $this->household($request)->id, 404);

        $count = $action->handle($payeeRule, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Applied to :count transaction(s).', ['count' => $count])]);

        return back();
    }

    public function preview(PreviewPayeeRuleRequest $request, PreviewPayeeRule $action): JsonResponse
    {
        return response()->json($action->handle($this->household($request), $request->validated()));
    }
}
