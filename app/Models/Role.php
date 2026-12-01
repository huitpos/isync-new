<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\Permission\Models\Role as SpatieRole;


class Role extends SpatieRole
{
    use HasFactory;

    protected $fillable = ['name', 'guard_name', 'company_id', 'single_login']; // CL-126

    public function company()
    {
        return $this->belongsTo(Company::class);
    }
}
