<?php

namespace App\Models\Concerns;

use App\Services\FinancialVisibility;

/**
 * Applies to JSON/list/detail/mutation responses, including nested relations.
 * Raw model attributes remain available to internal pricing and stock services.
 */
trait HidesRestrictedFinancialFields
{
    public function getHidden(): array
    {
        $hidden = parent::getHidden();
        foreach ($this->restrictedFinancialFields() as $permission => $columns) {
            if (! FinancialVisibility::can($permission)) {
                array_push($hidden, ...$columns);
            }
        }

        return array_values(array_unique($hidden));
    }

    abstract protected function restrictedFinancialFields(): array;
}
