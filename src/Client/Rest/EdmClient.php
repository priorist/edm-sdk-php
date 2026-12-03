<?php

declare(strict_types=1);

namespace Priorist\EDM\Client\Rest;

use InvalidArgumentException;
use UnexpectedValueException;
use GuzzleHttp\Client as HttpClient;
use GuzzleHttp\Exception\ClientException as GuzzleClientException;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Provider\Exception\IdentityProviderException;
use Priorist\EDM\Client\Collection;
use Priorist\EDM\Client\User;
use Priorist\EDM\Helper\ArrayHelper;
use Psr\SimpleCache\CacheInterface;

class EdmClient implements RestClient
{
    protected AbstractProvider $oauthProvider;
    protected HttpClient $httpClient;
    protected AccessToken | null $accessToken = null;
    protected bool $ownsAccessToken = false;
    protected CacheInterface | null $tokenCache;
    protected string $tokenCacheKey;

    // Stored tokens expire this many seconds early, so a token is never sent in its last moments.
    protected const TOKEN_EXPIRY_MARGIN = 30;


    public function __construct(
        string $baseUrl,
        AbstractProvider $oauthProvider,
        array $options = [],
        CacheInterface | null $tokenCache = null,
        string $tokenCacheKey = 'edm_sdk_token'
    ) {
        $this->setOAuthProvider($oauthProvider);
        $this->tokenCache = $tokenCache;
        $this->tokenCacheKey = $tokenCacheKey;

        $this->setHttpClient(
            new HttpClient(
                array_merge_recursive(static::getDefaultRestClientoptions(), $options, [
                    'base_uri' => static::getBaseUri($baseUrl)
                ])
            )
        );
    }


    public function fetchSingle(string $endpoint, $idOrSlug, array $params): array | null
    {
        // IDs and slugs end up in the request path; "..", "/" and the like would address other records
        if (!preg_match('/^[\w-]+$/u', (string) $idOrSlug)) {
            return null;
        }

        return $this->fetch(sprintf('%s/%s', $endpoint, $idOrSlug), $params);
    }


    public function fetchCollection(string $endpoint, array $params): Collection
    {
        return new Collection($this->query('GET', $endpoint, $params));
    }


    public function fetch(string $endpoint, array $params = []): array | null
    {
        return $this->queryJson('GET', $endpoint, $params);
    }


    public function create(string $endpoint, array $data = [], array $params = []): array | null
    {
        return $this->queryJson('POST', $endpoint, $params, $data);
    }


    public function queryJson(string $method, string $endpoint, array $params = [], array | null $body = null): array | null
    {
        $result = $this->query($method, $endpoint, $params, $body);

        if ($result === null) {
            return null;
        }

        return static::decodeResponse($result);
    }


    public function query(string $method, string $endpoint, array $params = [], array | null $body = null): string | null
    {
        return $this->sendRequest($method, $endpoint, $params, $body, true);
    }


    protected function sendRequest(string $method, string $endpoint, array $params, array | null $body, bool $retryOnUnauthorized): string | null
    {
        $requestOptions = [
            'query' => static::prepareQueryParams($params)
        ];

        if ($body !== null) {
            $requestOptions['json'] = $body;
        }

        try {
            $requestOptions['headers']['Authorization'] = 'Bearer ' . $this->getAccessToken()->getToken();

            // Django requires a trailing slash to prevent redirects
            $response = $this->getHttpClient()->request($method, $endpoint . '/', $requestOptions);
        } catch (IdentityProviderException $e) {
            if ($e->getMessage() == 'invalid_client') {
                throw new InvalidArgumentException('Invalid client credentials.', 403, $e);
            }

            throw $e; // @codeCoverageIgnore
        } catch (GuzzleClientException $e) {
            // Only tokens the client fetched itself are renewed; a token set from outside belongs to its caller.
            if ($e->getCode() === 401 && $retryOnUnauthorized && $this->ownsAccessToken) {
                $this->clearClientCredentialsToken();

                return $this->sendRequest($method, $endpoint, $params, $body, false);
            }

            return static::handleClientException($e);
        }

        return (string) $response->getBody();
    }


    public function logIn(string $userName, string $password): AccessToken
    {
        try {
            $accessToken = $this->getOAuthProvider()->getAccessToken('password', [
                'username' => $userName,
                'password' => $password,
            ]);
        } catch (IdentityProviderException $e) {
            throw new InvalidArgumentException(sprintf(
                'Invalid client credentials: %s',
                $e->getMessage()
            ), 403, $e);
        }

        $this->setAccessToken($accessToken);

        return $accessToken;
    }


