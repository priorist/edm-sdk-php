<?php

declare(strict_types=1);

namespace Priorist\EDM\Test\Unit;

use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Token\AccessToken;
use PHPUnit\Framework\TestCase;
use Priorist\EDM\Client\Rest\ClientException;
use Priorist\EDM\Client\Rest\EdmClient;
use Priorist\EDM\OAuth2\Client\Provider\EdmProvider;

class TokenHandlingTest extends TestCase
{
    private const BASE_URL = 'https://edm.test';
    private const CACHE_KEY = 'edm_sdk_token_test';

    private MockHandler $tokenResponses;
    private MockHandler $apiResponses;
    private array $apiRequests = [];


    protected function setUp(): void
    {
        $this->tokenResponses = new MockHandler();
        $this->apiResponses = new MockHandler();
        $this->apiRequests = [];
    }


    public function testTokenIsFetchedOncePerInstanceWithoutCache(): void
    {
        $this->tokenResponses->append(self::tokenResponse('t1'));
        $this->apiResponses->append(self::ok(), self::ok());

        $client = $this->createClient();
        $client->fetch('categories');
        $client->fetch('categories');

        $this->assertSame(['Bearer t1', 'Bearer t1'], $this->sentTokens());
    }


    public function testCachedTokenIsSharedAcrossInstances(): void
    {
        $cache = new ArrayCache();
        $this->tokenResponses->append(self::tokenResponse('t1', 3600));
        $this->apiResponses->append(self::ok(), self::ok());

        $this->createClient($cache)->fetch('categories');
        $this->createClient($cache)->fetch('categories');

        $this->assertSame(['Bearer t1', 'Bearer t1'], $this->sentTokens());
        $this->assertCount(0, $this->tokenResponses);
        $this->assertEqualsWithDelta(3600 - 30, $cache->ttls[self::CACHE_KEY], 2);
    }


    public function testExpiredCachedTokenIsReplaced(): void
    {
        $cache = new ArrayCache();
        $cache->set(self::CACHE_KEY, ['access_token' => 'old', 'expires' => time() - 10]);
        $this->tokenResponses->append(self::tokenResponse('t2'));
        $this->apiResponses->append(self::ok());

        $this->createClient($cache)->fetch('categories');

        $this->assertSame(['Bearer t2'], $this->sentTokens());
        $this->assertSame('t2', $cache->values[self::CACHE_KEY]['access_token']);
    }


    public function testUnauthorizedResponseRetriesOnceWithFreshToken(): void
    {
        $cache = new ArrayCache();
        $cache->set(self::CACHE_KEY, ['access_token' => 'revoked', 'expires' => time() + 3600]);
        $this->tokenResponses->append(self::tokenResponse('t2'));
        $this->apiResponses->append(self::unauthorized(), self::ok());

        $result = $this->createClient($cache)->fetch('categories');

        $this->assertSame(['id' => 1], $result);
        $this->assertSame(['Bearer revoked', 'Bearer t2'], $this->sentTokens());
        $this->assertSame('t2', $cache->values[self::CACHE_KEY]['access_token']);
    }


    public function testSecondUnauthorizedResponseIsThrown(): void
    {
        $this->tokenResponses->append(self::tokenResponse('t1'), self::tokenResponse('t2'));
        $this->apiResponses->append(self::unauthorized(), self::unauthorized());

        $this->expectException(ClientException::class);
        $this->expectExceptionCode(401);

        $this->createClient()->fetch('categories');
    }


    public function testTokenSetFromOutsideIsNotRenewed(): void
    {
        $this->apiResponses->append(self::unauthorized());

        $client = $this->createClient();
        $client->setAccessToken(new AccessToken(['access_token' => 'user-token']));

        try {
            $client->fetch('categories');
            $this->fail('Expected ClientException');
        } catch (ClientException $e) {
            $this->assertSame(401, $e->getCode());
        }

        $this->assertSame(['Bearer user-token'], $this->sentTokens());
    }


    private function createClient(ArrayCache|null $cache = null): EdmClient
    {
        $provider = new EdmProvider(
            ['baseUrl' => EdmClient::getBaseUri(self::BASE_URL), 'clientId' => 'id', 'clientSecret' => 'secret'],
            ['httpClient' => new HttpClient(['handler' => HandlerStack::create($this->tokenResponses)])]
        );

        $client = new EdmClient(self::BASE_URL, $provider, [], $cache, self::CACHE_KEY);

        $stack = HandlerStack::create($this->apiResponses);
        $stack->push(Middleware::history($this->apiRequests));
        $client->setHttpClient(new HttpClient(['handler' => $stack, 'base_uri' => EdmClient::getBaseUri(self::BASE_URL)]));

        return $client;
    }


    private function sentTokens(): array
    {
        return array_map(fn (array $entry) => $entry['request']->getHeaderLine('Authorization'), $this->apiRequests);
    }


    private static function tokenResponse(string $token, int $expiresIn = 3600): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => $expiresIn,
        ]));
    }


    private static function ok(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], '{"id": 1}');
    }


    private static function unauthorized(): Response
    {
        return new Response(401, ['Content-Type' => 'application/json'], '{"detail": "Invalid token."}');
    }
}
