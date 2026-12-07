<?php

namespace Grafite\QueryCache\Test\Models;

/**
 * A user on the default connection whose roles (and pivot table) live on the
 * "tenant" connection.
 */
class CentralUser extends User
{
    protected $table = 'users';

    public function roles()
    {
        return $this->belongsToMany(TenantRole::class, 'role_user', 'user_id', 'role_id');
    }
}
