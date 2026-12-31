<?php

namespace App\Models\Setting;

use App\Models\Model;

class Category extends Model
{
    protected $table = 'categories';

    /**
     * Attributes that should be mass-assignable.
     *
     * @var array
     */
    protected $fillable = ['company_id', 'name', 'type', 'color', 'enabled'];

    /**
     * Sortable columns.
     *
     * @var array
     */
    public $sortable = ['name', 'type', 'enabled'];

    public function bills()
    {
        return $this->hasMany('App\Models\Expense\Bill')->whereNull('deleted_at');
    }

    public function invoices()
    {
        return $this->hasMany('App\Models\Income\Invoice')->whereNull('deleted_at');
    }

    public function items()
    {
        return $this->hasMany('App\Models\Common\Item')->whereNull('deleted_at');
    }

    public function payments()
    {
        return $this->hasMany('App\Models\Expense\Payment')->whereNull('deleted_at');
    }

    public function revenues()
    {
        return $this->hasMany('App\Models\Income\Revenue');
    }

    /**
     * Scope to only include categories of a given type.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @param mixed $type
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeType($query, $type)
    {
        return $query->whereIn('type', (array) $type);
    }

    /**
     * Scope transfer category.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeYear($query, $year)
    {
        return $query->whereRaw('YEAR(due_date)= '.$year)-get();
    }
    
    /**
     * Scope transfer category.
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeTransfer($query)
    {
        return $query->where('type', 'other')->pluck('id')->first();
    }
}
