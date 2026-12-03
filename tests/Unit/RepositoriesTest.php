<?php

declare(strict_types=1);

namespace Priorist\EDM\Test\Unit;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Priorist\EDM\Client\Client;
use Priorist\EDM\Client\Rest\EdmClient;
use Priorist\EDM\OAuth2\Client\Provider\EdmProvider;
use Psr\Http\Message\RequestInterface;

class RepositoriesTest extends TestCase
{
    private const BASE_URL = 'https://edm.test';

    private MockHandler $tokenResponses;
    private MockHandler $apiResponses;
    private array $apiRequests = [];
    private Client $client;


    protected function setUp(): void
    {
        $this->tokenResponses = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], '{"access_token":"app-token","token_type":"Bearer","expires_in":3600}')]);
        $this->apiResponses = new MockHandler();
        $this->apiRequests = [];

        $provider = new EdmProvider(
            ['baseUrl' => EdmClient::getBaseUri(self::BASE_URL), 'clientId' => 'id', 'clientSecret' => 'secret'],
            ['httpClient' => new HttpClient(['handler' => HandlerStack::create($this->tokenResponses)])]
        );
        $restClient = new EdmClient(self::BASE_URL, $provider);
        $stack = HandlerStack::create($this->apiResponses);
        $stack->push(Middleware::history($this->apiRequests));
        $restClient->setHttpClient(new HttpClient(['handler' => $stack, 'base_uri' => EdmClient::getBaseUri(self::BASE_URL)]));

        $this->client = new Client(self::BASE_URL, 'id', 'secret');
        $this->client->setRestClient($restClient);
    }


    public function testFindPublicHasNoDateFilter(): void
    {
        $this->apiResponses->append(self::collection());

        $this->client->event->findPublic(['event_base' => 7]);

        $query = $this->lastQuery();
        $this->assertSame('/api/v1/events/', $this->lastRequest()->getUri()->getPath());
        $this->assertSame(['OFFERED', 'TAKES_PLACE'], $query['status']);
        $this->assertSame('true', $query['is_public']);
        $this->assertSame('7', $query['event_base']);
        $this->assertArrayNotHasKey('first_day__gte', $query);
    }


    public function testFindUpcomingKeepsItsFilters(): void
    {
        $this->apiResponses->append(self::collection());

        $this->client->event->findUpcoming();

        $query = $this->lastQuery();
        $this->assertSame(date('Y-m-d'), $query['first_day__gte']);
        $this->assertSame(['OFFERED', 'TAKES_PLACE'], $query['status']);
        $this->assertSame('true', $query['is_public']);
    }


    public function testFindWithoutDates(): void
    {
        $this->apiResponses->append(self::collection());

        $this->client->event->findWithoutDates();

        $query = $this->lastQuery();
        $this->assertSame('true', $query['first_day__is_null']);
        $this->assertSame('true', $query['is_public']);
        $this->assertArrayNotHasKey('first_day__gte', $query);
    }


    public function testNewRepositoriesUseTheirEndpoints(): void
    {
        $expected = ['staffMember' => 'staff_members', 'context' => 'contexts', 'eventType' => 'event_types', 'interest' => 'interests'];

        foreach ($expected as $name => $endpoint) {
            $this->apiResponses->append(self::collection());
            $this->client->$name->findAll(['page_size' => 250]);

            $this->assertSame("/api/v1/$endpoint/", $this->lastRequest()->getUri()->getPath(), $name);
            $this->assertSame('250', $this->lastQuery()['page_size'], $name);
        }
    }


    public function testInterestsByEventBaseAndEvents(): void
    {
        $this->apiResponses->append(self::collection(), self::collection());

        $this->client->interest->findByEventBase(12);
        $this->assertSame('12', $this->lastQuery()['event_base']);

        $this->client->interest->findByEvents([3, 4]);
        $this->assertSame(['3', '4'], $this->lastQuery()['event__in']);
    }


    public function testEmptyIdListsReturnNothingWithoutRequest(): void
    {
        $interests = $this->client->interest->findByEvents([]);
        $userLists = $this->client->userLists->findByIds([]);

        $this->assertCount(0, $interests);
        $this->assertSame([], iterator_to_array($interests));
        $this->assertCount(0, $userLists);
        $this->assertSame([], $this->apiRequests);
    }


    public function testIdsAndSlugsThatAreNotPathSafeAreNotRequested(): void
    {
        foreach (['../events/71', '..', 'a/b', 'slug?x=1', ''] as $slug) {
            $this->assertNull($this->client->eventBase->findBySlug($slug), $slug);
        }
        $this->assertSame([], $this->apiRequests);

        $this->apiResponses->append(new Response(200, ['Content-Type' => 'application/json'], '{"id": 7}'));
        $this->assertSame(['id' => 7], $this->client->eventBase->findBySlug('agiles-arbeiten_2'));
        $this->assertSame('/api/v1/event_bases/agiles-arbeiten_2/', $this->lastRequest()->getUri()->getPath());
    }


    public function testInterestDelete(): void
    {
        $this->apiResponses->append(new Response(204), new Response(404, [], '{"detail":"Not found."}'));

        $this->assertTrue($this->client->interest->delete(5));
        $this->assertSame('DELETE', $this->lastRequest()->getMethod());
        $this->assertSame('/api/v1/interests/5/', $this->lastRequest()->getUri()->getPath());

        $this->assertFalse($this->client->interest->delete(6));
    }


    public function testWithUserTokenActsForTheUserAndLeavesTheOriginalAlone(): void
    {
        $this->apiResponses->append(self::collection(), self::collection(), new Response(201, ['Content-Type' => 'application/json'], '{"id":1}'));

        $userClient = $this->client->withUserToken('user-token');
        $userClient->interest->findAll();
        $this->client->interest->findAll();
        $userClient->interest->create(['event_base' => 12]);

        $tokens = array_map(fn (array $entry) => $entry['request']->getHeaderLine('Authorization'), $this->apiRequests);
        $this->assertSame(['Bearer user-token', 'Bearer app-token', 'Bearer user-token'], $tokens);
        $this->assertNotSame($this->client->interest, $userClient->interest);
    }


    private function lastRequest(): RequestInterface
    {
        return end($this->apiRequests)['request'];
    }


    private function lastQuery(): array
    {
        // PHP's parse_str keeps only the last value of repeated keys, so collect them by hand
        $query = [];
        foreach (explode('&', $this->lastRequest()->getUri()->getQuery()) as $pair) {
            [$key, $value] = array_map('urldecode', explode('=', $pair, 2) + [1 => '']);
            $query[$key] = array_key_exists($key, $query) ? array_merge((array) $query[$key], [$value]) : $value;
        }

        return $query;
    }


    private static function collection(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], '{"count":0,"next":null,"previous":null,"results":[]}');
    }
}
