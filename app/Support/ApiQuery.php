<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ApiQuery
{
    /**
     * Apply only explicitly allowed search, filter and sort columns.
     *
     * @param  list<string>  $searchable
     * @param  list<string>  $filterable
     * @param  list<string>  $sortable
     */
    public function apply(
        Builder $query,
        Request $request,
        array $searchable = [],
        array $filterable = [],
        array $sortable = [],
    ): Builder {
        $search = $request->query('search');
        if (is_string($search) && $search !== '' && $searchable !== []) {
            $query->where(function (Builder $searchQuery) use ($search, $searchable) {
                foreach ($searchable as $column) {
                    $searchQuery->orWhere($column, 'like', '%'.$search.'%');
                }
            });
        }

        foreach ($filterable as $column) {
            $value = $request->query($column);
            if ($value !== null && $value !== '') {
                $query->where($column, $value);
            }
        }

        $sort = $request->query('sort');
        if ($sort !== null) {
            $descending = str_starts_with($sort, '-');
            $column = ltrim($sort, '-');

            if (! in_array($column, $sortable, true)) {
                throw ValidationException::withMessages([
                    'sort' => ['The selected sort field is not allowed.'],
                ]);
            }

            $query->orderBy($column, $descending ? 'desc' : 'asc');
        }

        return $query;
    }
}
