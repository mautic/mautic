<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional;

use Mautic\ApiBundle\Entity\oAuth2\AccessToken;
use Mautic\ApiBundle\Entity\oAuth2\AccessTokenRepository;
use Mautic\ApiBundle\Entity\oAuth2\Client;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

#[AllowMockObjectsWithoutExpectations]
final class Oauth2Test extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    #[DataProvider('provideMethods')]
    public function testAuthorize(string $method): void
    {
        // Disable the default logging in via username and password.
        $this->clientServer = [];
        $this->setUpSymfony($this->configParams);
        $this->client->followRedirects(false);

        $this->client->request(
            $method,
            '/oauth/v2/authorize'
        );

        $this->client->followRedirects(true);

        $response = $this->client->getResponse();
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND, $response->getContent());
        self::assertResponseRedirects('https://localhost/oauth/v2/authorize_login');
    }

    public static function provideMethods(): \Generator
    {
        yield 'GET' => [Request::METHOD_GET];
        yield 'POST' => [Request::METHOD_POST];
    }

    public function testAuthWithInvalidCredentials(): void
    {
        $this->client->enableReboot();

        // Disable the default logging in via username and password.
        $this->clientServer = [];
        $this->setUpSymfony($this->configParams);

        $this->client->request(
            Request::METHOD_POST,
            '/oauth/v2/token',
            [
                'grant_type'    => 'client_credentials',
                'client_id'     => 'unicorn',
                'client_secret' => 'secretUnicorn',
            ]
        );

        $response = $this->client->getResponse();
        self::assertResponseStatusCodeSame(400, $response->getContent());
        $this->assertSame('{"errors":[{"message":"The client credentials are invalid","code":400,"type":"invalid_client"}]}', $response->getContent());
    }

    public function testAuthWithInvalidAccessToken(): void
    {
        $this->client->enableReboot();

        // Disable the default logging in via username and password.
        $this->clientServer = [];
        $this->setUpSymfony($this->configParams);

        $this->client->request(
            Request::METHOD_GET,
            '/api/users',
            [],
            [],
            [
                'HTTP_Authorization' => 'Bearer unicorn_token',
            ],
        );

        $response = $this->client->getResponse();
        self::assertResponseStatusCodeSame(401, $response->getContent());
        $this->assertSame('{"errors":[{"message":"The access token provided is invalid.","code":401,"type":"invalid_grant"}]}', $response->getContent());
    }

    public function testApiAccessControlRequiresPathSegmentBoundary(): void
    {
        $this->client->enableReboot();

        // Disable the default logging in via username and password.
        $this->clientServer = [];
        $this->setUpSymfony($this->configParams);

        $this->client->request(Request::METHOD_GET, '/api-keys');
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        $this->client->request(Request::METHOD_GET, '/api/users');
        self::assertResponseStatusCodeSame(Response::HTTP_UNAUTHORIZED);
    }

    /**
     * Authenticated API calls define the global MAUTIC_AUDITLOG_USER constant, which breaks audit log tests that run later.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testAuthWorkflow(): void
    {
        $this->client->disableReboot();

        // Create OAuth2 credentials.
        $crawler    = $this->client->request(Request::METHOD_GET, 's/credentials/new');
        $saveButton = $crawler->selectButton('Save');
        $form       = $saveButton->form();
        $form['client[name]']->setValue('Auth Test');
        $form['client[redirectUris]']->setValue('https://test.org');

        $crawler = $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $clientPublicKey = $crawler->filter('input#client_publicId')->attr('value');
        $clientSecretKey = $crawler->filter('input#client_secret')->attr('value');

        $this->logoutUser();

        // Get the access token.
        $this->client->request(
            Request::METHOD_POST,
            '/oauth/v2/token',
            [
                'grant_type'    => 'client_credentials',
                'client_id'     => $clientPublicKey,
                'client_secret' => $clientSecretKey,
            ],
        );

        self::assertResponseIsSuccessful();
        $payload     = json_decode($this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $accessToken = $payload['access_token'];
        $this->assertNotEmpty($accessToken);

        // Test that the access token works by fetching users via API.
        $this->client->request(
            Request::METHOD_GET,
            '/api/users',
            [],
            [],
            [
                'HTTP_Authorization' => "Bearer {$accessToken}",
            ],
        );

        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('"users":[', (string) $this->client->getResponse()->getContent());
    }

    /**
     * Authenticated API calls define the global MAUTIC_AUDITLOG_USER constant, which breaks audit log tests that run later.
     */
    #[PreserveGlobalState(false)]
    #[RunInSeparateProcess]
    public function testUserBoundBearerTokenAuthenticatesOnApiV1AndApiV2(): void
    {
        $adminUser = $this->getService(UserRepository::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $adminUser);

        $accessToken = $this->createUserBoundAccessToken($adminUser);

        $this->client->enableReboot();
        $this->clientServer = [];
        $this->setUpSymfony($this->configParams);

        $this->requestWithBearerToken('/api/users', $accessToken->getToken());
        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('"users":[', (string) $this->client->getResponse()->getContent());

        $this->requestWithBearerToken('/api/v2/users', $accessToken->getToken());
        self::assertResponseIsSuccessful();
        $this->assertStringContainsString('"member"', (string) $this->client->getResponse()->getContent());
    }

    private function requestWithBearerToken(string $uri, string $accessToken): void
    {
        $this->client->request(
            Request::METHOD_GET,
            $uri,
            [],
            [],
            [
                'HTTP_Authorization' => sprintf('Bearer %s', $accessToken),
            ],
        );
    }

    private function createUserBoundAccessToken(User $user): AccessToken
    {
        $existingToken = $this->getService(AccessTokenRepository::class)->findOneBy(['token' => 'test_user_bound_bearer_token']);
        if ($existingToken instanceof AccessToken) {
            $this->em->remove($existingToken);
            $this->em->flush();
        }

        $client = new Client();
        $client->setName('OAuth API regression client');
        $client->setRedirectUris(['https://example.test/callback']);
        $client->addUser($user);

        $this->em->persist($client);
        $this->em->flush();

        $accessToken = new AccessToken();
        $accessToken->setClient($client);
        $accessToken->setUser($user);
        $accessToken->setToken('test_user_bound_bearer_token');
        $accessToken->setExpiresAt(time() + 3600);
        $accessToken->setScope(null);

        $this->em->persist($accessToken);
        $this->em->flush();
        $this->em->clear();

        $reloadedToken = $this->getService(AccessTokenRepository::class)->findOneBy(['token' => 'test_user_bound_bearer_token']);
        $this->assertInstanceOf(AccessToken::class, $reloadedToken);

        return $reloadedToken;
    }
}
