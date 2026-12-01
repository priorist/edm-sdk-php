<?php

declare(strict_types=1);

namespace Priorist\EDM\Client\Repository;

class ContextRepository extends AbstractSearchableRepository
{
    public static function getEndpointPath(): string
    {
        return 'contexts';
    }


    protected static function getDefaultOrdering(): string
    {
        return 'name';
    }
}
