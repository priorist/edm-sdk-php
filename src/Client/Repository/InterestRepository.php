<?php

declare(strict_types=1);

namespace Priorist\EDM\Client\Repository;

use Priorist\EDM\Client\Collection;

/**
 * Interests in Events or Event Bases. With a user token (see Client::withUserToken()), EDM returns only
 * that user's interests and creates interests in Event Bases for that user.
 */
class InterestRepository extends AbstractSearchableRepository
{
    /**
     * Interests in the Event Base itself and in any of its Events.
     */
    public function findByEventBase(int $eventBaseId, array $params = []): Collection
    {
        return $this->fetchCollection([
            'event_base' => $eventBaseId,
        ], $params);
    }


    public function findByEvents(array $eventIds, array $params = []): Collection
    {
        // An empty list would drop the filter from the query and return every interest
        if ($eventIds === []) {
            return new Collection();
        }

        return $this->fetchCollection([
            'event__in' => $eventIds,
        ], $params);
    }


    /**
     * @return bool false if the interest does not exist
     */
    public function delete(int $id): bool
    {
        return $this->getClient()->query('DELETE', sprintf('%s/%d', static::getEndpointPath(), $id)) !== null;
    }


    public static function getEndpointPath(): string
    {
        return 'interests';
    }


    protected static function getDefaultOrdering(): string
    {
        return 'created_at';
    }
}
