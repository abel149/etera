<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InsuranceCostOverride extends Model
{
    protected $fillable = [
        'proforma_id',
        'amount',
        'reason',
        'set_by',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function proforma()
    {
        return $this->belongsTo(Proforma::class);
    }

    public function setBy()
    {
        return $this->belongsTo(User::class, 'set_by');
    }
}
