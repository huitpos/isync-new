<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

use App\Traits\CreatedUpdatedBy;

class PosMachine extends Model
{
    protected $connection = 'mysql';

    use HasFactory;
    use CreatedUpdatedBy;

    protected $guarded = [];

    // CL-090c: a NEW cashier machine (or one changed to cashier) in a branch that already has a cashier taking charges
    // starts with "takes charges" = No, so a branch never has two charge counters by accident. Admin can switch it on
    // the branch Charge Accounts page.
    protected static function booted()
    {
        static::saving(function (PosMachine $m) {
            $becomesCashier = $m->type === 'cashier' && (!$m->exists || $m->isDirty('type'));
            if (!$becomesCashier || $m->isDirty('allow_charge') && $m->exists) return;
            $other = static::where('branch_id', $m->branch_id)->where('type', 'cashier')->where('allow_charge', true)
                ->when($m->exists, fn ($q) => $q->where('id', '!=', $m->id))->exists();
            if ($other) $m->allow_charge = false;
        });
    }

    public function device()
    {
        return $this->hasOne(PosDevice::class);
    }

    public function deviceInfo()
    {
        return $this->hasOne(PosDevice::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