    public function getUser(): User
    {
        return $this->getOAuthProvider()->getResourceOwner($this->getAccessToken());
    }


    public static function handleClientException(GuzzleClientException $e): void
    {
        switch ($e->getCode()) {
            case 404:
                return;
        }

        throw new ClientException($e);
    }


    public static function decodeResponse(string $response): array
    {
        $data = json_decode($response, true, 16, JSON_BIGINT_AS_STRING);

        if ($data === null) {
            throw new UnexpectedValueException('Invalid or malformed JSON.');
        }

        if (!is_array($data)) {
            throw new UnexpectedValueException('Array expected from JSON source.');
        }

        return $data;
    }


    /**
     * Transforms parameters containing arrays to a string due to https://github.com/guzzle/guzzle/issues/1308#issuecomment-156816900
     *
     * @param array $params The query parameters
     *
     * @return array|string The prepared array or a query string
     */
    public static function prepareQueryParams(array $params): array | string
    {
        if (ArrayHelper::containsArray($params)) {
            return static::cascadeQueryParams($params);
        } else {
            foreach ($params as &$param) {
                $param = trim((string) $param);
            }
        }

        return $params;
    }


    public static function cascadeQueryParams(array $params, string | null $commonName = null): string
    {
        $paramString = '';
        foreach ($params as $key => &$value) {
            if ($commonName !== null) {
                $key = $commonName;
            }

            if (is_array($value)) {
                $paramString .= '&' . static::cascadeQueryParams($value, $key);
            } else {
                $paramString .= '&' . urlencode(trim((string) $key)) . '=' . urlencode(trim((string) $value));
            }
        }

        // Strip first & and return
        return substr($paramString, 1);
    }


    public static function getDefaultRestClientoptions(): array
    {
        return [
            'headers' => [
                'User-Agent' => 'priorist/EDM/SDK PHP' . PHP_VERSION
            ]
        ];
    }


    public static function getBaseUri(string $edmUrl): string
    {
        return sprintf('%s/api/v1/', trim($edmUrl, "/ \t\n\r\0\x0B"));
    }


    public function setOAuthProvider(AbstractProvider $oauthProvider): self
    {
        $this->oauthProvider = $oauthProvider;

        return $this;
    }


    public function getOAuthProvider(): AbstractProvider
    {
        return $this->oauthProvider;
    }


    public function setHttpClient(HttpClient $httpClient): self
    {
        $this->httpClient = $httpClient;

        return $this;
    }


    public function getHttpClient(): HttpClient
    {
        return $this->httpClient;
    }


    public function setAccessToken(AccessToken $accessToken): self
    {
        $this->accessToken = $accessToken;
        $this->ownsAccessToken = false;

        return $this;
    }


    public function getAccessToken(): AccessToken
    {
        if ($this->accessToken === null || ($this->ownsAccessToken && static::isExpired($this->accessToken))) {
            $this->accessToken = $this->loadCachedToken() ?? $this->fetchClientCredentialsToken();
            $this->ownsAccessToken = true;
        }

        return $this->accessToken;
    }


    protected function loadCachedToken(): AccessToken | null
    {
        if ($this->tokenCache === null) {
            return null;
        }

        $data = $this->tokenCache->get($this->tokenCacheKey);

        if (!is_array($data)) {
            return null;
        }

        $token = new AccessToken($data);

        return static::isExpired($token) ? null : $token;
    }


    protected function fetchClientCredentialsToken(): AccessToken
    {
        $token = $this->getOAuthProvider()->getAccessToken('client_credentials');

        if ($this->tokenCache !== null && $token->getExpires() !== null) {
            $ttl = $token->getExpires() - time() - static::TOKEN_EXPIRY_MARGIN;

            if ($ttl > 0) {
                $this->tokenCache->set($this->tokenCacheKey, $token->jsonSerialize(), $ttl);
            }
        }

        return $token;
    }


    protected function clearClientCredentialsToken(): void
    {
        $this->accessToken = null;
        $this->ownsAccessToken = false;
        $this->tokenCache?->delete($this->tokenCacheKey);
    }


    protected static function isExpired(AccessToken $token): bool
    {
        return $token->getExpires() !== null && $token->getExpires() - static::TOKEN_EXPIRY_MARGIN <= time();
    }
}
