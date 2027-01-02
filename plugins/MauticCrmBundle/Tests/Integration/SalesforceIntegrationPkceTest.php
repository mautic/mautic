<?php

declare(strict_types=1);

namespace MauticPlugin\MauticCrmBundle\Tests\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use GuzzleHttp\Psr7\Response;
use Mautic\PluginBundle\Entity\Integration;
use Mautic\PluginBundle\Tests\Integration\AbstractIntegrationTestCase;
use MauticPlugin\MauticCrmBundle\Integration\SalesforceIntegration;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Random\RandomException;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\FormBuilder;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\Forms;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Validator\Validation;

final class SalesforceIntegrationPkceTest extends AbstractIntegrationTestCase
{
    private const ERROR_PAGE = '/plugins/integrations/authstatus/Salesforce';

    private Session $userSession;

    /**
     * @var list<RequestInterface>
     */
    private array $sentRequests = [];

    private int $generatedPairs = 0;

    private Response|ConnectException|null $generatorFailure = null;

    private bool $localGenerationFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userSession = new Session(new MockArraySessionStorage());

        $this->encryptionHelper->method('encrypt')->willReturnArgument(0);
        $this->encryptionHelper->method('decrypt')->willReturnArgument(0);
        $this->router->method('generate')->willReturnCallback(
            static fn (string $route): string => 'mautic_integration_auth_postauth' === $route ? self::ERROR_PAGE : 'https://mautic.test/plugins/integrations/authcallback/Salesforce'
        );
    }

    public function testLoginAndCodeExchangeUseThePairGeneratedBySalesforce(): void
    {
        $login = $this->startLogin();

        $this->assertSame('challenge_1', $login['code_challenge']);
        $this->assertSame('method_from_salesforce', $login['code_challenge_method']);
        $this->assertFalse($this->handleCallback($login['state']));

        $this->assertSame(
            [
                'https://mycompany.my.salesforce.com/services/oauth2/pkce/generator',
                'https://mycompany.my.salesforce.com/services/oauth2/token',
            ],
            $this->getSentUrls()
        );

        $parameters = $this->getTokenParameters()[0];
        $this->assertSame('authorization_code', $parameters['grant_type']);
        $this->assertSame('the_code', $parameters['code']);
        $this->assertSame('verifier_1', $parameters['code_verifier']);
    }

    public function testVerifierIsUsedOnlyOnce(): void
    {
        $state = $this->startLogin()['state'];

        $this->handleCallback($state);
        $this->handleCallback($state);

        [$first, $second] = $this->getTokenParameters();
        $this->assertArrayHasKey('code_verifier', $first);
        $this->assertArrayNotHasKey('code_verifier', $second);
    }

    public function testTokenRefreshNeitherSendsNorConsumesTheVerifier(): void
    {
        $state = $this->startLogin()['state'];

        $this->createIntegration(new Request(['state' => $state]))->authCallback(['use_refresh_token' => true]);
        $this->handleCallback($state);

        [$refresh, $exchange] = $this->getTokenParameters();
        $this->assertSame('refresh_token', $refresh['grant_type']);
        $this->assertArrayNotHasKey('code_verifier', $refresh);
        $this->assertSame('verifier_1', $exchange['code_verifier']);
    }

    #[DataProvider('failingGeneratorProvider')]
    public function testMauticGeneratesThePairWhenTheSalesforceGeneratorFails(Response|ConnectException $failure): void
    {
        $this->startLogin();
        $this->generatorFailure = $failure;
        $this->logger->expects($this->once())->method('warning');

        $login = $this->startLogin();
        $this->handleCallback($login['state']);

        $this->assertChallengeMatchesVerifier($login, $this->getTokenParameters()[0]['code_verifier']);
    }

    /**
     * @return iterable<string, array{Response|ConnectException}>
     */
    public static function failingGeneratorProvider(): iterable
    {
        yield 'not found' => [new Response(404, [], 'Not found')];
        yield 'no JSON' => [new Response(200, [], '<html></html>')];
        yield 'incomplete pair' => [new Response(200, [], '{"code_challenge":"challenge"}')];
        yield 'no method' => [new Response(200, [], '{"code_verifier":"verifier","code_challenge":"challenge"}')];
        yield 'unreachable' => [new ConnectException('Could not resolve host', new GuzzleRequest('GET', 'https://mycompany.my.salesforce.com'))];
    }

    public function testLoginShowsAnErrorWhenNoPairCanBeGenerated(): void
    {
        $this->startLogin();
        $this->generatorFailure     = new Response(404);
        $this->localGenerationFails = true;
        $this->logger->expects($this->once())->method('error');

        $this->assertSame(self::ERROR_PAGE, $this->createIntegration(new Request())->getAuthLoginUrl());

        $message = $this->userSession->get('mautic.integration.postauth.message');
        $this->assertSame('mautic.integration.error.oauthfail', $message[0]);
        $this->assertSame('error', $message[2]);
        $this->assertNotContains('verifier_1', $this->userSession->all());
    }

    #[DataProvider('domainProvider')]
    public function testLoginUsesTheConfiguredDomain(string $domain, string $expectedHost): void
    {
        $url = $this->createIntegration(new Request(), $domain)->getAuthLoginUrl();

        $this->assertStringStartsWith('https://'.$expectedHost.'/services/oauth2/authorize?', $url);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function domainProvider(): iterable
    {
        yield 'name' => ['mycompany', 'mycompany.my.salesforce.com'];
        yield 'host' => ['mycompany.my.salesforce.com', 'mycompany.my.salesforce.com'];
        yield 'URL' => [' https://MyCompany.my.salesforce.com/home?a=b ', 'mycompany.my.salesforce.com'];
        yield 'Lightning URL' => ['https://mycompany.lightning.force.com/lightning/page/home', 'mycompany.my.salesforce.com'];
        yield 'sandbox' => ['mycompany--test.sandbox.my.salesforce.com', 'mycompany--test.sandbox.my.salesforce.com'];
        yield 'other Salesforce partition' => ['mycompany-dev-ed.develop.my.salesforce.com', 'mycompany-dev-ed.develop.my.salesforce.com'];
        yield 'longest label' => [str_repeat('a', 63), str_repeat('a', 63).'.my.salesforce.com'];
        yield 'longest host' => [self::getHost(253), self::getHost(253)];
        yield 'sandbox Lightning URL' => ['https://mycompany--test.sandbox.lightning.force.com/', 'mycompany--test.sandbox.my.salesforce.com'];
    }

    #[DataProvider('invalidDomainProvider')]
    public function testInvalidDomainIsRejectedWithoutSendingRequests(string $domain): void
    {
        $this->startLogin();
        $this->sentRequests = [];

        $this->assertSame(self::ERROR_PAGE, $this->createIntegration(new Request(), $domain)->getAuthLoginUrl());
        $this->assertSame('error', $this->userSession->get('mautic.integration.postauth.message')[2]);

        $this->assertIsString($this->createIntegration(new Request(['code' => 'the_code']), $domain)->authCallback());
        $this->assertIsString($this->createIntegration(new Request(), $domain)->authCallback(['use_refresh_token' => true]));

        $this->assertSame([], $this->sentRequests);
    }

    #[DataProvider('invalidDomainProvider')]
    public function testInvalidDomainIsRejectedInTheForm(string $domain): void
    {
        $this->assertCount(1, $this->submitDomain($domain)->getErrors());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDomainProvider(): iterable
    {
        yield 'other host' => ['example.com'];
        yield 'other URL' => ['https://example.com/'];
        yield 'Salesforce host in the path' => ['https://example.com/mycompany.my.salesforce.com'];
        yield 'Salesforce host as a subdomain' => ['mycompany.my.salesforce.com.example.com'];
        yield 'backslash' => ['example.com\\'];
        yield 'user info' => ['https://user@mycompany.my.salesforce.com'];
        yield 'other scheme' => ['ftp://mycompany.my.salesforce.com'];
        yield 'shared login host' => ['login.salesforce.com'];
        yield 'partition without suffix' => ['mycompany--test.sandbox'];
        yield 'only the suffix' => ['.my.salesforce.com'];
        yield 'space' => ['my company'];
        yield 'too long name' => [str_repeat('a', 64)];
        yield 'too long label in a host' => ['mycompany.'.str_repeat('a', 64).'.my.salesforce.com'];
        yield 'too long host' => [self::getHost(254)];
        yield 'line break' => ["mycompany\nexample"];
    }

    #[DataProvider('domainProvider')]
    public function testValidDomainIsAcceptedInTheForm(string $domain): void
    {
        $this->assertCount(0, $this->submitDomain($domain)->getErrors());
    }

    public function testDomainIsOptionalInTheForm(): void
    {
        $field = $this->submitDomain('');

        $this->assertFalse($field->isRequired());
        $this->assertCount(0, $field->getErrors());
    }

    public function testLoginWithoutDomainUsesAPairGeneratedByMautic(): void
    {
        $integration = $this->createIntegration(new Request(), null);
        $this->assertTrue($integration->isConfigured());
        $this->logger->expects($this->never())->method('warning');

        $url = $integration->getAuthLoginUrl();
        $this->assertStringStartsWith('https://login.salesforce.com/services/oauth2/authorize?', $url);

        parse_str((string) parse_url($url, PHP_URL_QUERY), $login);
        $this->createIntegration(new Request(['code' => 'the_code', 'state' => $login['state']]), null)->authCallback();

        $this->assertSame(['https://login.salesforce.com/services/oauth2/token'], $this->getSentUrls());
        $this->assertChallengeMatchesVerifier($login, $this->getTokenParameters()[0]['code_verifier']);
    }

    public function testRemovingTheDomainDiscardsTheVerifierOfAnEarlierLogin(): void
    {
        $this->startLogin();

        parse_str((string) parse_url($this->createIntegration(new Request(), null)->getAuthLoginUrl(), PHP_URL_QUERY), $login);
        $this->handleCallback($login['state']);

        $this->assertChallengeMatchesVerifier($login, $this->getTokenParameters()[0]['code_verifier']);
    }

    /**
     * Returns a host of the given length with only valid labels.
     */
    private static function getHost(int $length): string
    {
        $suffix = '.my.salesforce.com';

        return substr(str_repeat(str_repeat('a', 49).'.', 5), 0, $length - strlen($suffix)).$suffix;
    }

    /**
     * @param array<mixed> $login
     */
    private function assertChallengeMatchesVerifier(array $login, string $verifier): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $verifier);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $login['code_challenge']);
        $this->assertSame('S256', $login['code_challenge_method']);
    }

    /**
     * @return FormInterface<mixed>
     */
    private function submitDomain(string $domain): FormInterface
    {
        $factory = Forms::createFormFactoryBuilder()
            ->addExtension(new ValidatorExtension(Validation::createValidator()))
            ->getFormFactory();
        $builder = new FormBuilder(null, null, new EventDispatcher(), $factory);
        $this->createIntegration(new Request())->appendToForm($builder, [], 'keys');

        return $builder->get('auth_domain')->getForm()->submit($domain);
    }

    /**
     * @return array<string, string>
     */
    private function startLogin(): array
    {
        parse_str((string) parse_url($this->createIntegration(new Request())->getAuthLoginUrl(), PHP_URL_QUERY), $parameters);

        return $parameters;
    }

    private function handleCallback(string $state): bool|string
    {
        return $this->createIntegration(new Request(['code' => 'the_code', 'state' => $state]))->authCallback();
    }

    /**
     * @return list<string>
     */
    private function getSentUrls(): array
    {
        return array_map(static fn (RequestInterface $request): string => (string) $request->getUri(), $this->sentRequests);
    }

    /**
     * @return list<array<string, string>>
     */
    private function getTokenParameters(): array
    {
        $result = [];
        foreach ($this->sentRequests as $request) {
            if (str_ends_with($request->getUri()->getPath(), '/token')) {
                parse_str((string) $request->getBody(), $parameters);
                $result[] = $parameters;
            }
        }

        return $result;
    }

    private function respond(RequestInterface $request): PromiseInterface
    {
        $this->sentRequests[] = $request;

        if (!str_ends_with($request->getUri()->getPath(), '/pkce/generator')) {
            return Create::promiseFor(new Response(200, [], '{"access_token":"new_token","instance_url":"https://sftest.com"}'));
        }

        if ($this->generatorFailure instanceof ConnectException) {
            return Create::rejectionFor($this->generatorFailure);
        }

        ++$this->generatedPairs;

        return Create::promiseFor($this->generatorFailure ?? new Response(200, [], (string) json_encode([
            'code_verifier'         => 'verifier_'.$this->generatedPairs,
            'code_challenge'        => 'challenge_'.$this->generatedPairs,
            'code_challenge_method' => 'method_from_salesforce',
        ])));
    }

    /**
     * Creates a new integration for every request, as happens when the user returns from Salesforce.
     */
    private function createIntegration(Request $request, ?string $domain = 'mycompany'): SalesforceIntegration
    {
        $request->setSession($this->userSession);

        $requestStack = new RequestStack([$request]);

        $arguments = [
            new EventDispatcher(),
            $this->cache,
            $this->em,
            $requestStack,
            $this->router,
            $this->translator,
            $this->logger,
            $this->encryptionHelper,
            $this->leadModel,
            $this->companyModel,
            $this->pathsHelper,
            $this->notificationModel,
            $this->fieldModel,
            $this->integrationEntityModel,
            $this->doNotContact,
            $this->fieldsWithUniqueIdentifier,
        ];
        $integration = $this->localGenerationFails
            ? new class(...$arguments) extends SalesforceIntegration {
                protected function generatePkcePair(): array
                {
                    throw new RandomException('No source of randomness');
                }
            }
        : new SalesforceIntegration(...$arguments);
        $this->autowireIntegrationRepositories($integration);

        $handler = HandlerStack::create($this->respond(...));
        $integration->setClientFactory(static fn (): Client => new Client(['handler' => $handler]));

        $settings = new Integration();
        $settings->setName('Salesforce');
        $settings->setApiKeys(array_filter([
            'client_id'     => 'the_client_id',
            'client_secret' => 'the_client_secret',
            'refresh_token' => 'the_refresh_token',
            'auth_domain'   => $domain,
        ]));
        $integration->setIntegrationSettings($settings);

        return $integration;
    }
}
