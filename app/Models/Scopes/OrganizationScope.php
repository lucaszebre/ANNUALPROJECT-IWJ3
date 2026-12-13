<?php

namespace App\Models\Scopes;

use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Limits every query to the current organisation. A web request without one (visitor, or
 * signed-in user who has not picked one) sees nothing: a public page that lists several
 * organisations' data (the catalogue) removes this scope explicitly. Queued jobs set the
 * organisation with the InOrganization job middleware. Only console commands and seeders run
 * unfiltered.
 *
 * @implements Scope<Model>
 */
class OrganizationScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $organization = app(CurrentOrganization::class);

        if ($organization->id() !== null) {
            $builder->where($model->qualifyColumn('organization_id'), $organization->id());
        } elseif ($organization->isLocked()) {
            $builder->whereRaw('1 = 0');
        }
    }
}
