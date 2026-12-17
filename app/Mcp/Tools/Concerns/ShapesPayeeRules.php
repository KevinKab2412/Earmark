<?php

namespace App\Mcp\Tools\Concerns;

use App\Models\PayeeRule;

trait ShapesPayeeRules
{
    /**
     * @return array<string, mixed>
     */
    protected function payeeRuleShape(PayeeRule $rule): array
    {
        return [
            'id' => $rule->id,
            'name' => $rule->name,
            'label' => $rule->label(),
            'pattern' => $rule->pattern,
            'enabled' => $rule->enabled,
            'priority' => $rule->priority,
            'category_id' => $rule->category_id,
            'rename_to' => $rule->rename_to,
            'hide_from_reports' => $rule->hide_from_reports,
            'mark_for_review' => $rule->mark_for_review,
            'auto_apply' => $rule->auto_apply,
        ];
    }
}
