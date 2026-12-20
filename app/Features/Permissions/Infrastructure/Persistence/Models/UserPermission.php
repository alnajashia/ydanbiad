<?php

namespace App\Features\Permissions\Infrastructure\Persistence\Models;

use Illuminate\Database\Eloquent\Model;

class UserPermission extends Model
{
    // Composite primary key (user_id, permission_code): there is no
    // auto-incrementing id column. Without this, Eloquent asks
    // PostgreSQL to RETURNING "id" on insert and the save fails
    // with a 500 (SQLite silently ignores it, hiding the bug).
    public $incrementing = false;

    protected $fillable = ['user_id', 'permission_code', 'granted'];

    protected function casts(): array
    {
        return ['granted' => 'boolean'];
    }
}
