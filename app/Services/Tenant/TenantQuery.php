<?php

namespace App\Services\Tenant;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use LogicException;

class TenantQuery
{
    public function __construct(private readonly TenantContext $context) {}

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function forCurrentTenant(Builder $query): Builder
    {
        $model = $query->getModel();
        $table = $model->getTable();

        if (! $model->getConnection()->getSchemaBuilder()->hasColumn($table, 'shop_id')) {
            throw new LogicException("The {$table} table is not tenant-owned; it has no shop_id column.");
        }

        return $query->where($model->qualifyColumn('shop_id'), $this->context->currentShopId());
    }
}
