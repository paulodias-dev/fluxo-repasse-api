<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class Tenant extends Model
{
    protected $fillable = ['name', 'slug', 'is_active'];
    protected $hidden = ['store_account_token','store_checkout_until','store_checkout_channel'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
