<?php

declare(strict_types=1);

namespace Priorist\EDM\Test;

use PHPUnit\Framework\Attributes\DataProvider;
use Priorist\EDM\Client\Client;
use Priorist\EDM\Client\Collection;

class ReferenceDataTest extends AbstractTestCase
{
    public static function repositories(): array
    {
        return [['context'], ['eventType'], ['staffMember']];
    }


    #[DataProvider('repositories')]
    public function testList(string $repository)
    {
        $client = new Client(getenv('EDM_URL'), getenv('CLIENT_ID'), getenv('CLIENT_SECRET'));

        $items = $client->$repository->findAll(['page_size' => 5]);

        $this->assertInstanceOf(Collection::class, $items);

        foreach ($items as $item) {
            $this->assertIsInt($item['id']);
        }
    }


    public function testEventsWithoutDatesHaveNoFirstDay()
    {
        $client = new Client(getenv('EDM_URL'), getenv('CLIENT_ID'), getenv('CLIENT_SECRET'));

        $events = $client->event->findWithoutDates(['page_size' => 5]);

        $this->assertInstanceOf(Collection::class, $events);

        foreach ($events as $event) {
            $this->assertIsEvent($event);
            $this->assertNull($event['first_day'] ?? null);
        }
    }


    public function testPublicEventsIncludeAllDates()
    {
        $client = new Client(getenv('EDM_URL'), getenv('CLIENT_ID'), getenv('CLIENT_SECRET'));

        $events = $client->event->findPublic(['page_size' => 5]);

        $this->assertInstanceOf(Collection::class, $events);

        foreach ($events as $event) {
            $this->assertIsEvent($event);
        }
    }
}
