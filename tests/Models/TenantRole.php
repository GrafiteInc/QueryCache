<?php

namespace Grafite\QueryCache\Test\Models;

/**
 * A role stored on the "tenant" connection, for relations that cross
 * connections.
 */
class TenantRole extends Role
{
    protected $connection = 'tenant';

    protected $table = 'roles';
}
