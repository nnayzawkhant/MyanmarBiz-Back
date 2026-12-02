<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    public const DEFAULTS = [
        'rent' => 'Rent',
        'salary' => 'Salary',
        'electricity' => 'Electricity',
        'internet' => 'Internet',
        'transport' => 'Transport',
        'marketing' => 'Marketing',
        'supplies' => 'Supplies',
        'maintenance' => 'Maintenance',
        'other' => 'Other',
    ];

    protected $fillable = ['shop_id', 'name', 'slug'];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'category_id');
    }
}
