<?php

declare(strict_types=1);

namespace Priorist\EDM\Client\Repository;

class EventTypeRepository extends AbstractSearchableRepository
{
    public static function getEndpointPath(): string
    {
        return 'event_types';
    }


    protected static function getDefaultOrdering(): string
    {
        return 'name';
    }
}
