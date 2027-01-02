<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Unit\Mcp;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Mautic\ApiBundle\Mcp\ReadTools;
use Mautic\CoreBundle\Tests\Functional\DependencyInjection\TestKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouterInterface;

final class ReadToolsTest extends KernelTestCase
{
    private string|false $previousConfig;

    private ?string $sessionId = null;

    protected static function createKernel(array $options = []): TestKernel
    {
        return new TestKernel();
    }

    protected function setUp(): void
    {
        $this->previousConfig = getenv('MAUTIC_CONFIG_PARAMETERS');
        putenv('MAUTIC_CONFIG_PARAMETERS={"site_url":"https://mautic.test","api_mcp_enabled":true}');
    }

    protected function tearDown(): void
    {
        putenv(false === $this->previousConfig ? 'MAUTIC_CONFIG_PARAMETERS' : 'MAUTIC_CONFIG_PARAMETERS='.$this->previousConfig);
        Request::setTrustedHosts([]);
        parent::tearDown();
    }

    #[DataProvider('accessSettings')]
    public function testEndpointAccess(bool $api, ?bool $mcp, string $authorization, int $status, string $type): void
    {
        $config = ['site_url' => 'https://mautic.test', 'api_enabled' => $api, 'api_enable_basic_auth' => false];
        if (null !== $mcp) {
            $config['api_mcp_enabled'] = $mcp;
        }
        putenv('MAUTIC_CONFIG_PARAMETERS='.json_encode($config, JSON_THROW_ON_ERROR));
        $request = Request::create('https://mautic.test/api/mcp?test=1', 'POST');
        if ('' !== $authorization) {
            $request->headers->set('Authorization', $authorization);
        }
        $response = self::getContainer()->get(HttpKernelInterface::class)->handle($request);
        $this->assertSame($status, $response->getStatusCode());
        $this->assertSame($type, json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['errors'][0]['type']);
    }

    public static function accessSettings(): \Generator
    {
        yield 'MCP disabled by default' => [true, null, '', 403, 'mcp_disabled'];
        yield 'API disabled' => [false, true, '', 403, 'api_disabled'];
        yield 'Basic disabled' => [true, true, 'Basic dXNlcjpwdw==', 403, 'access_denied'];
        yield 'anonymous' => [true, true, '', 401, 'access_denied'];
    }

    public function testTransportAndDiscovery(): void
    {
        foreach ([['https://other.test', 'mautic.test'], [null, 'other.test']] as [$origin, $host]) {
            $response = $this->post('initialize', [], $origin, $host);
            $this->assertSame(Response::HTTP_FORBIDDEN, $response->getStatusCode(), (string) $response->getContent());
        }
        $this->initialize();
        self::ensureKernelShutdown();
        $response = $this->post('tools/list');
        $tools = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['result']['tools'];
        $this->assertEqualsCanonicalizing(['search_contacts', 'get_contact', 'list_segments', 'list_campaigns', 'list_emails'], array_column($tools, 'name'));
        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint']);
        }
    }

    #[DataProvider('invalidCalls')]
    public function testInvalidCall(string $name, mixed $arguments): void
    {
        $this->initialize();
        $response = $this->post('tools/call', ['name' => $name, 'arguments' => $arguments]);
        $this->assertSame(-32602, json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']['code']);
    }

    public static function invalidCalls(): \Generator
    {
        yield 'unknown tool' => ['delete_contact', ['id' => 1]];
        yield 'missing id' => ['get_contact', []];
        yield 'invalid id' => ['get_contact', ['id' => 0]];
        yield 'wrong type' => ['list_campaigns', ['page' => '2']];
        yield 'negative page' => ['list_segments', ['page' => -1]];
        yield 'excessive offset' => ['list_emails', ['page' => 1000001]];
        yield 'oversized page' => ['list_emails', ['limit' => 51]];
        yield 'long search' => ['search_contacts', ['query' => str_repeat('a', 201)]];
        yield 'arbitrary filters' => ['search_contacts', ['owner' => 7]];
    }

    public function testUnauthenticatedSubrequestCannotReadCollections(): void
    {
        Request::setTrustedHosts(['^mautic\.test$']);
        $this->initialize();
        foreach (['search_contacts', 'list_emails', 'list_campaigns', 'list_segments'] as $name) {
            $response = $this->post('tools/call', ['name' => $name]);
            $result = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['result'];
            $this->assertTrue($result['isError']);
            $this->assertSame('Access denied.', $result['content'][0]['text']);
        }
    }

    public function testInternalErrorIsRedacted(): void
    {
        $this->useApiResponse(new JsonResponse(['detail' => 'private failure'], Response::HTTP_INTERNAL_SERVER_ERROR));
        $this->initialize();
        $response = $this->post('tools/call', ['name' => 'list_emails']);
        $body = (string) $response->getContent();
        $this->assertTrue(json_decode($body, true, flags: JSON_THROW_ON_ERROR)['result']['isError']);
        $this->assertStringNotContainsString('private failure', $body);
    }

    public function testCompactContactOnlyIncludesFieldsReturnedByApi(): void
    {
        $this->useApiResponse(new JsonResponse(['id' => 42, 'points' => 5, 'owner' => ['email' => 'private@example.test']]));
        $this->initialize();
        $response = $this->post('tools/call', ['name' => 'get_contact', 'arguments' => ['id' => 42]]);
        $result = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR)['result'];
        $this->assertSame(['id' => 42, 'points' => 5], json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('structuredContent', $result);
    }

    private function useApiResponse(JsonResponse $response): void
    {
        $kernel = $this->createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturn($response);
        $container = self::getContainer();
        $container->set(ReadTools::class, new ReadTools(
            $kernel,
            $container->get(ResourceMetadataCollectionFactoryInterface::class),
            $container->get(RouterInterface::class),
            $container->get(RequestStack::class),
        ));
    }

    private function initialize(): void
    {
        $response = $this->post('initialize', [
            'protocolVersion' => '2025-11-25',
            'clientInfo'      => ['name' => 'test', 'version' => '1'],
            'capabilities'    => new \stdClass(),
        ], 'https://mautic.test');
        $this->assertSame(Response::HTTP_OK, $response->getStatusCode(), (string) $response->getContent());
        $this->sessionId = $response->headers->get('Mcp-Session-Id');
        $this->assertNotNull($this->sessionId);
        $response = $this->post('notifications/initialized');
        $this->assertSame(Response::HTTP_ACCEPTED, $response->getStatusCode(), (string) $response->getContent());
    }

    /**
     * @param array<string, mixed> $params
     */
    private function post(string $method, array $params = [], ?string $origin = null, string $host = 'mautic.test'): Response
    {
        $message = ['jsonrpc' => '2.0', 'method' => $method, 'params' => (object) $params];
        if ('notifications/initialized' !== $method) {
            $message['id'] = 1;
        }
        $request = Request::create('https://'.$host.'/api/mcp', 'POST', server: array_filter([
            'CONTENT_TYPE'              => 'application/json',
            'HTTP_ACCEPT'               => 'application/json, text/event-stream',
            'HTTP_MCP_SESSION_ID'       => $this->sessionId,
            'HTTP_MCP_PROTOCOL_VERSION' => null === $this->sessionId ? null : '2025-11-25',
            'HTTP_ORIGIN'               => $origin,
        ]), content: json_encode($message, JSON_THROW_ON_ERROR));
        $request->setSession(new Session(new MockArraySessionStorage()));

        return self::getContainer()->get(HttpKernelInterface::class)->handle($request, HttpKernelInterface::SUB_REQUEST, false);
    }
}
