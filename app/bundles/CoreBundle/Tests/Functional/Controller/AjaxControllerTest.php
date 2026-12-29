<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Controller;

use GuzzleHttp\Psr7\Response;
use Mautic\ApiBundle\Entity\oAuth2\Client;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\ChannelBundle\Entity\Channel;
use Mautic\ChannelBundle\Entity\Message;
use Mautic\CoreBundle\Entity\IdentifierInterface;
use Mautic\CoreBundle\IpLookup\MaxmindDownloadLookup;
use Mautic\CoreBundle\Test\Attribute\ResetDatabase;
use Mautic\CoreBundle\Test\Guzzle\ClientMockTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\DynamicContentBundle\Entity\DynamicContent;
use Mautic\EmailBundle\Entity\Email;
use Mautic\FormBundle\Entity\Form;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\NotificationBundle\Entity\Notification;
use Mautic\PageBundle\Entity\Page;
use Mautic\PointBundle\Entity\Group;
use Mautic\PointBundle\Entity\Point;
use Mautic\PointBundle\Entity\Trigger;
use Mautic\ReportBundle\Entity\Report;
use Mautic\SmsBundle\Entity\Sms;
use Mautic\StageBundle\Entity\Stage;
use Mautic\UserBundle\Entity\Permission;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use MauticPlugin\MauticFocusBundle\Entity\Focus;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AjaxControllerTest extends MauticMysqlTestCase
{
    use ClientMockTrait;

    /**
     * All entities are created at once, to avoid a full database reset per search
     */
    public function testGlobalSearch(): void
    {
        $searchCases = iterator_to_array($this->dataForGlobalSearch());

        foreach ($searchCases as [, $entity]) {
            $this->em->persist($entity);
        }

        $this->em->flush();
        $this->em->clear();

        foreach ($searchCases as $caseName => [$searchString, $entity, $expectedLink]) {
            $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action=globalSearch&global_search='.$searchString.'&tmp=list');
            $response = $this->client->getResponse();
            $this->assertResponseIsSuccessful($caseName);

            $content      = \json_decode($response->getContent(), true);
            $expectedLink = rtrim($expectedLink, '/').'/'.$entity->getId();

            $this->assertStringContainsString($expectedLink, (string) $content['newContent'], $caseName);
        }
    }

    /**
     * @return iterable<string, array{string, IdentifierInterface, string}>
     */
    private function dataForGlobalSearch(): iterable
    {
        // Api
        $apiClient = self::createApiClient('client');

        yield 'Search API' => [
            'client',
            $apiClient,
            's/credentials/edit/',
        ];

        // Asset
        $asset = self::createAsset();

        yield 'Search Asset' => [
            'asset',
            $asset,
            's/assets/view/',
        ];

        // Campaign
        $campaign = $this->createCampaign();

        yield 'Search Campaign' => [
            'campaign',
            $campaign,
            's/campaigns/view/',
        ];

        // Channel: Marketing Messages
        $message = $this->createMessage();

        yield 'Search Marketing Messages' => [
            'marketing',
            $message,
            's/messages/view/',
        ];

        // Dynamic Content
        $dwc = $this->createDynamicContent();

        yield 'Search Dynamic Content' => [
            'dynamic',
            $dwc,
            's/dwc/view/',
        ];

        // Email
        $email = $this->createEmail();

        yield 'Search Email' => [
            'email',
            $email,
            's/emails/view/',
        ];

        // Form
        $form = self::createForm();

        yield 'Search Forms' => [
            'form',
            $form,
            's/forms/view/',
        ];

        // Lead
        $lead = $this->createLead();

        yield 'Search Contact' => [
            'john',
            $lead,
            's/contacts/view/',
        ];

        // Companies
        $company = $this->createCompany();

        yield 'Search Companies' => [
            'maut',
            $company,
            's/companies/view/',
        ];

        // Segment
        $segment = $this->createSegment();

        yield 'Search Segment' => [
            'news',
            $segment,
            's/segments/view/',
        ];

        // Notification Mobile
        $notification = $this->createNotification('Notification Mobile', true);

        yield 'Search Notification Mobile' => [
            'mobile',
            $notification,
            's/mobile_notifications/edit/',
        ];

        // Notification Web
        $notification = $this->createNotification('Notification Web');

        yield 'Search Notification Web' => [
            'web',
            $notification,
            's/notifications/view/',
        ];

        // Page
        $page = $this->createPage();

        yield 'Search Page' => [
            'landing',
            $page,
            's/pages/view/',
        ];

        // Point Action
        $pointAction = $this->createPointAction();

        yield 'Search Point Action' => [
            'action',
            $pointAction,
            's/points/edit/',
        ];

        // Point Group
        $pointGroup = $this->createPointGroup();

        yield 'Search Points Group' => [
            'group',
            $pointGroup,
            's/points/groups/edit/',
        ];

        // Point Trigger
        $pointTrigger = $this->createPointTrigger();

        yield 'Search Point Trigger' => [
            'trigger',
            $pointTrigger,
            's/triggers/edit/',
        ];

        // Report
        $report = $this->createReport();

        yield 'Search Report' => [
            'lead',
            $report,
            's/reports/view/',
        ];

        // SMS
        $sms = new Sms();
        $sms->setName('Welcome text');
        $sms->setMessage('Hello there!');

        yield 'Search SMS' => [
            'welcome',
            $sms,
            's/sms/view/',
        ];

        // Stage
        $stage = $this->createStage();

        yield 'Search Stage' => [
            'stage',
            $stage,
            's/stages/edit/',
        ];

        // Role
        $role = new Role();
        $role->setName('Editor');

        yield 'Search Role' => [
            'edit',
            $role,
            's/roles/edit/',
        ];

        // Focus
        $focus = $this->createFocus('Focus');

        yield 'Search Focus' => [
            'focus',
            $focus,
            's/focus/view/',
        ];

        // Tag
        $tag = new Tag();
        $tag->setTag('Tag');

        yield 'Search tag' => [
            'tag',
            $tag,
            's/tags/view/',
        ];
    }

    public function testGlobalSearchForUser(): void
    {
        $user = $this->createUser([
            'user-name'     => 'user',
            'email'         => 'user@mautic-test.com',
            'first-name'    => 'user',
            'last-name'     => 'user',
            'role'          => [
                'name'      => 'perm',
                'perm'      => 'api:clients',
                'bitwise'   => 32, // just create
            ],
        ]);

        $this->em->clear();

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action=globalSearch&global_search=user&tmp=list');
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $content = \json_decode($response->getContent(), true);
        $this->assertStringContainsString('s/users/edit/'.$user->getId(), (string) $content['newContent']);
    }

    /**
     * @param array<string, string|int> $roleData
     */
    #[DataProvider('dataForGlobalSearchForNonAdminUser')]
    public function testGlobalSearchForNonAdminUser(
        string $searchString,
        mixed $entity,
        array $roleData,
        string $notExpectedLink,
    ): void {
        $this->em->persist($entity);

        $this->em->flush();
        $this->em->clear();

        $user = $this->createUser([
            'user-name'     => 'user-view-own',
            'email'         => 'user-view-own@mautic-test.com',
            'first-name'    => 'user-view-own',
            'last-name'     => 'user-view-own',
            'role'          => $roleData,
        ]);

        $this->loginOtherUser($user->getUserIdentifier());

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action=globalSearch&global_search='.$searchString.'&tmp=list');

        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();
        $content = \json_decode($response->getContent(), true);
        $this->assertArrayHasKey('newContent', $content);

        $this->assertGlobalSearchNotResult($content['newContent']);

        $this->assertStringNotContainsString($notExpectedLink, (string) $content['newContent']);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function dataForGlobalSearchForNonAdminUser(): iterable
    {
        $apiClient = self::createApiClient('Client');

        yield 'Search API' => [
            // Search string
            'client',
            // Object
            $apiClient,
            // role
            [
                'name'      => 'perm_user_view',
                'perm'      => 'api:clients',
                'bitwise'   => 32, // just create
            ],
            // link
            's/credentials/edit/',
        ];

        $asset = self::createAsset();
        yield 'Search Asset' => [
            // Search string
            'asset',
            // Object
            $asset,
            // role
            [
                'name'      => 'perm_edit_own',
                'perm'      => 'asset:assets',
                'bitwise'   => 42, // just viewown, editown, create
            ],
            // link
            's/assets/view/',
        ];

        $form = self::createForm();
        yield 'Search Form' => [
            // Search string
            'form',
            // Object
            $form,
            // role
            [
                'name'      => 'perm_form_own',
                'perm'      => 'form:forms',
                'bitwise'   => 34, // just viewown, create
            ],
            // link
            's/forms/view/',
        ];
    }

    public function testGlobalSearchForRandomAndEmptyString(): void
    {
        $apiClient = self::createApiClient('client');
        $this->em->persist($apiClient);
        $this->em->flush();
        $this->em->clear();

        $searchString = '';
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action=globalSearch&global_search='.$searchString.'&tmp=list');
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $content = \json_decode($response->getContent(), true);
        $this->assertGlobalSearchNotResult($content['newContent']);

        $searchString = 'random';
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action=globalSearch&global_search='.$searchString.'&tmp=list');
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $content = \json_decode($response->getContent(), true);
        $this->assertGlobalSearchNotResult($content['newContent']);
    }

    public function testGlobalSearchForMoreLink(): void
    {
        $contactOne   = $this->createLead('contact-1@mautic-test.com');
        $contactTwo   = $this->createLead('contact-2@mautic-test.com');
        $contactThree = $this->createLead('contact-3@mautic-test.com');
        $contactFour  = $this->createLead('contact-4@mautic-test.com');

        $client1 = self::createApiClient('Client1');
        $client2 = self::createApiClient('Client2');
        $client3 = self::createApiClient('Client3');
        $client4 = self::createApiClient('Client4');

        $this->em->persist($contactOne);
        $this->em->persist($contactTwo);
        $this->em->persist($contactThree);
        $this->em->persist($contactFour);

        $this->em->persist($client1);
        $this->em->persist($client2);
        $this->em->persist($client3);
        $this->em->persist($client4);

        $this->em->flush();
        $this->em->clear();

        $searchString = 'john';
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action=globalSearch&global_search='.$searchString.'&tmp=list');
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $content = \json_decode($response->getContent(), true);

        $translator = $this->getService(TranslatorInterface::class);
        $this->assertStringContainsString('s/contacts?search='.$searchString, (string) $content['newContent']);
        $this->assertStringContainsString($translator->trans('mautic.core.search.more', ['%count%' => 1]), (string) $content['newContent']);

        $crawler = new Crawler($content['newContent']);
        $this->assertCount(4, $crawler->filterXPath("//li[contains(@class, 'gsearch--results-item')]"));

        $searchString = 'client';
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action=globalSearch&global_search='.$searchString.'&tmp=list');
        $response = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $content = \json_decode($response->getContent(), true);

        $translator = $this->getService(TranslatorInterface::class);
        $this->assertStringContainsString('s/credentials?search='.$searchString, (string) $content['newContent']);
        $this->assertStringContainsString($translator->trans('mautic.core.search.more', ['%count%' => 1]), (string) $content['newContent']);

        $crawler = new Crawler($content['newContent']);
        $this->assertCount(4, $crawler->filterXPath("//li[contains(@class, 'gsearch--results-item')]"));
    }

    #[ResetDatabase]
    public function testDownloadIpLookupDataStoreError(): void
    {
        $configParams = $this->configParams;
        // Set up "old" auth.
        $configParams['ip_lookup_auth'] = '4545454:pass';

        $this->setUpSymfony($configParams);

        $user = $this->getService(UserRepository::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        $mockHandler = $this->getClientMockHandler();
        $mockHandler->append(
            function (RequestInterface $request): Response {
                $this->assertSame('GET', $request->getMethod());

                // Later check the logged/displayed URL has no auth details.
                $this->assertSame('https://123123:test@download.maxmind.com/geoip/databases/GeoLite2-City/download?suffix=tar.gz', (string) $request->getUri());

                return new Response(SymfonyResponse::HTTP_FORBIDDEN);
            }
        );

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(
            Request::METHOD_POST,
            '/s/ajax?action=downloadIpLookupDataStore',
            [
                'service' => 'maxmind_download',
                'auth'    => '123123:test',
            ]
        );
        $response = $this->client->getResponse();
        // Be aware the exception could be in mock handler expectations.
        $this->assertTrue($response->isOk());

        $content = \json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(2, $content, $response->getContent());
        $this->assertArrayHasKey('success', $content);
        $this->assertSame(0, $content['success']);
        $this->assertArrayHasKey('error', $content);
        // Check the logged/displayed URL has no auth details.
        $this->assertStringStartsWith('Automatically fetching the IP lookup data failed. Download https://download.maxmind.com/geoip/databases/GeoLite2-City/download?suffix=tar.gz, extract if necessary, and upload to', $content['error']);

        $this->assertCount(0, $mockHandler);
    }

    #[ResetDatabase]
    public function testGetIpLookupForm(): void
    {
        $configParams                   = $this->configParams;
        $configParams['ip_lookup_auth'] = '4545454:pass';

        $this->setUpSymfony($configParams);

        $user = $this->getService(UserRepository::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $user);
        $this->loginUser($user);

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action=getIpLookupForm&service=maxmind_download');
        $response = $this->client->getResponse();
        $this->assertTrue($response->isOk());

        $content = \json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(2, $content);
        $this->assertArrayHasKey('attribution', $content);
        $this->assertArrayHasKey('html', $content);
        $this->assertIsString($content['html']);
        $this->assertStringContainsString('ip_lookup_config', $content['html']);

        $this->assertStringNotContainsString('_token', $content['html']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function dataIpLookupAttribution(): iterable
    {
        yield 'translation key is translated' => ['ipwho', "<a href='https://www.ipwho.org/' target='_blank'>IPWho.org</a> offers free and paid lookup plans. API key required."];
        yield 'plain string is returned as is' => ['maxmind_download', new MaxmindDownloadLookup()->getAttribution()];
    }

    #[DataProvider('dataIpLookupAttribution')]
    public function testGetIpLookupFormAttribution(string $service, string $expectedAttribution): void
    {
        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/ajax?action=getIpLookupForm&service='.$service);
        $response = $this->client->getResponse();
        $this->assertTrue($response->isOk());

        $content = \json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame($expectedAttribution, $content['attribution']);
    }

    private function loginOtherUser(string $name): void
    {
        $this->client->request(Request::METHOD_GET, '/s/logout');
        $user = $this->getService(UserRepository::class)->findOneBy(['username' => $name]);
        $this->assertInstanceOf(User::class, $user);

        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', $name);
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');
    }

    /**
     * @param array<string, mixed> $userDetails
     */
    private function createUser(array $userDetails): User
    {
        $role = new Role();
        $role->setName($userDetails['role']['name']);
        $role->setIsAdmin(false);

        $this->em->persist($role);

        $this->createPermission($role, $userDetails['role']['perm'], $userDetails['role']['bitwise']);

        $user = new User();
        $user->setEmail($userDetails['email']);
        $user->setUsername($userDetails['user-name']);
        $user->setFirstName($userDetails['first-name']);
        $user->setLastName($userDetails['last-name']);
        $user->setRole($role);

        $hasher = $this->getService(PasswordHasherFactoryInterface::class)->getPasswordHasher($user);
        $user->setPassword($hasher->hash('Maut1cR0cks!'));

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function createPermission(Role $role, string $rawPermission, int $bitwise): void
    {
        $parts      = explode(':', $rawPermission);
        $permission = new Permission();
        $permission->setBundle($parts[0]);
        $permission->setName($parts[1]);
        $permission->setRole($role);
        $permission->setBitwise($bitwise);
        $this->em->persist($permission);
    }

    private static function createApiClient(string $name): Client
    {
        $apiClient = new Client();
        $apiClient->setName($name);
        $apiClient->setRedirectUris(['https://example.com/'.$name]);

        return $apiClient;
    }

    private static function createAsset(): Asset
    {
        $asset = new Asset();
        $asset->setTitle('Asset');
        $asset->setAlias('asset');

        return $asset;
    }

    private function createCampaign(): Campaign
    {
        $campaign = new Campaign();
        $campaign->setName('Campaign');

        return $campaign;
    }

    private function createMessage(): Message
    {
        $channel = new Channel();
        $channel->setChannel('email');
        $channel->setChannelId(12);
        $channel->setIsEnabled(true);

        $message = new Message();
        $message->setName('Marketing Message');
        $message->setDescription('random text string for description');
        $message->addChannel($channel);

        return $message;
    }

    private function createDynamicContent(): DynamicContent
    {
        $dwc = new DynamicContent();
        $dwc->setName('Dynamic Content');

        return $dwc;
    }

    private function createEmail(): Email
    {
        $email = new Email();
        $email->setName('Email');
        $email->setSubject('Subject');
        $email->setIsPublished(true);

        return $email;
    }

    private static function createForm(): Form
    {
        $form = new Form();
        $form->setName('Forms');
        $form->setAlias('form');

        return $form;
    }

    private function createLead(string $email = 'jon@example.com'): Lead
    {
        $lead = new Lead();
        $lead->setFirstname('John');
        $lead->setEmail($email);

        return $lead;
    }

    private function createCompany(): Company
    {
        $company = new Company();
        $company->setName('Mautic');

        return $company;
    }

    private function createSegment(): LeadList
    {
        $segment = new LeadList();
        $segment->setAlias('newsletter');
        $segment->setName('Newsletter');
        $segment->setPublicName('Newsletter');
        $segment->setFilters([]);

        return $segment;
    }

    private function createNotification(string $name, bool $isMobile = false): Notification
    {
        $notification = new Notification();
        $notification->setName($name);
        $notification->setHeading('Heading 1');
        $notification->setMessage('Message 1');
        $notification->setMobile($isMobile);

        return $notification;
    }

    private function createPage(): Page
    {
        $page = new Page();
        $page->setTitle('Landing Page');
        $page->setAlias('landing-page');

        return $page;
    }

    private function createPointAction(): Point
    {
        $pointAction = new Point();
        $pointAction->setName('Read email action');
        $pointAction->setDelta(1);
        $pointAction->setType('email.open');
        $pointAction->setProperties(['emails' => [1]]);

        return $pointAction;
    }

    private function createPointGroup(): Group
    {
        $pointGroup = new Group();
        $pointGroup->setName('New Group');

        return $pointGroup;
    }

    private function createPointTrigger(): Trigger
    {
        $pointTrigger = new Trigger();
        $pointTrigger->setName('Trigger');

        return $pointTrigger;
    }

    private function createReport(): Report
    {
        $report = new Report();
        $report->setName('Lead and points');
        $report->setSource('lead.pointlog');

        return $report;
    }

    private function createStage(): Stage
    {
        $stage = new Stage();
        $stage->setName('Stage');

        return $stage;
    }

    private function createFocus(string $name): Focus
    {
        $focus = new Focus();
        $focus->setName($name);
        $focus->setType('link');
        $focus->setStyle('modal');
        $focus->setProperties([
            'bar' => [
                'allow_hide' => 1,
                'push_page'  => 1,
                'sticky'     => 1,
                'size'       => 'large',
                'placement'  => 'top',
            ],
            'modal' => [
                'placement' => 'top',
            ],
            'notification' => [
                'placement' => 'top_left',
            ],
            'page'            => [],
            'animate'         => 0,
            'link_activation' => 1,
            'colors'          => [
                'primary'     => '4e5d9d',
                'text'        => '000000',
                'button'      => 'fdb933',
                'button_text' => 'ffffff',
            ],
            'content' => [
                'headline'        => null,
                'tagline'         => null,
                'link_text'       => null,
                'link_url'        => null,
                'link_new_window' => 1,
                'font'            => 'Arial, Helvetica, sans-serif',
                'css'             => null,
            ],
            'when'                  => 'immediately',
            'timeout'               => null,
            'frequency'             => 'everypage',
            'stop_after_conversion' => 1,
        ]);

        return $focus;
    }

    private function assertGlobalSearchNotResult(string $newContent): void
    {
        $this->assertMatchesRegularExpression(
            '/<div.*?>\s*'.
            '<div.*?>\n'.
            '\s*<span class="fs-16">Navigate<\/span>\n'.
            '\s*<kbd><i class="ri-arrow-up-line"><\/i><\/kbd>\n'.
            '\s*<kbd><i class="ri-arrow-down-line"><\/i><\/kbd>\n'.
            '\s*<span class="fs-16">or<\/span>\n'.
            '\s*<kbd>tab<\/kbd>\n'.
            '\s*<\/div>\n'.
            '\s*<div.*?>\n'.
            '\s*<span class="fs-16">Close<\/span>\n'.
            '\s*<kbd>esc<\/kbd>\n'.
            '\s*<\/div>\n'.
            '\s*<\/div>\n\n'.
            '<div id="globalSearchPanel">\n'. // Matches the search panel div
            '\s*<!-- No results message -->\n'. // Matches the "No results message" comment
            '\s*<div class="text-center text-secondary mt-12">\n'. // Matches the no-results div
            '\s*.*?\n'. // Matches random text inside the no-results div
            '\s*<\/div>\n'.
            '\s*<\/div>/s',
            $newContent
        );
    }
}
