<?php

declare(strict_types=1);

namespace Priorist\EDM\Test\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Priorist\EDM\Client\Client;
use Priorist\EDM\Client\Repository\CategoryRepository;
use Priorist\EDM\Client\Repository\EventLocationRepository;

class RepositoryLookupTest extends TestCase
{
    public function testRepositoryIsResolvedByName(): void
    {
        $client = new Client('https://edm.test', 'id', 'secret');

        $this->assertInstanceOf(CategoryRepository::class, $client->category);
        $this->assertInstanceOf(EventLocationRepository::class, $client->eventLocation);
        $this->assertSame($client->category, $client->category);
    }


    public function testUnknownRepositoryThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Client('https://edm.test', 'id', 'secret'))->foo;
    }
}
