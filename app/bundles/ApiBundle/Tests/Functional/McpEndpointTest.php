<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional;

use Mautic\ApiBundle\Entity\oAuth2\AccessToken;
use Mautic\ApiBundle\Entity\oAuth2\Client;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Tests\Functional\ApiPlatform\OwnershipScopedApiAuthorizationTestBase;
use Mautic\UserBundle\Entity\User;
use Symfony\Component\HttpFoundation\Request;

final class McpEndpointTest extends OwnershipScopedApiAuthorizationTestBase
{
    protected function setUp(): void
    {
        $this->configParams['api_mcp_enabled'] = true;
        parent::setUp();
        $this->client->followRedirects(false);
        $this->forgetUser();
    }

    public function testAnonymousRequestIsRejected(): void
    {
        $this->client->getCookieJar()->clear();
        $this->client->jsonRequest('POST', '/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testBrowserSessionIsRejected(): void
    {
        $this->client->request('GET', '/s/account');
        self::assertResponseIsSuccessful();
        $this->forgetUser();
        $this->client->jsonRequest('POST', '/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testContactAccessMatchesApiWithBasicAuth(): void
    {
        $viewer = $this->viewer(['lead:leads' => ['viewown']]);
        $own = $this->contact($viewer, 'match');
        $this->contact($viewer, 'different');
        $foreign = $this->contact($this->otherUser(), 'match-foreign');
        $this->em->flush();
        $this->em->clear();

        $this->basicAuth();
        $this->initialize();
        $matches = $this->read('search_contacts', ['query' => 'match']);
        $this->assertSame([$own->getId()], array_column($matches, 'id'));
        $first = $this->read('search_contacts', ['limit' => 1]);
        $second = $this->read('search_contacts', ['limit' => 1, 'page' => 2]);
        $this->assertCount(1, $first);
        $this->assertCount(1, $second);
        $this->assertNotSame($first, $second);
        $this->assertSame([], $this->read('search_contacts', ['limit' => 1, 'page' => 3]));

        $item = $this->read('get_contact', ['id' => $own->getId()]);
        $this->assertSame('match@example.test', $item['email']);
        $this->assertArrayNotHasKey('@context', $item);
        $this->assertArrayNotHasKey('ipAddresses', $item);
        $api = $this->api('/contacts/'.$own->getId());
        $this->assertSame($item, array_intersect_key($api, $item));

        $this->assertEqualsCanonicalizing(array_column($this->api('/contacts'), 'id'), [$first[0]['id'], $second[0]['id']]);
        $this->assertDenied('get_contact', ['id' => $foreign->getId()]);
        $this->client->request('GET', '/api/v2/contacts/'.$foreign->getId());
        self::assertResponseStatusCodeSame(403);
    }

    public function testOwnCollectionsMatchApiWithBearerToken(): void
    {
        $viewer = $this->viewer([
            'lead:lists'         => ['viewown'],
            'campaign:campaigns' => ['viewown'],
            'email:emails'       => ['viewown'],
        ]);
        $other = $this->otherUser();
        $foreign = $this->contact($other, 'foreign');
        foreach (['own' => $viewer, 'other' => $other] as $name => $owner) {
            $this->em->persist(new LeadList()->setName($name)->setAlias($name)->setPublicName($name)->setCreatedBy($owner));
            $this->em->persist(new Campaign()->setName($name)->setCreatedBy($owner));
            $this->em->persist(new Email()->setName($name)->setSubject($name)->setSentCount(12)->setReadCount(7)->setCreatedBy($owner));
        }

        $client = new Client();
        $client->setName('MCP test');
        $client->setRedirectUris(['https://example.test/callback']);
        $client->addUser($viewer);
        $this->em->persist($client);
        $token = new AccessToken();
        $token->setClient($client);
        $token->setUser($viewer);
        $token->setToken('mcp_viewer');
        $token->setExpiresAt(time() + 3600);
        $this->em->persist($token);
        $this->em->flush();
        $this->em->clear();

        $this->client->setServerParameter('HTTP_AUTHORIZATION', 'Bearer mcp_viewer');
        $this->initialize();
        foreach (['segments', 'campaigns', 'emails'] as $resource) {
            $items = $this->read('list_'.$resource);
            $this->assertSame(['own'], array_column($items, 'name'));
            $this->assertSame(array_column($this->api('/'.$resource), 'id'), array_column($items, 'id'));
            if ('emails' === $resource) {
                $this->assertSame(12, $items[0]['sentCount']);
                $this->assertSame(7, $items[0]['readCount']);
            }
        }
        $this->assertDenied('get_contact', ['id' => $foreign->getId()]);
    }

    public function testNoResourcePermissions(): void
    {
        $viewer = $this->viewer([]);
        $contact = $this->contact($viewer, 'private');
        $this->em->flush();
        $this->em->clear();
        $this->basicAuth();
        $this->initialize();
        foreach (['search_contacts', 'list_segments', 'list_campaigns', 'list_emails'] as $name) {
            $this->assertDenied($name);
        }
        $this->assertDenied('get_contact', ['id' => $contact->getId()]);
    }

    /**
     * @param array<string, string[]> $permissions
     */
    private function viewer(array $permissions): User
    {
        return $this->createUserWithPermissions('mcp.viewer', 'viewer@example.test', 'Maut1cR0cks!', $permissions + ['api:access' => ['full']]);
    }

    private function otherUser(): User
    {
        return $this->createUserWithPermissions('mcp.other', 'other@example.test', 'Maut1cR0cks!', ['api:access' => ['full']]);
    }

    private function contact(User $owner, string $alias): Lead
    {
        $contact = new Lead();
        $contact->setEmail($alias.'@example.test');
        $contact->setOwner($owner);
        $contact->setCreatedBy($owner);
        $this->em->persist($contact);

        return $contact;
    }

    /**
     * The test client keeps the user in memory between requests, but a real server only has the session cookie.
     */
    private function forgetUser(): void
    {
        $this->getService('security.untracked_token_storage')->setToken(null);
    }

    private function basicAuth(): void
    {
        $this->client->setServerParameter('PHP_AUTH_USER', 'mcp.viewer');
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');
    }

    private function initialize(): void
    {
        $this->client->setServerParameter('HTTP_ACCEPT', 'application/json, text/event-stream');
        $this->rpc('initialize', [
            'protocolVersion' => '2025-11-25',
            'clientInfo'      => ['name' => 'test', 'version' => '1'],
            'capabilities'    => new \stdClass(),
        ]);
        $session = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $this->assertNotNull($session);
        $this->client->setServerParameter('HTTP_MCP_SESSION_ID', $session);
        $this->client->setServerParameter('HTTP_MCP_PROTOCOL_VERSION', '2025-11-25');
        $this->rpc('notifications/initialized');
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function rpc(string $method, array $params = []): array
    {
        $payload = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params];
        if ('notifications/initialized' !== $method) {
            $payload['id'] = 1;
        }
        $this->client->getCookieJar()->clear();
        $this->client->request(Request::METHOD_POST, '/api/mcp', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();

        return '' === $body ? [] : json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result'];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<mixed>
     */
    private function read(string $name, array $arguments = []): array
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
        $this->assertFalse($result['isError'], $result['content'][0]['text']);

        return json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function assertDenied(string $name, array $arguments = []): void
    {
        $result = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments]);
        $this->assertTrue($result['isError']);
        $this->assertSame([['type' => 'text', 'text' => 'Access denied.']], $result['content']);
        $this->assertArrayNotHasKey('structuredContent', $result);
    }

    /**
     * @return array<mixed>
     */
    private function api(string $path): array
    {
        $this->client->request('GET', '/api/v2'.$path, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
