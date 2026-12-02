<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A bank maintained by FMDQ Admin (see the create_banks_table migration). */
class Bank extends Model
{
    use SerializesLocalDates;

    protected $fillable = ['name', 'code', 'is_active', 'created_by'];

    protected $casts = ['is_active' => 'boolean'];
}
