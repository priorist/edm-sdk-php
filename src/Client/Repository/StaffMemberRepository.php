<?php

declare(strict_types=1);

namespace Priorist\EDM\Client\Repository;

class StaffMemberRepository extends AbstractSearchableRepository
{
    public static function getEndpointPath(): string
    {
        return 'staff_members';
    }


    protected static function getDefaultOrdering(): string
    {
        return 'last_name';
    }
}
