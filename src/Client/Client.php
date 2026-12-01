<?php

declare(strict_types=1);

namespace Priorist\EDM\Client;

use InvalidArgumentException;
use League\OAuth2\Client\Token\AccessToken;
use Priorist\EDM\Client\Rest\RestClient;
use Priorist\EDM\Client\Rest\EdmClient;
use Priorist\EDM\Client\Repository\Repository;
use Priorist\EDM\OAuth2\Client\Provider\EdmProvider;
use Psr\SimpleCache\CacheInterface;

class Client
{
    protected RestClient $restClient;
    protected array $repositories = [];


    /**
     * @param CacheInterface|null $tokenCache Optional PSR-16 cache to share the client-credentials token across requests
     */
    public function __construct(string $edmUrl, string $clientId, string $clientSecret, CacheInterface | null $tokenCache = null)
    {
        $this->setRestClient(
            new EdmClient(
                $edmUrl,
                new EdmProvider([
                    'baseUrl' => EdmClient::getBaseUri($edmUrl),
                    'clientId' => $clientId,
                    'clientSecret' => $clientSecret,
                ]),
                [],
                $tokenCache,
                'edm_sdk_token_' . sha1(EdmClient::getBaseUri($edmUrl) . $clientId)
            )
        );
    }


    /**
     * Magic method to retrieve repositories.
     *
     * @param string $name The name of the repository to fetch
     *
     * @throws InvalidArgumentException if no property with the provided name exists.
     *
     * @return Repository The repository matching the requested name
     */
    public function __get($name): Repository
    {
        if (isset($this->repositories[$name])) {
            return $this->repositories[$name];
        }

        // __NAMESPACE__ instead of a literal, so the lookup still works when the SDK is namespace-prefixed (e.g. by Strauss)
        $repositoryClass = sprintf('%s\Repository\%sRepository', __NAMESPACE__, ucfirst($name));

        if (class_exists($repositoryClass)) {
            $this->repositories[$name] = new $repositoryClass($this->getRestClient());

            return $this->repositories[$name];
        }

        throw new InvalidArgumentException(sprintf('%sRepository does not exist.', ucfirst($name)));
    }


    /**
     * Login with user name and password to access the API with the context of a user.
     *
     * @param string $username The user name
     * @param string $password The password
     *
     * @throws InvalidArgumentException if provided credentials are invalid
     *
     * @return AccessToken The access token for the given users (e.g. to be stored in the session)
     */
    public function logIn(string $userName, string $password): AccessToken
    {
        return $this->getRestClient()->logIn($userName, $password);
    }


    /**
     * Returns the current user, if logIn() was previously called successfully.
     *
     * @throws InvalidArgumentException if provided credentials are invalid or no user is logged in
     *
     * @return User The user belonging the the provided credentials
     */
    public function getUser(): User
    {
        return $this->getRestClient()->getUser();
    }


    /**
     * Returns a copy of this client whose calls run on behalf of a logged-in EDM user.
     * The original client keeps its own token. User tokens are never cached or renewed.
     *
     * @param AccessToken|string $token The user's access token
     */
    public function withUserToken(AccessToken | string $token): static
    {
        $client = clone $this;
        $client->repositories = [];
        $client->setRestClient(clone $this->getRestClient());
        $client->setAccessToken($token instanceof AccessToken ? $token : new AccessToken(['access_token' => $token]));

        return $client;
    }


    public function setAccessToken(AccessToken $accessToken): Client
    {
        $this->getRestClient()->setAccessToken($accessToken);

        return $this;
    }


    public function getAccessToken(): AccessToken
    {
        return $this->getRestClient()->getAccessToken();
    }


    public function setRestClient(RestClient $restClient): Client
    {
        $this->restClient = $restClient;

        return $this;
    }


    public function getRestClient(): RestClient
    {
        return $this->restClient;
    }
}
