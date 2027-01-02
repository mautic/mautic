<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Controller;

use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\ORMException;
use Doctrine\ORM\TransactionRequiredException;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\CoreBundle\Entity\AuditLogRepository;
use Mautic\CoreBundle\Entity\VariantEntityInterface;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Traits\ControllerTrait;
use Mautic\DynamicContentBundle\DynamicContent\TypeList;
use Mautic\DynamicContentBundle\Entity\DynamicContent;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\EmailBundle\Tests\Functional\Fixtures\EmailFixturesHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\ListLead;
use Mautic\ProjectBundle\Entity\Project;
use Mautic\UserBundle\Entity\Permission;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Field\ChoiceFormField;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\RouterInterface;

final class EmailControllerFunctionalTest extends MauticMysqlTestCase
{
    use ControllerTrait;

    private const SUBJECT_A      = 'Subject A';

    private const SUBJECT_B      = 'Subject B';

    private const SUBJECT_C      = 'Subject C';

    private const SEGMENT_B      = 'Segment B';

    private const CLICK_URL_LOW  = 'https://example.com/low';

    private const CLICK_URL_MID  = 'https://example.com/mid';

    private const CLICK_URL_HIGH = 'https://example.com/high';

    protected function setUp(): void
    {
        $this->configParams['legacy_builder_enabled'] = true;
        $this->configParams['disable_trackable_urls'] = false;
        $this->configParams['mailer_from_name']       = 'Mautic Admin';
        $this->configParams['mailer_from_email']      = 'admin@email.com';
        $this->configParams['mailer_custom_headers']  = ['x-global-custom-header' => 'value123'];
        $this->clientOptions                          = ['debug' => true];

        parent::setUp();
    }

    /**
     * Check if email contains correct values.
     */
    public function testViewEmail(): void
    {
        $email = $this->createEmail('ABC', 'template', 'list', 'blank', 'Test html');
        $email->setDateAdded(new \DateTime('2020-02-07 20:29:02'));
        $email->setDateModified(new \DateTime('2020-03-21 20:29:02'));
        $email->setCreatedByUser('Test User');

        $this->em->persist($email);
        $this->em->flush();
        $this->em->detach($email);

        $this->client->request('GET', '/s/emails');
        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful('Return code must be 200');
        $this->assertStringContainsString('February 7, 2020', (string) $clientResponse->getContent());
        $this->assertStringContainsString('March 21, 2020', (string) $clientResponse->getContent());
        $this->assertStringContainsString('Test User', (string) $clientResponse->getContent());

        $urlAlias   = 'emails';
        $routeAlias = 'email';
        $column     = 'dateModified';
        $column2    = 'name';
        $tableAlias = 'e.';

        $this->getControllerColumnTests($urlAlias, $routeAlias, $column, $tableAlias, $column2);
    }

    /**
     * Filtering should return status code 200.
     */
    public function testIndexActionWhenFiltering(): void
    {
        $this->client->request('GET', '/s/emails?search=has%3Aresults&tmpl=list');
        $this->assertResponseIsSuccessful();
    }

    public function testIndexActionFiltersEmailsBySegmentAliasQuickFilter(): void
    {
        $segmentPeople = $this->createSegment('People', 'people');
        $segmentOther  = $this->createSegment('Other', 'other');

        $matchingEmail    = $this->createEmail('Email For People', self::SUBJECT_A, 'list', 'blank', 'Test html', $segmentPeople);
        $nonMatchingEmail = $this->createEmail('Email For Other', self::SUBJECT_B, 'list', 'blank', 'Test html', $segmentOther);

        $this->em->flush();

        $this->client->xmlHttpRequest(
            Request::METHOD_GET,
            '/s/emails',
            [
                'search'  => 'list:people',
                'filters' => json_encode(['list:people']),
                'tmpl'    => 'list',
            ]
        );

        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $response = json_decode($clientResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringContainsString($matchingEmail->getName(), (string) $response['newContent']);
        $this->assertStringNotContainsString($nonMatchingEmail->getName(), (string) $response['newContent']);
        $this->assertStringNotContainsString('No Results Found', (string) $response['newContent']);
    }

    public function testIndexActionFiltersEmailsByCategoryAndThemeQuickFilters(): void
    {
        $matchingCategory    = $this->createCategory('Marketing Emails', 'marketing-emails', 'email');
        $nonMatchingCategory = $this->createCategory('Transactional Emails', 'transactional-emails', 'email');
        $this->em->flush();

        $matchingEmail = $this->createEmail('Blank Marketing Email', self::SUBJECT_A, 'template', 'blank', 'Test html');
        $matchingEmail->setCategory($matchingCategory);

        $nonMatchingThemeEmail = $this->createEmail('Builder Marketing Email', self::SUBJECT_B, 'template', 'brienz', 'Test html');
        $nonMatchingThemeEmail->setCategory($matchingCategory);

        $nonMatchingCategoryEmail = $this->createEmail('Blank Transactional Email', self::SUBJECT_C, 'template', 'blank', 'Test html');
        $nonMatchingCategoryEmail->setCategory($nonMatchingCategory);

        $this->em->flush();

        $this->client->xmlHttpRequest(
            Request::METHOD_GET,
            '/s/emails',
            [
                'search'  => sprintf('category:%d theme:blank', $matchingCategory->getId()),
                'filters' => json_encode([sprintf('category:%d', $matchingCategory->getId()), 'theme:blank']),
                'tmpl'    => 'list',
            ]
        );

        $clientResponse = $this->client->getResponse();
        $this->assertResponseIsSuccessful();

        $response = json_decode($clientResponse->getContent(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringContainsString($matchingEmail->getName(), (string) $response['newContent']);
        $this->assertStringNotContainsString($nonMatchingThemeEmail->getName(), (string) $response['newContent']);
        $this->assertStringNotContainsString($nonMatchingCategoryEmail->getName(), (string) $response['newContent']);
        $this->assertStringNotContainsString('No Results Found', (string) $response['newContent']);
    }

    public function testIndexActionHandlesEmptyQuickFiltersPayload(): void
    {
        $this->client->xmlHttpRequest(
            Request::METHOD_GET,
            '/s/emails',
            [
                'search'  => '',
                'filters' => json_encode([]),
                'tmpl'    => 'list',
            ]
        );

        $this->client->getResponse();
        $this->assertResponseIsSuccessful();
    }

    /**
     * Ensure there is no query for DNC reasons if there are no contacts who received the email
     * because it loads the whole DNC table if no contact IDs are provided. It can lead to
     * memory limit error if the DNC table is big.
     *
     * @throws ORMException
     * @throws OptimisticLockException
     */
    public function testProfileEmailDetailPageForUnsentEmail(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');
        $email   = $this->createEmail('Email A', 'Email A Subject', 'list', 'blank', 'Test html', $segment);
        $this->em->flush();

        $this->client->enableProfiler();
        $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}");

        $profile = $this->client->getProfile();

        /** @var DoctrineDataCollector $dbCollector */
        $dbCollector = $profile->getCollector('db');
        $queries     = $dbCollector->getQueries();
        $prefix      = self::getContainer()->getParameter('mautic.db_table_prefix');

        $dncQueries = array_filter(
            $queries['default'],
            fn (array $query): bool => "SELECT l.id, dnc.reason FROM {$prefix}lead_donotcontact dnc LEFT JOIN {$prefix}leads l ON l.id = dnc.lead_id WHERE dnc.channel = :channel" === $query['sql']
        );

        $this->assertCount(0, $dncQueries);
    }

    /**
     * On the other hand there should be the query for DNC reasons if there are contacts who received the email.
     *
     * @throws ORMException
     * @throws OptimisticLockException
     */
    public function testProfileEmailDetailPageForSentEmail(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');
        $email   = $this->createEmail('Email A', 'Email A Subject', 'list', 'blank', 'Test html', $segment);
        $contact = new Lead();
        $contact->setEmail('john@doe.email');
        $emailStat = new Stat();
        $emailStat->setEmail($email);
        $emailStat->setLead($contact);
        $emailStat->setEmailAddress($contact->getEmail());
        $emailStat->setDateSent(new \DateTime());
        $this->em->persist($segment);
        $this->em->persist($email);
        $this->em->persist($contact);
        $this->em->persist($emailStat);
        $this->em->flush();

        $this->client->enableProfiler();
        $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}");

        $profile = $this->client->getProfile();

        /** @var DoctrineDataCollector $dbCollector */
        $dbCollector = $profile->getCollector('db');
        $queries     = $dbCollector->getQueries();
        $prefix      = self::getContainer()->getParameter('mautic.db_table_prefix');

        $dncQueries = array_filter(
            $queries['default'],
            fn (array $query): bool => "SELECT l.id, dnc.reason FROM {$prefix}lead_donotcontact dnc LEFT JOIN {$prefix}leads l ON l.id = dnc.lead_id WHERE (dnc.channel = ?) AND (l.id IN (?))" === $query['sql']
        );

        $this->assertCount(1, $dncQueries, 'DNC query not found. '.var_export(array_map(fn (array $query) => $query['sql'], $queries['default']), true));
    }

    public function testEmailDetailPageForDisabledSendButton(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');
        $email   = $this->createEmail('Email A', self::SUBJECT_A, 'list', 'blank', 'test html', $segment);
        $email->setPublishUp(new \DateTime('now -1 hour'));
        $this->em->persist($email);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}");
        $html    = $crawler->filterXPath('//*[@id="toolbar"]')->html();
        $this->assertStringContainsString('Email is sending in the background', $html, $html);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails');
        $html    = $crawler->filter('.email-list > tbody > tr:nth-child(1) > td:nth-child(1)')->html();
        $this->assertStringContainsString('Email is sending in the background', $html, $html);

        $email->setPublishUp(new \DateTime('now +1 hour'));
        $this->em->persist($email);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}");
        $html    = $crawler->filterXPath('//*[@id="toolbar"]')->html();
        $this->assertStringNotContainsString('Email is sending in the background', $html, $html);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails');
        $html    = $crawler->filter('.email-list > tbody > tr:nth-child(1) > td:nth-child(1)')->html();
        $this->assertStringNotContainsString('Email is sending in the background', $html, $html);

        $email->setPublishUp(null);
        $this->em->persist($email);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}");
        $html    = $crawler->filterXPath('//*[@id="toolbar"]')->html();
        $this->assertStringNotContainsString('disabled', $html, $html);
    }

    public function testEmailListOffersSendExampleWithoutOpeningTheDetail(): void
    {
        $email = $this->createEmail('Automation test email', self::SUBJECT_A, 'template', 'blank', 'test html');
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails');
        $button  = $crawler->filter("#row_email_{$email->getId()} a[href=\"/s/emails/sendExample/{$email->getId()}\"]");

        $this->assertCount(1, $button);
        $this->assertSame('ajaxmodal', $button->attr('data-toggle'));
        $this->assertSame('Send example', trim($button->text()));
    }

    public function testEmailDetailPageForListEmailShowsScheduleButton(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');
        $email   = $this->createEmail('Email A', 'Subject A', 'list', 'blank', 'test html', $segment);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}");
        $html    = $crawler->filterXPath('//*[@id="toolbar"]')->html();

        $this->assertStringContainsString('aria-label="Schedule"', $html, $html);
        $this->assertStringContainsString("/s/emails/scheduleSend/{$email->getId()}", $html, $html);
        $this->assertStringContainsString('data-header="Schedule"', $html, $html);
    }

    public function testEmailDetailClickCountsCanBeSortedByClicks(): void
    {
        $email = $this->createEmail('Email A', 'Subject A', 'list', 'blank', 'test html');
        $this->em->flush();

        $fixtures = new EmailFixturesHelper($this->em);
        $fixtures->createEmailLink(self::CLICK_URL_LOW, $email->getId(), 1, 1);
        $fixtures->createEmailLink(self::CLICK_URL_HIGH, $email->getId(), 5, 1);
        $fixtures->createEmailLink(self::CLICK_URL_MID, $email->getId(), 3, 1);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}");
        $this->assertResponseIsSuccessful();
        $this->assertGreaterThan(0, $crawler->filter('.click-list thead th[scope="col"]')->count());

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}?name=email.clicks&orderby=t.hits");
        $this->assertResponseIsSuccessful();
        $this->assertSame([
            self::CLICK_URL_HIGH,
            self::CLICK_URL_MID,
            self::CLICK_URL_LOW,
        ], $this->getClickCountUrls($crawler));

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}?tmpl=click_counts&name=email.clicks&orderby=t.hits");
        $this->assertResponseIsSuccessful();
        $this->assertSame([
            self::CLICK_URL_LOW,
            self::CLICK_URL_MID,
            self::CLICK_URL_HIGH,
        ], $this->getClickCountUrls($crawler));
    }

    /**
     * @throws ORMException
     * @throws OptimisticLockException
     */
    public function testSegmentEmailTranslationLookUp(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');
        $email   = $this->createEmail('Email A', 'Email A Subject', 'list', 'blank', 'Test html', $segment);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $html    = $crawler->filterXPath("//select[@id='emailform_segmentTranslationParent']//optgroup")->html();
        $this->assertSame('<option value="'.$email->getId().'">'.$email->getName().' ('.$email->getId().')</option>', trim($html));
    }

    public function testSegmentEmailVariationChildrenParents(): void
    {
        $segment         = $this->createSegment('Segment A', 'segment-a');
        $emailGrandPah   = $this->createEmail('Email A', self::SUBJECT_A, 'list', 'blank', 'test html', $segment);
        $this->em->persist($emailGrandPah);
        $this->em->flush();

        $emailParent = $this->createEmail('Email B', self::SUBJECT_B, 'list', 'blank', 'test html', $segment);
        $emailParent->setVariantParent($emailGrandPah);
        $this->em->persist($emailParent);
        $emailGrandPah->addVariantChild($emailParent);
        $this->em->flush();

        $emailChild = $this->createEmail('Email C', self::SUBJECT_C, 'list', 'blank', 'test html', $segment);
        $emailChild->setVariantParent($emailParent);
        $this->em->persist($emailChild);
        $emailParent->addVariantChild($emailChild);
        $this->em->persist($emailChild);
        $this->em->flush();

        $crawler   = $this->client->request(Request::METHOD_GET, '/s/emails');
        $emailRows = $crawler->filter('.email-list > tbody > tr');

        // Find rows by email name to avoid relying on table order
        $emailARow = null;
        $emailBRow = null;
        $emailCRow = null;

        foreach ($emailRows as $row) {
            $rowCrawler = new Crawler($row);
            $html       = $rowCrawler->html();

            if (str_contains($html, 'Email A')) {
                $emailARow = $html;
            } elseif (str_contains($html, 'Email B')) {
                $emailBRow = $html;
            } elseif (str_contains($html, 'Email C')) {
                $emailCRow = $html;
            }
        }

        $this->assertNotNull($emailARow, 'Could not find Email A row');
        $this->assertNotNull($emailBRow, 'Could not find Email B row');
        $this->assertNotNull($emailCRow, 'Could not find Email C row');

        // Email C (child) - should have A/B variant icon only
        $this->assertStringContainsString('ri-a-b fs-14', $emailCRow);
        $this->assertStringContainsString('Is A/B variant', $emailCRow);

        // Email B (parent) - should have both A/B variant icon AND organization chart icon
        $this->assertStringContainsString('ri-a-b fs-14', $emailBRow);
        $this->assertStringContainsString('Is A/B variant', $emailBRow);
        $this->assertStringContainsString('ri-organization-chart', $emailBRow);
        $this->assertStringContainsString('Has A/B tests', $emailBRow);

        // Email A (grandparent) - should have organization chart icon only
        $this->assertStringContainsString('Has A/B tests', $emailARow);
        $this->assertStringContainsString('ri-organization-chart', $emailARow);
    }

    #[DataProvider('provideHtmlForEmailTracking')]
    public function testSegmentEmailSend(string $htmlContent, bool $singleOrDoubleQuotes): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');
        $email   = $this->createEmail('Email A', self::SUBJECT_A, 'list', 'blank', $htmlContent, $segment);

        $this->addContactsToSegment($segment, ['contact@one.email', 'contact@two.email']);
        $this->em->flush();

        $this->sendBatchEmail($email);

        $email = self::getMailerMessage();
        $this->assertInstanceOf(MauticMessage::class, $email);

        $quote = $singleOrDoubleQuotes ? '\'' : '"';
        // The order of the recipients is not guaranteed, so we need to check both possibilities.
        $this->assertSame('Subject A', $email->getSubject());
        $this->assertMatchesRegularExpression('#Ahoy <i>contact@(one|two)\.email</i><a href='.$quote.'(?:\R|)https://localhost/r/[a-z0-9]+\?ct=[a-zA-Z0-9%]+(?:\R|)'.$quote.'>Mautic</a><img height="1" width="1" src="https://localhost/email/[a-z0-9]+\.gif\?ct=[^"]+" alt="" />#', $email->getHtmlBody());
        $this->assertMatchesRegularExpression('#Ahoy _contact@(one|two).email_#', $email->getTextBody()); // Are the underscores expected?
        $this->assertCount(1, $email->getFrom());
        $this->assertSame($this->configParams['mailer_from_name'], $email->getFrom()[0]->getName());
        $this->assertSame($this->configParams['mailer_from_email'], $email->getFrom()[0]->getAddress());
        $this->assertCount(1, $email->getTo());
        $this->assertSame('', $email->getTo()[0]->getName());
        $this->assertMatchesRegularExpression('#contact@(one|two).email#', $email->getTo()[0]->getAddress());
        $this->assertCount(1, $email->getReplyTo());
        $this->assertSame('', $email->getReplyTo()[0]->getName());
        $this->assertSame($this->configParams['mailer_from_email'], $email->getReplyTo()[0]->getAddress());
        $this->assertSame('value123', $email->getHeaders()->get('x-global-custom-header')->getBody());
    }

    public function testSegmentEmailTranslationChildrenParents(): void
    {
        $segment         = $this->createSegment('Segment A', 'segment-a');
        $emailGrandPah   = $this->createEmail('Email A', self::SUBJECT_A, 'list', 'blank', 'test html', $segment);
        $this->em->persist($emailGrandPah);
        $this->em->flush();

        $emailParent = $this->createEmail('Email B', self::SUBJECT_B, 'list', 'blank', 'test html', $segment);
        $emailParent->setTranslationParent($emailGrandPah);
        $this->em->persist($emailParent);
        $emailGrandPah->addTranslationChild($emailParent);
        $this->em->flush();

        $emailChild = $this->createEmail('Email C', self::SUBJECT_C, 'list', 'blank', 'test html', $segment);
        $emailChild->setTranslationParent($emailParent);
        $this->em->persist($emailChild);
        $emailParent->addTranslationChild($emailChild);
        $this->em->persist($emailChild);
        $this->em->flush();

        $crawler      = $this->client->request(Request::METHOD_GET, '/s/emails');
        $iconNodes1   = $crawler->filter('.email-list .ri-translate.fs-14');
        $this->assertGreaterThanOrEqual(2, $iconNodes1->count(), 'Translate icon not found in the email list rows.');

        $iconNodes2 = $crawler->filter('.email-list .ri-translate-2');
        $this->assertGreaterThanOrEqual(1, $iconNodes2->count(), 'Translate icon not found in the email list rows.');
    }

    public static function provideHtmlForEmailTracking(): \Generator
    {
        $variantQuotes   = ['single quote' => "'", 'double quote' => '"'];
        $variantSpaces   = ['no space' => '$', 'start space' => ' $', 'end space' => '$ ', 'both spaces' => ' $ '];
        $variantNewlines = ['no newlines' => '$', 'start \r\n' => "\r\n$", 'end \r\n' => "$\r\n", 'both \r\n' => "\r\n$\r\n", 'start \n' => "\n$", 'end \n' => "$\n", 'both \n' => "\n$\n"];

        foreach ($variantQuotes as $quotesName => $variantQuote) {
            foreach ($variantSpaces as $spaceName => $variantSpace) {
                foreach ($variantNewlines as $newLineName => $variantNewline) {
                    $href = $variantQuote
                        .str_replace('$', str_replace('$', 'https://mautic.org', $variantSpace), $variantNewline)
                        .$variantQuote;

                    yield $quotesName.', '.$spaceName.', '.$newLineName => [
                        'Ahoy <i>{contactfield=email}</i><a href='.$href.'>Mautic</a>',
                        'single quote' === $quotesName,
                    ];
                }
            }
        }
    }

    public function testSegmentEmailSendWithAdvancedOptions(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');
        $email   = $this->createEmail('Email A', self::SUBJECT_A, 'list', 'blank', 'Ahoy <i>{contactfield=email}</i><a href="https://mautic.org">Mautic</a>', $segment);
        $email->setPlainText('Dear {contactfield=email}');
        $email->setFromAddress('custom@from.address');
        $email->setFromName('Custom From Name');
        $email->setReplyToAddress('custom@replyto.address');
        $email->setBccAddress('custom@bcc.address');
        $email->setHeaders(['x-global-custom-header' => 'value123 overridden']);
        $email->setUtmTags(
            [
                'utmSource'   => 'utmSourceA',
                'utmMedium'   => 'utmMediumA',
                'utmCampaign' => 'utmCampaignA',
                'utmContent'  => 'utmContentA',
            ]
        );

        $this->addContactsToSegment($segment, ['contact@one.email', 'contact@two.email']);
        $this->em->persist($segment);
        $this->em->persist($email);
        $this->em->flush();

        $this->sendBatchEmail($email);

        $email = $this->getMailerMessage();
        $this->assertInstanceOf(MauticMessage::class, $email);

        // The order of the recipients is not guaranteed, so we need to check both possibilities.
        $this->assertSame('Subject A', $email->getSubject());
        $this->assertMatchesRegularExpression('#Ahoy <i>contact@(one|two)\.email<\/i><a href="https:\/\/localhost\/r\/[a-z0-9]+\?ct=[a-zA-Z0-9%]+&utm_source=utmSourceA&utm_medium=utmMediumA&utm_campaign=utmCampaignA&utm_content=utmContentA">Mautic<\/a><img height="1" width="1" src="https:\/\/localhost\/email\/[a-z0-9]+\.gif\?ct=[^"]+" alt="" \/>#', $email->getHtmlBody());
        $this->assertMatchesRegularExpression('#Dear contact@(one|two).email#', $email->getTextBody());
        $this->assertCount(1, $email->getFrom());
        $this->assertSame('Custom From Name', $email->getFrom()[0]->getName());
        $this->assertSame('custom@from.address', $email->getFrom()[0]->getAddress());
        $this->assertCount(1, $email->getTo());
        $this->assertSame('', $email->getTo()[0]->getName());
        $this->assertMatchesRegularExpression('#contact@(one|two).email#', $email->getTo()[0]->getAddress());
        $this->assertCount(1, $email->getReplyTo());
        $this->assertSame('', $email->getReplyTo()[0]->getName());
        $this->assertSame('custom@replyto.address', $email->getReplyTo()[0]->getAddress());
        $this->assertSame('value123', $email->getHeaders()->get('x-global-custom-header')->getBody());
    }

    public function testSegmentEmailSendWithTokenInFromAddress(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');
        $email   = $this->createEmail('Email A', self::SUBJECT_A, 'list', 'blank', 'Ahoy <i>{contactfield=email}</i><a href="https://mautic.org">Mautic</a>', $segment);
        $email->setPlainText('Dear {contactfield=email}');
        $email->setFromAddress('{contactfield=address2}');
        $email->setFromName('{contactfield=address1}');
        $email->setReplyToAddress('custom@replyto.address');

        $this->addContactsToSegment(
            $segment,
            ['contact@one.email', 'contact@two.email'],
            function (Lead $contact, string $emailAddress): void {
                $contact->setAddress1('address1 name for '.$emailAddress);
                $contact->setAddress2('address2+'.$emailAddress);
            }
        );

        $this->em->persist($segment);
        $this->em->persist($email);
        $this->em->flush();

        $this->sendBatchEmail($email, 2, 10, true);

        /** @var MauticMessage[] $messages */
        $messages   = self::getMailerMessages();
        $messageOne = array_values(array_filter($messages, fn (MauticMessage $message): bool => 'contact@one.email' === $message->getTo()[0]->getAddress()))[0];
        $messageTwo = array_values(array_filter($messages, fn (MauticMessage $message): bool => 'contact@two.email' === $message->getTo()[0]->getAddress()))[0];

        $this->assertSame('Subject A', $messageOne->getSubject());
        $this->assertMatchesRegularExpression('#Ahoy <i>contact@one\.email<\/i><a href="https:\/\/localhost\/r\/[a-z0-9]+\?ct=[a-zA-Z0-9%]+">Mautic<\/a><img height="1" width="1" src="https:\/\/localhost\/email\/[a-z0-9]+\.gif\?ct=[^"]+" alt="" \/>#', $messageOne->getHtmlBody());
        $this->assertSame('Dear contact@one.email', $messageOne->getTextBody());
        $this->assertCount(1, $messageOne->getFrom());
        $this->assertSame('address1 name for contact@one.email', $messageOne->getFrom()[0]->getName());
        $this->assertSame('address2+contact@one.email', $messageOne->getFrom()[0]->getAddress());
        $this->assertCount(1, $messageOne->getTo());
        $this->assertSame('', $messageOne->getTo()[0]->getName());
        $this->assertSame('contact@one.email', $messageOne->getTo()[0]->getAddress());
        $this->assertCount(1, $messageOne->getReplyTo());
        $this->assertSame('', $messageOne->getReplyTo()[0]->getName());
        $this->assertSame('custom@replyto.address', $messageOne->getReplyTo()[0]->getAddress());
        $this->assertSame('value123', $messageOne->getHeaders()->get('x-global-custom-header')->getBody());

        $this->assertSame('Subject A', $messageTwo->getSubject());
        $this->assertMatchesRegularExpression('#Ahoy <i>contact@two\.email<\/i><a href="https:\/\/localhost\/r\/[a-z0-9]+\?ct=[a-zA-Z0-9%]+">Mautic<\/a><img height="1" width="1" src="https:\/\/localhost\/email\/[a-z0-9]+\.gif\?ct=[^"]+" alt="" \/>#', $messageTwo->getHtmlBody());
        $this->assertSame('Dear contact@two.email', $messageTwo->getTextBody());
        $this->assertCount(1, $messageTwo->getFrom());
        $this->assertSame('address1 name for contact@two.email', $messageTwo->getFrom()[0]->getName());
        $this->assertSame('address2+contact@two.email', $messageTwo->getFrom()[0]->getAddress());
        $this->assertCount(1, $messageTwo->getTo());
        $this->assertSame('', $messageTwo->getTo()[0]->getName());
        $this->assertSame('contact@two.email', $messageTwo->getTo()[0]->getAddress());
        $this->assertCount(1, $messageTwo->getReplyTo());
        $this->assertSame('', $messageTwo->getReplyTo()[0]->getName());
        $this->assertSame('custom@replyto.address', $messageTwo->getReplyTo()[0]->getAddress());
        $this->assertSame('value123', $messageTwo->getHeaders()->get('x-global-custom-header')->getBody());
    }

    public function testCloneAction(): void
    {
        $segment = $this->createSegment(self::SEGMENT_B, 'segment-B');
        $email   = $this->createEmail('Email B', 'Email B Subject', 'list', 'blank', 'Test html', $segment);
        $this->em->flush();

        // request for email clone
        $crawler        = $this->client->request(Request::METHOD_GET, "/s/emails/clone/{$email->getId()}");
        $buttonCrawler  =  $crawler->selectButton('Save & Close');
        $form           = $buttonCrawler->form();
        $form['emailform[emailType]']->setValue('list');
        $form['emailform[subject]']->setValue('Email B Subject clone');
        $form['emailform[name]']->setValue('Email B clone');
        $form['emailform[isPublished]']->setValue('1');

        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        $emails = $this->em->getRepository(Email::class)->findBy([], ['id' => 'ASC']);
        $this->assertCount(2, $emails);

        $firstEmail  = $emails[0];
        $secondEmail = $emails[1];

        $this->assertSame($email->getId(), $firstEmail->getId());
        $this->assertNotSame($email->getId(), $secondEmail->getId());
        $this->assertEquals('list', $secondEmail->getEmailType());
        $this->assertEquals('Email B Subject', $firstEmail->getSubject());
        $this->assertEquals('Email B', $firstEmail->getName());
        $this->assertEquals('Email B Subject clone', $secondEmail->getSubject());
        $this->assertEquals('Email B clone', $secondEmail->getName());
        $this->assertEquals('Test html', $secondEmail->getCustomHtml());
    }

    public function testNewVariantDefaultWeightIsNotInheritedFromParent(): void
    {
        $segment = $this->createSegment('Variant default segment', 'variant-default-segment');
        $parent  = $this->createEmail('Variant default parent', 'Variant default parent subject', 'list', 'blank', 'Parent html', $segment, ['weight' => 10, 'winnerCriteria' => 'email.openrate']);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/abtest/'.$parent->getId());
        $this->assertResponseIsSuccessful();

        $weight = $crawler->filter('input[type="range"][name="emailform[variantSettings][weight]"]');
        $this->assertCount(1, $weight);
        $this->assertSame('50', $weight->attr('value'));
    }

    public function testAddVariantLinkOnAbTestDetailsOpensTheVariantForm(): void
    {
        $segment = $this->createSegment('Add variant segment', 'add-variant-segment');
        $parent  = $this->createEmail('Add variant parent', 'Add variant parent subject', 'list', 'blank', 'Parent html', $segment, [
            'enableAbTest'    => true,
            'totalWeight'     => 20,
            'winnerCriteria'  => 'email.openrate',
            'sendWinnerDelay' => 24,
        ]);
        $variant = $this->createEmail('Add variant child', 'Add variant child subject', 'list', 'blank', 'Child html', $segment);
        $variant->setVariantParent($parent);
        $variant->setVariantSettings(['winnerCriteria' => 'email.openrate']);
        $parent->addVariantChild($variant);
        $this->em->persist($parent);
        $this->em->persist($variant);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/view/'.$parent->getId());
        $this->assertResponseIsSuccessful();

        $addVariantLink = $crawler->filter('.abtest-sidebar-actions a')->reduce(
            fn (Crawler $link): bool => str_contains($link->text(), 'Add variant')
        );
        $this->assertCount(1, $addVariantLink);

        $this->client->request(Request::METHOD_GET, $addVariantLink->attr('href'));
        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $this->client->getCrawler()->filter('input[type="range"][name="emailform[variantSettings][weight]"]'));
    }

    public function testEmailVariantWeightIsVisibleAndEditable(): void
    {
        $segment = $this->createSegment('Variant weight segment', 'variant-weight-segment');
        $parent  = $this->createEmail('Variant weight parent', 'Variant weight parent subject', 'list', 'blank', 'Parent html', $segment);
        $variant = $this->createEmail('Variant weight child', 'Variant weight child subject', 'list', 'blank', 'Child html', $segment);
        $variant->setVariantParent($parent);
        $variant->setVariantSettings(['winnerCriteria' => 'email.openrate']);
        $parent->addVariantChild($variant);
        $this->em->persist($parent);
        $this->em->persist($variant);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/edit/'.$variant->getId());
        $this->assertResponseIsSuccessful();

        $weight = $crawler->filter('input[type="range"][name="emailform[variantSettings][weight]"]');
        $this->assertCount(1, $weight);
        $this->assertSame('50', $weight->attr('value'));
        $this->assertCount(1, $crawler->filter('label[for="'.$weight->attr('id').'"]'));

        $form = $crawler->selectButton('Save & Close')->form();
        $form['emailform[variantSettings][weight]']->setValue('30');
        $this->client->submit($form);
        $this->em->clear();

        $savedVariant = $this->em->getRepository(Email::class)->find($variant->getId());
        $this->assertInstanceOf(Email::class, $savedVariant);
        $this->assertSame(30, $savedVariant->getVariantSettings()['weight']);

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/edit/'.$variant->getId());
        $this->assertResponseIsSuccessful();
        $this->assertSame('30', $crawler->filter('input[type="range"][name="emailform[variantSettings][weight]"]')->attr('value'));
    }

    public function testCloneWithTranslationsAndVariantsAction(): void
    {
        $segment = $this->createSegment('Segment C', 'segment-C');

        $parent = $this->createEmail('Parent email', 'Parent subject', 'list', 'blank', 'Parent html', $segment);
        $parent->setLanguage('en_US');
        $parent->setIsPublished(true);

        $translation = $this->createEmail('Parent French', 'French subject', 'list', 'blank', 'French html', $segment);
        $translation->setLanguage('fr_FR');
        $translation->setTranslationParent($parent);
        $parent->addTranslationChild($translation);

        $variantSettings = ['weight' => 50, 'winnerCriteria' => 'email.openrate'];
        $variant         = $this->createEmail(
            'Variant email',
            'Variant subject',
            'list',
            'blank',
            'Variant html',
            $segment
        );
        $variant->setLanguage('en_US');
        $variant->setVariantParent($parent);
        $variant->setVariantSettings($variantSettings);
        $parent->addVariantChild($variant);

        $variantTranslation = $this->createEmail(
            'Variant French',
            'Variant French subject',
            'list',
            'blank',
            'Variant French html',
            $segment
        );
        $variantTranslation->setLanguage('fr_FR');
        $variantTranslation->setTranslationParent($variant);
        $variant->addTranslationChild($variantTranslation);

        $this->em->flush();

        $this->client->request(Request::METHOD_GET, "/s/emails/view/{$parent->getId()}");
        $this->assertStringContainsString(
            "/s/emails/cloneWithTranslations/{$parent->getId()}",
            (string) $this->client->getResponse()->getContent()
        );
        $this->assertStringContainsString('Clone with translations and variants', (string) $this->client->getResponse()->getContent());

        $this->setCsrfHeader();
        $this->client->xmlHttpRequest(
            Request::METHOD_POST,
            "/s/emails/cloneWithTranslations/{$parent->getId()}",
        );
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $emailRepository = $this->em->getRepository(Email::class);
        $emails          = $emailRepository->findBy([], ['id' => 'ASC']);

        $this->assertCount(8, $emails);

        $clonedParent             = $emailRepository->findOneBy(['name' => 'Parent email (copy)']);
        $clonedTranslation        = $emailRepository->findOneBy(['name' => 'Parent French (copy)']);
        $clonedVariant            = $emailRepository->findOneBy(['name' => 'Variant email (copy)']);
        $clonedVariantTranslation = $emailRepository->findOneBy(['name' => 'Variant French (copy)']);

        $this->assertInstanceOf(Email::class, $clonedParent);
        $this->assertInstanceOf(Email::class, $clonedTranslation);
        $this->assertInstanceOf(Email::class, $clonedVariant);
        $this->assertInstanceOf(Email::class, $clonedVariantTranslation);

        $this->assertSame('list', $clonedParent->getEmailType());
        $this->assertFalse($clonedParent->isPublished(false));
        $this->assertSame(0, $clonedParent->getSentCount());
        $this->assertSame('Parent html', $clonedParent->getCustomHtml());
        $this->assertCount(1, $clonedParent->getLists());

        $this->assertSame($clonedParent->getId(), $clonedTranslation->getTranslationParent()->getId());
        $this->assertSame('fr_FR', $clonedTranslation->getLanguage());
        $this->assertSame('French html', $clonedTranslation->getCustomHtml());

        $this->assertSame($clonedParent->getId(), $clonedVariant->getVariantParent()->getId());
        $this->assertSame($variantSettings, $clonedVariant->getVariantSettings());
        $this->assertSame('Variant html', $clonedVariant->getCustomHtml());

        $this->assertSame($clonedVariant->getId(), $clonedVariantTranslation->getTranslationParent()->getId());
        $this->assertSame('fr_FR', $clonedVariantTranslation->getLanguage());
        $this->assertSame('Variant French html', $clonedVariantTranslation->getCustomHtml());
    }

    public function testEmailDetailsPageShouldNotHavePendingCount(): void
    {
        $segment = $this->createSegment('Test Segment A', 'test-segment-a');
        $email   = $this->createEmail('Test Email C', 'Test Email C Subject', 'list', 'blank', 'Test html', $segment);
        $this->em->flush();

        $this->client->enableProfiler();
        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}");

        // checking if pending count is removed from details page ui
        $emailDetailsContainer = trim($crawler->filter('#email-details')->filter('tbody')->text());
        $this->assertStringNotContainsString('Pending', $emailDetailsContainer);

        $profile = $this->client->getProfile();

        /** @var DoctrineDataCollector $dbCollector */
        $dbCollector = $profile->getCollector('db');
        $queries     = $dbCollector->getQueries();
        $prefix      = self::getContainer()->getParameter('mautic.db_table_prefix');

        $pendingCountQuery = array_filter(
            $queries['default'],
            fn (array $query): bool => $query['sql'] === "SELECT count(*) as count FROM {$prefix}leads l WHERE (EXISTS (SELECT null FROM {$prefix}lead_lists_leads ll WHERE (ll.lead_id = l.id) AND (ll.leadlist_id IN ({$segment->getId()})) AND (ll.manually_removed = :false))) AND (NOT EXISTS (SELECT null FROM {$prefix}lead_donotcontact dnc WHERE (dnc.lead_id = l.id) AND (dnc.channel = 'email'))) AND (NOT EXISTS (SELECT null FROM {$prefix}email_stats stat WHERE (stat.lead_id = l.id) AND (stat.email_id IN ({$email->getId()})))) AND (NOT EXISTS (SELECT null FROM {$prefix}message_queue mq WHERE (mq.lead_id = l.id) AND (mq.status <> 'sent') AND (mq.channel = 'email') AND (mq.channel_id IN ({$email->getId()})))) AND ((l.email IS NOT NULL) AND (l.email <> ''))"
        );

        $this->assertCount(0, $pendingCountQuery);
    }

    #[DataProvider('segmentViewPermissionProvider')]
    public function testSegmentEmailDetailsShowSegmentsBasedOnViewPermission(bool $canViewSegments): void
    {
        $firstSegment  = $this->createSegment('Segment A', 'segment-a');
        $secondSegment = $this->createSegment(self::SEGMENT_B, 'segment-b');
        $email         = $this->createEmail('Email A', 'Subject A', 'list', 'blank', 'Test html', $firstSegment);
        $email->addList($secondSegment);
        $this->em->flush();

        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'sales']);
        $this->assertInstanceOf(User::class, $user);

        foreach ($user->getRole()->getPermissions() as $permission) {
            $user->getRole()->removePermission($permission);
            $this->em->remove($permission);
        }

        $this->addPermission($user->getRole(), 'email', 'emails', 6);
        if ($canViewSegments) {
            $this->addPermission($user->getRole(), 'lead', 'lists', 6);
        }
        $this->em->flush();
        $this->loginUser($user);

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}");
        $this->assertResponseIsSuccessful();

        $segmentsUsed = $crawler->filter('#email-segments-used');
        $this->assertCount(1, $segmentsUsed);
        $this->assertStringContainsString('Segments used', $segmentsUsed->text());
        $this->assertStringContainsString('Segment A', $segmentsUsed->text());
        $this->assertStringContainsString(self::SEGMENT_B, $segmentsUsed->text());
        $this->assertCount(1, $segmentsUsed->filter('.label-gray'));
        $this->assertCount(1, $segmentsUsed->filter('.label-red'));
        $this->assertCount(0, $segmentsUsed->filter('.label i'));
        $this->assertCount($canViewSegments ? 2 : 0, $segmentsUsed->filter('a'));
    }

    /**
     * @return iterable<string, array{canViewSegments: bool}>
     */
    public static function segmentViewPermissionProvider(): iterable
    {
        yield 'segment links are shown with view permission' => ['canViewSegments' => true];
        yield 'segment names are shown without view permission' => ['canViewSegments' => false];
    }

    public function testParenthesizedLiteralUrlSearchRetainsSchemePortAndPath(): void
    {
        $matching = $this->createEmail('url-literal-match', 'https://example.invalid:8443/path', 'template', 'blank', 'Content');
        $other = $this->createEmail('url-literal-other', 'Unrelated subject', 'template', 'blank', 'Content');
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('(https://example.invalid:8443/path)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($matching->getName(), $crawler->text());
        $this->assertStringNotContainsString($other->getName(), $crawler->text());

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('(!https://example.invalid:8443/path)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($matching->getName(), $crawler->text());
        $this->assertStringContainsString($other->getName(), $crawler->text());
    }

    public function testParenthesizedUnknownColonPrefixRemainsANegatedLiteral(): void
    {
        $matching = $this->createEmail('clock-literal-match', 'prefix clock:12:30 suffix', 'template', 'blank', 'Content');
        $exact = $this->createEmail('clock-literal-exact', '12:30', 'template', 'blank', 'Content');
        $other = $this->createEmail('clock-literal-other', 'Unrelated subject', 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('(!12:30)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($matching->getName(), $crawler->text());
        $this->assertStringContainsString($other->getName(), $crawler->text());
        $this->assertStringNotContainsString($exact->getName(), $crawler->text());
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('(+12:30)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($exact->getName(), $crawler->text());
        $this->assertStringNotContainsString($matching->getName(), $crawler->text());
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('(!+12:30)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($exact->getName(), $crawler->text());
        $this->assertStringContainsString($matching->getName(), $crawler->text());
    }

    #[DataProvider('zeroColonSearches')]
    public function testZeroColonPrefixKeepsTheWholeExactSubject(string $query, bool $negated): void
    {
        $clock = $this->createEmail('zero-clock-exact', '0:30', 'template', 'blank', 'Content');
        $seconds = $this->createEmail('zero-clock-seconds', '30', 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode($query));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(($negated ? $seconds : $clock)->getName(), $crawler->text());
        $this->assertStringNotContainsString(($negated ? $clock : $seconds)->getName(), $crawler->text());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function zeroColonSearches(): iterable
    {
        yield 'exact literal' => ['(+0:30)', false];
        yield 'negated exact literal' => ['(!+0:30)', true];
    }

    /**
     * @param list<int> $included
     * @param list<int> $excluded
     */
    #[DataProvider('unsupportedColonMatchModes')]
    public function testBareUnknownPrefixKeepsExactMatchWithoutChangingParenthesizedLiterals(string $query, array $included, array $excluded): void
    {
        $emails = [
            $this->createEmail('unknown-exact-match', 'clock:beta', 'template', 'blank', 'Content'),
            $this->createEmail('unknown-containing-match', 'prefix clock:beta suffix', 'template', 'blank', 'Content'),
            $this->createEmail('unknown-unrelated', 'Unrelated subject', 'template', 'blank', 'Content'),
        ];
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode($query));
        $this->assertResponseIsSuccessful();
        foreach ($included as $index) {
            $this->assertStringContainsString($emails[$index]->getName(), $crawler->text(), $query);
        }
        foreach ($excluded as $index) {
            $this->assertStringNotContainsString($emails[$index]->getName(), $crawler->text(), $query);
        }
    }

    /** @return iterable<string, array{string, list<int>, list<int>}> */
    public static function unsupportedColonMatchModes(): iterable
    {
        yield 'bare prefix is exact' => ['clock:beta', [0], [1, 2]];
        yield 'parenthesized literal is substring' => ['(clock:beta)', [0, 1], [2]];
        yield 'bare negated prefix is exact' => ['!clock:beta', [1, 2], [0]];
        yield 'parenthesized negated literal is substring' => ['(!clock:beta)', [2], [0, 1]];
        yield 'explicit parenthesized exact match' => ['(+clock:beta)', [0], [1, 2]];
        yield 'nested literal is substring' => ['((clock:beta))', [0, 1], [2]];
        yield 'empty supported command is invalid' => ['(subject:)', [], [0, 1, 2]];
        yield 'empty negated supported command is invalid' => ['(!subject:)', [], [0, 1, 2]];
    }

    #[DataProvider('urlLikeSubjectCommands')]
    public function testUrlLikeSubjectCommandDoesNotSearchEmailNames(string $query, bool $negated): void
    {
        $matching = $this->createEmail('scoped-slash-subject', 'Prefix //release suffix', 'template', 'blank', 'Content');
        $other = $this->createEmail('name-//release-only', 'Unrelated', 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode($query));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(($negated ? $other : $matching)->getName(), $crawler->text());
        $this->assertStringNotContainsString(($negated ? $matching : $other)->getName(), $crawler->text());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function urlLikeSubjectCommands(): iterable
    {
        yield 'bare field command' => ['subject://release', false];
        yield 'parenthesized field command' => ['(subject://release)', false];
        yield 'negated field command' => ['!subject://release', true];
        yield 'field command within inherited scope' => ['subject:(subject://release)', false];
    }

    #[DataProvider('opaqueColonValues')]
    public function testUnknownAndEmptyColonPrefixesKeepTheirLiteralValue(string $query, string $matchingSubject, string $otherSubject, bool $negated): void
    {
        $matching = $this->createEmail('opaque-value-match', $matchingSubject, 'template', 'blank', 'Content');
        $other = $this->createEmail('opaque-value-other', $otherSubject, 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode($query));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(($negated ? $other : $matching)->getName(), $crawler->text());
        $this->assertStringNotContainsString(($negated ? $matching : $other)->getName(), $crawler->text());
    }

    /** @return iterable<string, array{string, string, string, bool}> */
    public static function opaqueColonValues(): iterable
    {
        yield 'double negated quoted tail retains whole literal' => ['!(!clock:"a"b)', 'prefix clock:"a"b suffix', 'Unrelated', false];
        yield 'quoted tail remains one negated literal' => ['(!clock:"a"b)', 'prefix clock:"a"b suffix', 'Unrelated', true];
        yield 'quoted tail remains one positive literal' => ['(clock:"a"b)', 'prefix clock:"a"b suffix', 'Unrelated', false];
        yield 'signed timezone value' => ['(!+UTC:+03:00)', 'UTC:+03:00', 'UTC:03:00', true];
        yield 'empty unknown prefix is literal' => ['(clock:)', 'prefix clock: suffix', 'Unrelated', false];
        yield 'empty negated unknown prefix is literal' => ['(!clock:)', 'prefix clock: suffix', 'Unrelated', true];
        yield 'quoted empty unknown value stays quoted' => ['(clock:"")', 'prefix clock:"" suffix', 'prefix clock: suffix', false];
        yield 'modifier-only opaque value' => ['(!+UTC:+)', 'UTC:+', 'UTC:', true];
        yield 'nested modifier-only opaque value' => ['((!+UTC:+))', 'UTC:+', 'UTC:', true];
        yield 'empty prefix' => ['(+:30)', ':30', '30', false];
        yield 'negated empty prefix' => ['(!+:30)', ':30', '30', true];
        yield 'zero literal' => ['(+0)', '0', '30', false];
    }

    #[DataProvider('scopedNegatedSearches')]
    public function testSingleAndCompoundSubjectGroupsKeepNegation(string $query, bool $includeOther): void
    {
        $beta = $this->createEmail('scoped-negative-beta', 'beta subject', 'template', 'blank', 'Content');
        $gamma = $this->createEmail('scoped-negative-gamma', 'gamma', 'template', 'blank', 'Content');
        $other = $this->createEmail('scoped-negative-other', 'Unrelated', 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode($query));
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($beta->getName(), $crawler->text());
        $this->assertStringContainsString($gamma->getName(), $crawler->text());
        if ($includeOther) {
            $this->assertStringContainsString($other->getName(), $crawler->text());
        } else {
            $this->assertStringNotContainsString($other->getName(), $crawler->text());
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function scopedNegatedSearches(): iterable
    {
        yield 'single term' => ['subject:(!beta)', true];
        yield 'compound group' => ['subject:(!beta AND gamma)', false];
    }

    public function testOuterNegationSurvivesAnInnerExactMatch(): void
    {
        $exact = $this->createEmail('negated-exact-match', 'beta', 'template', 'blank', 'Content');
        $partial = $this->createEmail('negated-partial-match', 'beta update', 'template', 'blank', 'Content');
        $other = $this->createEmail('negated-unrelated-match', 'gamma', 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('subject:!(+beta)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($exact->getName(), $crawler->text());
        $this->assertStringContainsString($partial->getName(), $crawler->text());
        $this->assertStringContainsString($other->getName(), $crawler->text());
    }

    #[DataProvider('unquotedCommandModifiers')]
    public function testSupportedCommandValueModifiersAndQuotedLiterals(string $query, array $expected): void
    {
        $subjects = ['beta', 'beta update', '!beta', '+beta'];
        $emails = [];
        foreach ($subjects as $key => $subject) {
            $emails[$key] = $this->createEmail('command-modifier-item-'.$key, $subject, 'template', 'blank', 'Content');
        }
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode($query));
        $this->assertResponseIsSuccessful();
        foreach ($emails as $key => $email) {
            if (in_array($key, $expected, true)) {
                $this->assertStringContainsString($email->getName(), $crawler->text());
            } else {
                $this->assertStringNotContainsString($email->getName(), $crawler->text());
            }
        }
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function unquotedCommandModifiers(): iterable
    {
        yield 'negation' => ['subject:!beta', []];
        yield 'exact' => ['subject:+beta', [0]];
        yield 'quoted bang' => ['subject:"!beta"', [2]];
        yield 'quoted plus' => ['subject:"+beta"', [3]];
    }

    #[DataProvider('emptyPrefixLiterals')]
    public function testAnEmptyPrefixDoesNotIntroduceValueModifiers(string $query): void
    {
        $literal = $this->createEmail('empty-prefix-literal-item', ':!+30', 'template', 'blank', 'Content');
        $number = $this->createEmail('empty-prefix-number-item', '+30', 'template', 'blank', 'Content');
        $beta = $this->createEmail('empty-prefix-second-item', 'beta', 'template', 'blank', 'Content');
        $other = $this->createEmail('empty-prefix-other-item', 'gamma', 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode($query));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($literal->getName(), $crawler->text());
        $this->assertStringContainsString($beta->getName(), $crawler->text());
        $this->assertStringNotContainsString($number->getName(), $crawler->text());
        $this->assertStringNotContainsString($other->getName(), $crawler->text());
    }

    /** @return iterable<string, array{string}> */
    public static function emptyPrefixLiterals(): iterable
    {
        yield 'scoped group' => ['subject:(:!+30 OR beta)'];
        yield 'explicit subject value' => ['subject::!+30 OR subject:beta'];
        yield 'unscoped group' => ['(:!+30 OR subject:beta)'];
    }

    #[DataProvider('nestedSingleGroupNegations')]
    public function testSingleGroupNegationIsSeparateFromItsTerm(string $query, array $expected): void
    {
        $emails = [
            $this->createEmail('double-group-first', 'beta', 'template', 'blank', 'Content'),
            $this->createEmail('double-group-second', 'beta update', 'template', 'blank', 'Content'),
            $this->createEmail('double-group-other', 'gamma', 'template', 'blank', 'Content'),
        ];
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode($query));
        $this->assertResponseIsSuccessful();
        foreach ($emails as $key => $email) {
            if (in_array($key, $expected, true)) {
                $this->assertStringContainsString($email->getName(), $crawler->text());
            } else {
                $this->assertStringNotContainsString($email->getName(), $crawler->text());
            }
        }
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function nestedSingleGroupNegations(): iterable
    {
        yield 'scoped double negation' => ['subject:!(!beta)', [0, 1]];
        yield 'prefix outside group' => ['!subject:(!beta)', [0, 1]];
        yield 'nested exact' => ['subject:!(+!beta)', [0]];
        yield 'single outer negation control' => ['subject:!(+beta)', [1, 2]];
        yield 'global group' => ['!(!beta)', [0, 1]];
    }

    #[DataProvider('literalOperatorSearches')]
    public function testOperatorWordsInsideValuesRemainSearchable(string $query, string $subject): void
    {
        $matching = $this->createEmail('match-item-alpha', $subject, 'template', 'blank', 'Content');
        $other = $this->createEmail('other-item-beta', 'Beta', 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode($query));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($matching->getName(), $crawler->text());
        $this->assertStringNotContainsString($other->getName(), $crawler->text());
    }

    /** @return iterable<string, array{string, string}> */
    public static function literalOperatorSearches(): iterable
    {
        yield 'explicit command value' => ['subject:OR', 'OR'];
        yield 'quoted command value' => ['subject:"AND"', 'AND'];
        yield 'quoted global value' => ['"OR"', 'OR'];
    }

    public function testOperatorWordValueAndFollowingOrKeepBothBranches(): void
    {
        $word = $this->createEmail('match-alpha-key', 'OR', 'template', 'blank', 'Content');
        $name = $this->createEmail('keyword-beta', 'Unrelated', 'template', 'blank', 'Content');
        $other = $this->createEmail('keyword-none', 'Skip', 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('subject:OR OR name:beta'));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($word->getName(), $crawler->text());
        $this->assertStringContainsString($name->getName(), $crawler->text());
        $this->assertStringNotContainsString($other->getName(), $crawler->text());
    }

    public function testExplicitAndUnsupportedCommandsInsideSubjectScope(): void
    {
        $rejected = $this->createEmail('scope-beta-rejected', 'Unrelated', 'template', 'blank', 'Content');
        $other = $this->createEmail('scope-other-allowed', 'Unrelated', 'template', 'blank', 'Content');
        $alpha = $this->createEmail('scope-alpha-allowed', 'alpha', 'template', 'blank', 'Content');
        $nameOnly = $this->createEmail('prefix-clock:12:30-suffix', 'Unrelated', 'template', 'blank', 'Content');
        $subjectOnly = $this->createEmail('clock-subject-allowed', 'clock:12:30', 'template', 'blank', 'Content');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('subject:(alpha OR !name:beta)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($rejected->getName(), $crawler->text());
        $this->assertStringContainsString($other->getName(), $crawler->text());
        $this->assertStringContainsString($alpha->getName(), $crawler->text());
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('subject:(alpha OR clock: OR name:beta)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($rejected->getName(), $crawler->text());
        $this->assertStringContainsString($alpha->getName(), $crawler->text());
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('subject:(alpha OR clock: name:beta)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($rejected->getName(), $crawler->text());
        $this->assertStringContainsString($alpha->getName(), $crawler->text());
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('subject:(clock:12:30 OR name:scope-no-such-entry)'));
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString($nameOnly->getName(), $crawler->text());
        $this->assertStringContainsString($subjectOnly->getName(), $crawler->text());
    }

    public function testMixedSearchOperatorsEvaluateAndBeforeOr(): void
    {
        $first  = $this->createEmail('boolean-first', 'First', 'template', 'blank', 'First');
        $second = $this->createEmail('boolean-second', 'Second', 'template', 'blank', 'Second');
        $third  = $this->createEmail('boolean-third', 'Third', 'template', 'blank', 'Third');
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails?search='.urlencode('name:boolean-first OR name:boolean-second AND name:boolean-third'));
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString($first->getName(), $crawler->text());
        $this->assertStringNotContainsString($second->getName(), $crawler->text());
        $this->assertStringNotContainsString($third->getName(), $crawler->text());
    }

    public function testAbTestAction(): void
    {
        $segment        = $this->createSegment(self::SEGMENT_B, 'segment-B');
        $varientSetting = ['totalWeight' => 100, 'winnerCriteria' => 'email.openrate'];
        $email          = $this->createEmail('Email B', 'Email B Subject', 'list', 'blank', 'Test html', $segment, $varientSetting);
        $this->em->flush();

        // Load the AB test form page and submit via the form's own apply button
        $crawler = $this->client->request(Request::METHOD_GET, "/s/email/abtest/generate/{$email->getId()}");
        $form    = $crawler->selectButton('generate_ab_test[buttons][apply]')->form();
        $form['generate_ab_test[winnerCriteria]']->setValue('email.openrate');
        $form['generate_ab_test[sendWinnerDelay]']->setValue('24');
        $form['generate_ab_test[totalWeight]']->setValue('10');
        $this->client->submit($form);
        self::assertResponseIsSuccessful();

        // Verify the parent email was updated with AB test settings
        $this->em->clear();
        $updatedEmail = $this->em->getRepository(Email::class)->find($email->getId());
        $this->assertInstanceOf(Email::class, $updatedEmail);

        $settings = $updatedEmail->getVariantSettings();
        $this->assertEquals('email.openrate', $settings['winnerCriteria']);
        $this->assertEquals(24, $settings['sendWinnerDelay']);
        $this->assertEquals(10, $settings['totalWeight']);
        $this->assertEquals(1, $settings['enableAbTest']);
    }

    #[DataProvider('provideManualWinnerSchedule')]
    public function testManualWinnerActionIsAvailableForPublishedStartedVariant(bool $scheduled): void
    {
        [$parent, $variant] = $this->createManualWinnerEmailPair(true, true);
        $parent->setPublishUp($scheduled ? new \DateTime('-1 hour') : null);
        $this->em->flush();
        $router             = self::getContainer()->get(RouterInterface::class);
        $winnerUrl          = $router->generate('mautic_email_action', [
            'objectAction' => 'winner',
            'objectId'     => $variant->getId(),
        ]);
        $viewUrl            = $router->generate('mautic_email_action', [
            'objectAction' => 'view',
            'objectId'     => $variant->getId(),
        ]);

        $this->client->request(Request::METHOD_GET, "/s/emails/view/{$parent->getId()}");
        $this->assertResponseIsSuccessful();
        $responseContent = html_entity_decode((string) $this->client->getResponse()->getContent());
        $this->assertStringContainsString('href="'.$winnerUrl.'"', $responseContent);
        $this->assertStringContainsString('With an active broadcast schedule, the winning variant will be used for the remaining eligible contacts on the next broadcast send.', $responseContent);
        $this->assertStringContainsString('If the schedule was cancelled, schedule the email again to send it.', $responseContent);

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_POST, $winnerUrl);
        $this->assertResponseRedirects($viewUrl);

        $this->em->clear();
        $winner = $this->em->find(Email::class, $variant->getId());
        $oldParent = $this->em->find(Email::class, $parent->getId());

        $this->assertInstanceOf(Email::class, $winner);
        $this->assertInstanceOf(Email::class, $oldParent);
        $this->assertNotInstanceOf(VariantEntityInterface::class, $winner->getVariantParent());
        $this->assertTrue($winner->isPublished(false));
        $this->assertFalse($oldParent->isPublished(false));
        $this->assertSame(100, $winner->getVariantSettings()['totalWeight']);
        $this->assertSame($scheduled, null !== $winner->getPublishUp());
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideManualWinnerSchedule(): iterable
    {
        yield 'active schedule' => [true];
        yield 'cancelled schedule' => [false];
    }

    public function testManualWinnerActionIsUnavailableForUnpublishedVariant(): void
    {
        [$parent, $variant] = $this->createManualWinnerEmailPair(false, true);
        $winnerUrl          = self::getContainer()->get(RouterInterface::class)->generate('mautic_email_action', [
            'objectAction' => 'winner',
            'objectId'     => $variant->getId(),
        ]);

        $this->client->request(Request::METHOD_GET, "/s/emails/view/{$parent->getId()}");
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('href="'.$winnerUrl.'"', (string) $this->client->getResponse()->getContent());
    }

    public function testManualWinnerActionIsUnavailableBeforeAbTestStarts(): void
    {
        [$parent, $variant] = $this->createManualWinnerEmailPair(true, false);
        $winnerUrl          = self::getContainer()->get(RouterInterface::class)->generate('mautic_email_action', [
            'objectAction' => 'winner',
            'objectId'     => $variant->getId(),
        ]);

        $this->client->request(Request::METHOD_GET, "/s/emails/view/{$parent->getId()}");
        $this->assertResponseIsSuccessful();
        $this->assertStringNotContainsString('href="'.$winnerUrl.'"', (string) $this->client->getResponse()->getContent());
    }

    #[DataProvider('dwcTokenTypeDataProvider')]
    public function testSaveEmailWithHtmlTypeDWC(string $type): void
    {
        $dwc            = $this->createDynamicContent($type);
        $subject        = sprintf('Email with DWC {dwc=%s}', $dwc->getSlotName());
        $crawler        = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $buttonCrawler  =  $crawler->selectButton('Save & Close');
        $form           = $buttonCrawler->form();
        $form['emailform[emailType]']->setValue('template');
        $form['emailform[subject]']->setValue($subject);
        $form['emailform[name]']->setValue('Email A');
        $form['emailform[template]']->setValue('blank');
        $form['emailform[customHtml]']->setValue('<html><body><p>some text</p></body></html>');
        $form['emailform[isPublished]']->setValue('1');

        $this->client->submit($form);
        self::assertResponseIsSuccessful();
        $errString = sprintf('The Dynamic Content slot &#039;%s&#039; is not of type &#039;text&#039;.', $dwc->getSlotName());
        if (TypeList::TEXT === $type) {
            $this->assertStringNotContainsString($errString, (string) $this->client->getResponse()->getContent());
        } else {
            $this->assertStringContainsString($errString, (string) $this->client->getResponse()->getContent());
        }
    }

    /**
     * @return iterable<string, string[]>
     */
    public static function dwcTokenTypeDataProvider(): iterable
    {
        yield 'text' => [TypeList::TEXT];
        yield 'html' => [TypeList::HTML];
    }

    public function testEmailWithProject(): void
    {
        $email = $this->createEmail('Email', 'Subject', 'template', 'blank', 'html');

        $project = new Project();
        $project->setName('Test Project');
        $this->em->persist($project);

        $this->em->flush();
        $this->em->clear();

        $crawler = $this->client->request('GET', '/s/emails/edit/'.$email->getId());
        $form    = $crawler->selectButton('Save')->form();
        $form['emailform[projects]']->setValue((string) $project->getId());

        $this->client->submit($form);

        $this->assertResponseIsSuccessful();

        $savedEmail = $this->em->find(Email::class, $email->getId());
        $this->assertInstanceOf(Email::class, $savedEmail);
        $this->assertSame($project->getId(), $savedEmail->getProjects()->first()->getId());
    }

    /**
     * The HTML box on the Advanced tab is rendered visible for a code mode email, so no builder plugin is needed to show it, and hidden for a theme.
     */
    #[DataProvider('customHtmlVisibilityProvider')]
    public function testEditFormShowsCustomHtmlOnlyInCodeMode(string $template, bool $isCustomHtmlShown): void
    {
        $email = $this->createEmail('Email', 'Subject', 'template', $template, '<p>Hello</p>');
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/edit/{$email->getId()}");

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('#custom-html-row'));
        $this->assertCount($isCustomHtmlShown ? 0 : 1, $crawler->filter('#custom-html-row.hidden'));
    }

    /**
     * Templates, each with whether the HTML box is shown for it.
     *
     * @return iterable<string, array{string, bool}> the template, and whether the HTML box is shown for it
     */
    public static function customHtmlVisibilityProvider(): iterable
    {
        yield 'code mode' => ['mautic_code_mode', true];
        yield 'theme' => ['blank', false];
    }

    public function testOptimisticLock(): void
    {
        $version = 1;
        $email   = $this->createEmail('Email', 'Subject', 'template', 'blank', 'html');
        $this->em->flush();
        $this->assertEmailVersion($email->getId(), $version);

        $crawler = $this->client->request('GET', '/s/emails/edit/'.$email->getId());
        $form    = $crawler->selectButton('Save')->form();
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->assertEmailVersion($email->getId(), ++$version, 'The version should be incremented after submitting the form.');

        $form    = $crawler->selectButton('Save')->form();
        $crawler = $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->assertEmailVersion($email->getId(), $version, 'The version should stay the same as there was an optimistic lock error.');
        $this->assertStringContainsString('The record you are updating has been changed by someone else in the meantime. Please refresh the browser window and re-submit your changes.', $crawler->text(), 'There should be an optimistic error as the form was not refreshed after the previous submission.');
    }

    /**
     * @param array<mixed> $emails
     *
     * @throws \Doctrine\ORM\Exception\ORMException
     */
    private function addContactsToSegment(LeadList $segment, array $emails, ?callable $contactCallback = null): void
    {
        foreach ($emails as $emailAddress) {
            $contact = new Lead();
            $contact->setEmail($emailAddress);

            if ($contactCallback) {
                $contactCallback($contact, $emailAddress);
            }

            $member = new ListLead();
            $member->setLead($contact);
            $member->setList($segment);
            $member->setDateAdded(new \DateTime());

            $this->em->persist($member);
            $this->em->persist($contact);
        }
    }

    /**
     * Helper method to send batch email and assert common response expectations.
     */
    private function sendBatchEmail(Email $email, int $pending = 2, int $batchLimit = 10, bool $setCsrf = false): void
    {
        if ($setCsrf) {
            $this->setCsrfHeader();
        }

        $this->client->request(Request::METHOD_POST, '/s/ajax?action=email:sendBatch', [
            'id'         => $email->getId(),
            'pending'    => $pending,
            'batchLimit' => $batchLimit,
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSame('{"success":1,"percent":100,"progress":[2,2],"stats":{"sent":2,"failed":0,"failedRecipients":[]}}', $this->client->getResponse()->getContent());
        $this->assertQueuedEmailCount(2);
    }

    public function testPublishPermissionOnNewEmailForAdminUser(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $this->assertResponseIsSuccessful();
        $isUnpublishedInput = $crawler->filter('input[name="emailform[isPublished]"][value="0"]:not([disabled="disabled"][checked])');
        $isPublishedInput   = $crawler->filter('input[name="emailform[isPublished]"][value="1"][checked]:not([disabled="disabled"])');
        $publishUpInput     = $crawler->filter('input[name="emailform[publishUp]"]:not([disabled="disabled"])');
        $publishDownInput   = $crawler->filter('input[name="emailform[publishDown]"]:not([disabled="disabled"])');
        $this->assertCount(1, $isUnpublishedInput, 'The unpublished field should be found, unchecked and enabled.');
        $this->assertCount(1, $isPublishedInput, 'The published field should be found, checked and enabled.');
        $this->assertCount(1, $publishUpInput, 'The publish up field should be found and enabled.');
        $this->assertCount(1, $publishDownInput, 'The publish down field should be found and enabled.');

        $form = $crawler->selectButton('Save & Close')->form();
        $form['emailform[emailType]']->setValue('template');
        $form['emailform[subject]']->setValue('Email publish test');
        $form['emailform[name]']->setValue('Email publish test');
        $form['emailform[template]']->setValue('blank');

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $email = $this->em->getRepository(Email::class)->findOneBy(['name' => 'Email publish test']);
        $this->assertInstanceOf(Email::class, $email);
        $this->assertTrue($email->getIsPublished());
    }

    /**
     * @param string[] $permissions
     */
    #[DataProvider('createPermissionDataProvider')]
    public function testPublishPermissionOnCreate(array $permissions, bool $expectDisabled, bool $publishedByDefault, bool $publishAfterSave): void
    {
        // Set user to be able to create emails, but not publish them.
        $user = $this->em->getRepository(User::class)->findOneBy(['username' => 'sales']);
        $this->assertInstanceOf(User::class, $user);
        $this->setPermission($user->getRole(), ['email:emails' => $permissions]);
        $this->loginUser($user);
        $this->client->setServerParameter('PHP_AUTH_USER', 'sales');
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $this->assertResponseIsSuccessful();
        $isUnpublishedInput = $crawler->filter('input[name="emailform[isPublished]"][value="0"]');
        $this->assertCount(1, $isUnpublishedInput, 'The unpublished field should be found.');
        $this->assertSame($expectDisabled, null !== $isUnpublishedInput->attr('disabled'));
        $this->assertSame($publishedByDefault, null === $isUnpublishedInput->attr('checked'));

        $isPublishedInput = $crawler->filter('input[name="emailform[isPublished]"][value="1"]');
        $this->assertCount(1, $isPublishedInput, 'The unpublished field should be found.');
        $this->assertSame($expectDisabled, null !== $isPublishedInput->attr('disabled'));
        $this->assertSame($publishedByDefault, null !== $isPublishedInput->attr('checked'));

        $publishUpInput   = $crawler->filter('input[name="emailform[publishUp]"]');
        $publishDownInput = $crawler->filter('input[name="emailform[publishDown]"]');
        $this->assertSame($expectDisabled, null !== $publishUpInput->attr('disabled'));
        $this->assertSame($expectDisabled, null !== $publishDownInput->attr('disabled'));

        $form = $crawler->selectButton('Save & Close')->form();
        $form['emailform[emailType]']->setValue('template');
        $form['emailform[subject]']->setValue('Email publish test');
        $form['emailform[name]']->setValue('Email publish test');
        $form['emailform[template]']->setValue('blank');

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $email = $this->em->getRepository(Email::class)->findOneBy(['name' => 'Email publish test']);
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame($publishAfterSave, $email->getIsPublished());
    }

    /**
     * @return iterable<string, mixed[]>
     */
    public static function createPermissionDataProvider(): iterable
    {
        yield 'user cannot publish without publish permission' => [
            'permissions'        => ['create'],
            'expectDisabled'     => true,
            'publishedByDefault' => false,
            'publishAfterSave'   => false,
        ];

        yield 'user can publish other with just publish own permission' => [
            'permissions'        => ['create', 'publishown'],
            'expectDisabled'     => false,
            'publishedByDefault' => true,
            'publishAfterSave'   => true,
        ];

        yield 'user cannot publish own with just publish other permission' => [
            'permissions'        => ['create', 'publishother'],
            'expectDisabled'     => true,
            'publishedByDefault' => false,
            'publishAfterSave'   => false,
        ];
    }

    public function testPublishPermissionOnEditEmailForAdminUser(): void
    {
        $email = $this->createEmail('Email A', 'Email A Subject', 'template', 'blank', 'Test html');
        $this->em->flush();
        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/edit/{$email->getId()}");
        $this->assertResponseIsSuccessful();
        $isUnpublishedInput = $crawler->filter('input[name="emailform[isPublished]"][value="0"]:not([disabled="disabled"][checked])');
        $isPublishedInput   = $crawler->filter('input[name="emailform[isPublished]"][value="1"][checked]:not([disabled="disabled"])');
        $publishUpInput     = $crawler->filter('input[name="emailform[publishUp]"]:not([disabled="disabled"])');
        $publishDownInput   = $crawler->filter('input[name="emailform[publishDown]"]:not([disabled="disabled"])');
        $this->assertCount(1, $isUnpublishedInput, 'The unpublished field should be found, unchecked and enabled.');
        $this->assertCount(1, $isPublishedInput, 'The published field should be found, checked and enabled.');
        $this->assertCount(1, $publishUpInput, 'The publish up field should be found and enabled.');
        $this->assertCount(1, $publishDownInput, 'The publish down field should be found and enabled.');
    }

    /**
     * @param string[] $permissions
     */
    #[DataProvider('editPermissionDataProvider')]
    public function testPublishPermissionOnEdit(string $owner, string $user, array $permissions, bool $expectDisabled, bool $publishAfterSave): void
    {
        $ownerUser  = $this->em->getRepository(User::class)->findOneBy(['username' => $owner]);
        $email      = $this->createEmail('Email A', 'Email A Subject', 'template', 'blank', 'Test html');
        $this->assertInstanceOf(User::class, $ownerUser);
        $email->setCreatedBy($ownerUser);
        $this->em->flush();

        // Set user to be able to create emails, but not publish them.
        $loggedInUser = $this->em->getRepository(User::class)->findOneBy(['username' => $user]);
        $this->assertInstanceOf(User::class, $loggedInUser);
        $this->setPermission($loggedInUser->getRole(), ['email:emails' => $permissions]);

        $this->loginUser($loggedInUser);
        $this->client->setServerParameter('PHP_AUTH_USER', $loggedInUser->getUserIdentifier());
        $this->client->setServerParameter('PHP_AUTH_PW', 'Maut1cR0cks!');

        // Check that the publish button is disabled and set to unpublish for the sales user.
        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/edit/{$email->getId()}");
        $this->assertResponseIsSuccessful();

        $isUnpublishedInput = $crawler->filter('input[name="emailform[isPublished]"][value="0"]');
        $this->assertCount(1, $isUnpublishedInput, 'The unpublished field should be found.');
        $this->assertSame($expectDisabled, null !== $isUnpublishedInput->attr('disabled'));
        $this->assertNull($isUnpublishedInput->attr('checked'));

        $isPublishedInput = $crawler->filter('input[name="emailform[isPublished]"][value="1"]');
        $this->assertCount(1, $isPublishedInput, 'The unpublished field should be found.');
        $this->assertSame($expectDisabled, null !== $isPublishedInput->attr('disabled'));
        $this->assertNotNull($isPublishedInput->attr('checked'));

        $publishUpInput   = $crawler->filter('input[name="emailform[publishUp]"]');
        $publishDownInput = $crawler->filter('input[name="emailform[publishDown]"]');
        $this->assertSame($expectDisabled, null !== $publishUpInput->attr('disabled'));
        $this->assertSame($expectDisabled, null !== $publishDownInput->attr('disabled'));

        $form = $crawler->selectButton('Save & Close')->form();
        $form['emailform[emailType]']->setValue('template');
        $form['emailform[subject]']->setValue('Email publish test');
        $form['emailform[name]']->setValue('Email publish test');
        $form['emailform[template]']->setValue('blank');
        $form['emailform[isPublished]']->setValue('0'); // Tries to change the email to unpublished.

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $email = $this->em->getRepository(Email::class)->findOneBy(['name' => 'Email publish test']);
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame($publishAfterSave, $email->getIsPublished());
    }

    /**
     * @return iterable<string, mixed[]>
     */
    public static function editPermissionDataProvider(): iterable
    {
        yield 'user cannot publish without publish permission' => [
            'owner'            => 'sales',
            'user'             => 'sales',
            'permissions'      => ['editown', 'editother'],
            'expectDisabled'   => true,
            'publishAfterSave' => true,
        ];

        yield 'user cannot publish other with just publish own permission' => [
            'owner'            => 'admin',
            'user'             => 'sales',
            'permissions'      => ['editown', 'editother', 'publishown'],
            'expectDisabled'   => true,
            'publishAfterSave' => true,
        ];

        yield 'user cannot publish own with just publish other permission' => [
            'owner'            => 'sales',
            'user'             => 'sales',
            'permissions'      => ['editown', 'editother', 'publishother'],
            'expectDisabled'   => true,
            'publishAfterSave' => true,
        ];

        yield 'user can publish own with just publish own permission' => [
            'owner'            => 'sales',
            'user'             => 'sales',
            'permissions'      => ['editown', 'editother', 'publishown'],
            'expectDisabled'   => false,
            'publishAfterSave' => false,
        ];

        yield 'user can publish other with just publish other permission' => [
            'owner'            => 'admin',
            'user'             => 'sales',
            'permissions'      => ['editown', 'editother', 'publishother'],
            'expectDisabled'   => false,
            'publishAfterSave' => false,
        ];
    }

    public function testSendEmailForImportCustomEmailTemplate(): void
    {
        $email = new Email();
        $email->setName('Test Email C');
        $email->setSubject('Test Email C Subject');
        $email->setTemplate('blank');
        $email->setEmailType('template');

        $contact = new Lead();
        $contact->setEmail('john@doe.email');

        $this->em->persist($email);
        $this->em->persist($contact);
        $this->em->flush();

        // Create the member now.
        $payload = [
            'action'   => 'lead:getEmailTemplate',
            'template' => $email->getId(),
        ];

        $this->client->xmlHttpRequest('GET', '/s/ajax', $payload);
        $clientResponse = $this->client->getResponse();

        $this->assertResponseIsSuccessful();

        $response = json_decode($clientResponse->getContent(), true);

        $this->assertSame(1, $response['success']);
        $this->assertNotEmpty($response['subject']);
        $this->assertEquals($email->getSubject(), $response['subject']);
        $this->assertNotEmpty($response['body']);
    }

    public function testSegmentEmailSendWithoutContinueSending(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');

        $email = $this->createEmail('Email A', self::SUBJECT_A, 'list', 'blank', 'Ahoy <i>{contactfield=email}</i><a href="https://mautic.org">Mautic</a>', $segment);
        $this->em->persist($email);
        $this->em->flush();

        // Schedule the email to be sent
        $crawler       = $this->client->request(Request::METHOD_GET, "/s/emails/scheduleSend/{$email->getId()}");
        $form          = $crawler->selectButton('schedule_send[buttons][save]')->form();

        // Set publish up date to 1 hour ago
        $publishUpDate = (new \DateTime('now -30 minutes'))->format('Y-m-d H:i');
        $form['schedule_send[publishUp]']->setValue($publishUpDate);
        $form['schedule_send[continueSending]']->setValue('0');

        $this->client->submit($form);

        // Create test contacts and add them to the segment
        foreach (['test@one.email', 'test@two.email', 'test@three.email'] as $emailAddress) {
            $contact = new Lead();
            $contact->setEmail($emailAddress);

            $member = new ListLead();
            $member->setLead($contact);
            $member->setList($segment);
            if ('test@three.email' === $emailAddress) {
                $member->setDateAdded(new \DateTime('-10 minutes'));
            } else {
                $member->setDateAdded(new \DateTime('-1 hour'));
            }

            $this->em->persist($member);
            $this->em->persist($contact);
        }

        $this->em->flush();

        $commandTester = $this->testSymfonyCommand('mautic:broadcast:send', ['--channel' => 'email', '--id' => $email->getId()]);
        $this->assertStringContainsString('Email: Email A | 2', $commandTester->getDisplay());

        $commandTester = $this->testSymfonyCommand('mautic:broadcast:send', ['--channel' => 'email', '--id' => $email->getId()]);

        $email = $this->em->getRepository(Email::class)->find($email->getId());
        $this->assertFalse($email->getIsPublished(), $commandTester->getDisplay());
    }

    public function testSegmentEmailSendWithContinueSending(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');

        $email = $this->createEmail('Email A', self::SUBJECT_A, 'list', 'blank', 'Ahoy <i>{contactfield=email}</i><a href="https://mautic.org">Mautic</a>', $segment);
        $this->em->persist($email);
        $this->em->flush();

        // Schedule the email to be sent
        $crawler       = $this->client->request(Request::METHOD_GET, "/s/emails/scheduleSend/{$email->getId()}");
        $form          = $crawler->selectButton('schedule_send[buttons][save]')->form();

        // Set publish up date to 1 hour ago
        $publishUpDate = (new \DateTime('now -1 hour'))->format('Y-m-d H:i');
        $form['schedule_send[publishUp]']->setValue($publishUpDate);
        $form['schedule_send[continueSending]']->setValue('1');

        $this->client->submit($form);

        foreach (['test@one.email', 'test@two.email', 'test@three.email'] as $emailAddress) {
            $contact = new Lead();
            $contact->setEmail($emailAddress);

            $member = new ListLead();
            $member->setLead($contact);
            $member->setList($segment);
            if ('test@three.email' === $emailAddress) {
                $member->setDateAdded(new \DateTime('-10 minutes'));
            } else {
                $member->setDateAdded(new \DateTime('-1 hour'));
            }

            $this->em->persist($member);
            $this->em->persist($contact);
        }

        $this->em->flush();

        $commandTester = $this->testSymfonyCommand('mautic:broadcast:send', ['--channel' => 'email', '--id' => $email->getId()]);
        $this->assertStringContainsString('Email: Email A | 3', $commandTester->getDisplay());

        $commandTester = $this->testSymfonyCommand('mautic:broadcast:send', ['--channel' => 'email', '--id' => $email->getId()]);

        $email = $this->em->getRepository(Email::class)->find($email->getId());
        $this->assertTrue($email->getIsPublished(), $commandTester->getDisplay());
    }

    public function testSegmentEmailCancelScheduling(): void
    {
        $segment = $this->createSegment('Segment A', 'segment-a');

        $email = $this->createEmail('Email A', self::SUBJECT_A, 'list', 'blank', 'Ahoy <i>{contactfield=email}</i><a href="https://mautic.org">Mautic</a>', $segment);
        $this->em->persist($email);
        $this->em->flush();

        // Schedule the email to be sent
        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/scheduleSend/{$email->getId()}");
        $form    = $crawler->selectButton('schedule_send[buttons][save]')->form();

        // Set publish up date to 1 hour ago
        $publishUpDate = (new \DateTime('now'))->format('Y-m-d H:i');
        $form['schedule_send[publishUp]']->setValue($publishUpDate);

        $this->client->submit($form);

        // Schedule the email to be sent
        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/scheduleSend/{$email->getId()}");
        $form    = $crawler->selectButton('schedule_send[buttons][apply]')->form();
        $this->client->submit($form);

        $email = $this->em->getRepository(Email::class)->find($email->getId());
        $this->assertInstanceOf(Email::class, $email);
        $this->assertNotInstanceOf(\DateTimeInterface::class, $email->getPublishUp());
    }

    private function createDynamicContent(string $type): DynamicContent
    {
        $dynamicContent = new DynamicContent();
        $dynamicContent->setName('Dynamic content');
        $dynamicContent->setType($type);
        $dynamicContent->setIsCampaignBased(false);
        $dynamicContent->setSlotName('slot-name');
        $dynamicContent->setContent('text content');
        $dynamicContent->setFilters([
            [
                'glue'     => 'and',
                'field'    => 'email',
                'object'   => 'lead',
                'type'     => 'email',
                'filter'   => null,
                'display'  => null,
                'operator' => '!empty',
            ],
        ]);
        $this->em->persist($dynamicContent);

        return $dynamicContent;
    }

    /**
     * @throws \Doctrine\ORM\Exception\ORMException
     * @throws OptimisticLockException
     * @throws TransactionRequiredException
     */
    #[DataProvider('getEditEmailForTranslationProvider')]
    public function testEditEmailForTranslation(
        string $parentType,
        string $childType,
        string $parentField,
        bool $useSegment,
    ): void {
        $segment = $useSegment ? $this->createSegment('Segment A', 'segment-a') : null;

        $parentEmail = $this->createEmail('Parent Email', 'template', $parentType, 'blank', 'Test html', $segment);
        $childEmail  = $this->createEmail('Child Email', 'template', $childType, 'blank', 'Test html', $segment);

        $this->em->persist($parentEmail);
        $this->em->persist($childEmail);
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/edit/{$childEmail->getId()}");
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('Save')->form();
        $form->setValues([
            'emailform[name]'            => 'Child Email - Updated',
            "emailform[{$parentField}]"    => $parentEmail->getId(),
        ]);

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        /** @var Email $updatedChild */
        $updatedChild      = $this->em->find(Email::class, $childEmail->getId());
        $translationParent = $updatedChild->getTranslationParent();
        \assert($translationParent instanceof Email || null === $translationParent);

        $this->assertInstanceOf(Email::class, $translationParent, 'Translation parent should be set.');
        $this->assertSame(
            $parentEmail->getId(),
            $translationParent->getId(),
            'Child email should have the parent email set for translation.'
        );
    }

    /**
     * @return iterable<string, array{parentType: string, childType: string, parentField: string, useSegment: bool}>
     */
    public static function getEditEmailForTranslationProvider(): iterable
    {
        yield 'Segment email' => [
            'parentType'   => 'list',
            'childType'    => 'list',
            'parentField'  => 'segmentTranslationParent',
            'useSegment'   => true,
        ];

        yield 'Template email' => [
            'parentType'   => 'template',
            'childType'    => 'template',
            'parentField'  => 'templateTranslationParent',
            'useSegment'   => false,
        ];
    }

    /**
     * Test email name length validation (190 character limit).
     */
    public function testEmailNameLengthValidation(): void
    {
        $longName = str_repeat('a', Email::MAX_NAME_SUBJECT_LENGTH + 1); // 191 characters

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('emailform[buttons][save]')->form();
        $form['emailform[name]']->setValue($longName);
        $form['emailform[subject]']->setValue('Valid Subject');
        $form['emailform[emailType]']->setValue('template');

        $this->client->submit($form);

        $response = $this->client->getResponse();
        $this->assertStringContainsString('Email name maximum length is 190 characters', (string) $response->getContent());
    }

    #[DataProvider('provideFromAddressValidationValues')]
    public function testFromAddressAllowsEmailOrContactFieldToken(string $fromAddress, bool $expectSaved): void
    {
        $name    = sprintf('From address validation %s', md5($fromAddress));
        $subject = sprintf('Subject %s', md5($fromAddress));

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('emailform[buttons][save]')->form();
        $form['emailform[name]']->setValue($name);
        $form['emailform[subject]']->setValue($subject);
        $form['emailform[emailType]']->setValue('template');
        $form['emailform[template]']->setValue('blank');
        $form['emailform[customHtml]']->setValue('content');
        $form['emailform[fromAddress]']->setValue($fromAddress);

        $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $email = $this->em->getRepository(Email::class)->findOneBy(['name' => $name]);

        if ($expectSaved) {
            $this->assertInstanceOf(Email::class, $email);
            $this->assertSame($fromAddress, $email->getFromAddress());

            return;
        }

        $this->assertNotInstanceOf(Email::class, $email);
        $this->assertStringContainsString($fromAddress, (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{fromAddress: string, expectSaved: bool}>
     */
    public static function provideFromAddressValidationValues(): iterable
    {
        yield 'standard email address is valid' => [
            'fromAddress' => 'sender@nowhere.com',
            'expectSaved' => true,
        ];

        yield 'email token is valid for email field alias' => [
            'fromAddress' => '{contactfield=email|fallback@nowhere.com}',
            'expectSaved' => true,
        ];

        yield 'plain invalid value is rejected' => [
            'fromAddress' => 'not-an-email-or-token',
            'expectSaved' => false,
        ];

        yield 'csv from addresses are rejected' => [
            'fromAddress' => 'sender1@nowhere.com, sender2@nowhere.com',
            'expectSaved' => false,
        ];
    }

    public function testInvalidFromAddressMarksAdvancedTabAndShowsSingleError(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('emailform[buttons][save]')->form();
        $form['emailform[name]']->setValue('Invalid advanced from address');
        $form['emailform[subject]']->setValue('Invalid advanced from address');
        $form['emailform[emailType]']->setValue('template');
        $form['emailform[template]']->setValue('blank');
        $form['emailform[customHtml]']->setValue('content');
        $form['emailform[fromAddress]']->setValue('{contactfieldd=companyemail|info@default.com}');

        $crawler = $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $matchingAlerts = array_filter(
            $crawler->filter('.alert.alert-danger')->each(
                static fn ($node): string => trim($node->text())
            ),
            static fn (string $text): bool => str_contains($text, 'is not an email address nor a token built on an email field type.')
        );

        $this->assertCount(1, $matchingAlerts);
        $this->assertCount(1, $crawler->filter('a[href="#advanced-container"] span.text-danger'));
    }

    public function testEmailWithMalformedLinkCannotBeSaved(): void
    {
        $name = 'Malformed email link validation';

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('emailform[buttons][save]')->form();
        $form['emailform[name]']->setValue($name);
        $form['emailform[subject]']->setValue('Malformed email link validation');
        $form['emailform[emailType]']->setValue('template');
        $form['emailform[template]']->setValue('blank');
        $form['emailform[customHtml]']->setValue('<a href="://example.com">Broken link</a>');

        $crawler = $this->client->submit($form);
        $this->assertResponseIsSuccessful();

        $email = $this->em->getRepository(Email::class)->findOneBy(['name' => $name]);

        $this->assertNotInstanceOf(Email::class, $email);
        $this->assertStringContainsString('The email contains an invalid URL: ://example.com', $crawler->text());
    }

    /**
     * Test email subject length validation (190 character limit).
     */
    public function testEmailSubjectLengthValidation(): void
    {
        $longSubject = str_repeat('b', Email::MAX_NAME_SUBJECT_LENGTH + 1); // 191 characters

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('emailform[buttons][save]')->form();
        $form['emailform[name]']->setValue('Valid Name');
        $form['emailform[subject]']->setValue($longSubject);
        $form['emailform[emailType]']->setValue('template');

        $this->client->submit($form);

        $response = $this->client->getResponse();
        $this->assertStringContainsString('Email subject maximum length is 190 characters', (string) $response->getContent());
    }

    /**
     * Test that long email name with empty subject doesn't cause server error.
     * This addresses issue #15394 where TextOnlyDynamicContentValidator
     * threw UnexpectedTypeException for null subject values.
     */
    public function testLongNameWithEmptySubjectValidation(): void
    {
        $longName = str_repeat('a', Email::MAX_NAME_SUBJECT_LENGTH + 1); // 191 characters

        $crawler = $this->client->request(Request::METHOD_GET, '/s/emails/new');
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('emailform[buttons][save]')->form();
        $form['emailform[name]']->setValue($longName);
        $form['emailform[emailType]']->setValue('template');

        $this->client->submit($form);

        $response = $this->client->getResponse();

        // Should return validation errors, NOT a 500 server error
        $this->assertTrue($response->isOk() || $response->isClientError());
        $this->assertFalse($response->isServerError(), 'Should not return 500 server error for empty subject with long name');

        // Should contain validation messages for both name length and subject being required
        $content = $response->getContent();
        $this->assertStringContainsString('Email name maximum length is 190 characters', (string) $content);
    }

    public function testEmailAuditLogs(): void
    {
        $segmentA = $this->createSegment('Segment A', 'segment-A');
        $segmentB = $this->createSegment('Segment B', 'segment-B');
        $this->em->flush();
        $email = $this->createEmail('Email B', 'Email B Subject', 'list', 'blank', 'Test html', $segmentA, [
            'totalWeight' => 100,
            'winnerCriteria' => 'asset.downloads',
        ]);
        $this->em->flush();
        $this->em->clear();

        $auditLogs = $this->findEmailUpdateAuditLogs($email);
        $this->assertCount(0, $auditLogs, 'There should be no audit log before editing.');

        // Edit the email and save it without making any changes.
        $crawler        = $this->client->request(Request::METHOD_GET, '/s/emails/edit/'.$email->getId());
        $buttonCrawler  = $crawler->selectButton('Save & Close');
        $form           = $buttonCrawler->form();
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->em->clear();

        $auditLogs = $this->findEmailUpdateAuditLogs($email);
        $this->assertCount(1, $auditLogs, 'There should be one audit log record.');

        // enable AB test
        $crawler = $this->client->request(Request::METHOD_GET, "/s/email/abtest/generate/{$email->getId()}");
        $this->assertResponseIsSuccessful();

        $form = $crawler->selectButton('generate_ab_test[buttons][apply]')->form();
        $form['generate_ab_test[winnerCriteria]']->setValue('email.openrate');
        $form['generate_ab_test[sendWinnerDelay]']->setValue('12');
        $form['generate_ab_test[totalWeight]']->setValue('10');
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->em->clear();

        $auditLogs = $this->findEmailUpdateAuditLogs($email);
        $this->assertCount(2, $auditLogs, 'There should be another audit log record.');
        $auditLog = $auditLogs[0];
        $this->assertInstanceOf(AuditLog::class, $auditLog);
        $details = $auditLog->getDetails();
        $this->assertCount(1, $details);
        $this->assertArrayHasKey('variantSettings', $details);
        $variantSettings = $details['variantSettings'];
        $this->assertCount(2, $variantSettings);
        $this->assertEqualsCanonicalizing([
            'totalWeight' => 100,
            'enableAbTest' => null,
            'winnerCriteria' => 'asset.downloads',
            'sendWinnerDelay' => 24,
        ], $variantSettings[0]);
        $this->assertEqualsCanonicalizing([
            'totalWeight' => 10,
            'enableAbTest' => 1,
            'winnerCriteria' => 'email.openrate',
            'sendWinnerDelay' => 12,
        ], $variantSettings[1]);

        // Edit the email and change segment and audit log should only have segment change logs
        $crawler        = $this->client->request(Request::METHOD_GET, '/s/emails/edit/'.$email->getId());
        $buttonCrawler  = $crawler->selectButton('Save & Close');
        $form           = $buttonCrawler->form();

        $listField = $form['emailform[lists]'];
        $this->assertInstanceOf(ChoiceFormField::class, $listField);
        $listField->setValue([$segmentA->getId(), $segmentB->getId()]);
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->em->clear();

        $auditLogs = $this->findEmailUpdateAuditLogs($email);
        $this->assertCount(3, $auditLogs, 'There should be another audit log record.');
        $auditLog = $auditLogs[0];
        $this->assertInstanceOf(AuditLog::class, $auditLog);
        $details = $auditLog->getDetails();
        $this->assertCount(1, $details);
        $this->assertArrayHasKey('lists', $details);
        $lists = $details['lists'];
        $this->assertCount(2, $lists);
        $this->assertEqualsCanonicalizing([$segmentA->getId()], $lists[0]);
        $this->assertEqualsCanonicalizing([$segmentA->getId(), $segmentB->getId()], $lists[1]);

        // Edit the email and save it without making any changes.
        $crawler        = $this->client->request(Request::METHOD_GET, '/s/emails/edit/'.$email->getId());
        $buttonCrawler  = $crawler->selectButton('Save & Close');
        $form           = $buttonCrawler->form();
        $this->client->submit($form);
        $this->assertResponseIsSuccessful();
        $this->em->clear();

        $auditLogs = $this->findEmailUpdateAuditLogs($email);
        $this->assertCount(3, $auditLogs, 'There should not be any new audit log record.');
    }

    private function createSegment(string $name, string $alias): LeadList
    {
        $segment = new LeadList();
        $segment->setName($name);
        $segment->setAlias($alias);
        $segment->setPublicName($name);
        $this->em->persist($segment);

        return $segment;
    }

    /**
     * @return array{0: Email, 1: Email}
     */
    private function createManualWinnerEmailPair(bool $variantPublished, bool $testStarted): array
    {
        $parent = $this->createEmail(
            'Manual winner parent',
            'Manual winner parent subject',
            'list',
            'blank',
            'Manual winner parent html',
            null,
            [
                'enableAbTest'    => true,
                'totalWeight'     => 100,
                'winnerCriteria'  => 'email.openrate',
                'sendWinnerDelay' => 24,
            ]
        );
        $parent->setIsPublished(true);
        $parent->setVariantStartDate($testStarted ? new \DateTime('-1 hour') : null);

        $variant = $this->createEmail(
            'Manual winner variant',
            'Manual winner variant subject',
            'list',
            'blank',
            'Manual winner variant html',
            null,
            [
                'weight'         => 50,
                'winnerCriteria' => 'email.openrate',
            ]
        );
        $variant->setIsPublished($variantPublished);
        $variant->setVariantParent($parent);
        $parent->addVariantChild($variant);

        $this->em->flush();

        return [$parent, $variant];
    }

    private function createCategory(string $title, string $alias, string $bundle): Category
    {
        $category = new Category();
        $category->setTitle($title);
        $category->setAlias($alias);
        $category->setBundle($bundle);
        $this->em->persist($category);

        return $category;
    }

    /**
     * @return string[]
     */
    private function getClickCountUrls(Crawler $crawler): array
    {
        return $crawler->filter('.click-list tbody tr td.long-text a')->each(
            fn (Crawler $node): string => (string) $node->attr('href')
        );
    }

    /**
     * @param mixed[]|null $varientSetting
     */
    private function createEmail(string $name, string $subject, string $emailType, string $template, string $customHtml, ?LeadList $segment = null, ?array $varientSetting = []): Email
    {
        $email = new Email();
        $email->setName($name);
        $email->setSubject($subject);
        $email->setEmailType($emailType);
        $email->setTemplate($template);
        $email->setCustomHtml($customHtml);
        $email->setVariantSettings($varientSetting);
        if ($segment instanceof LeadList) {
            $email->addList($segment);
        }
        $this->em->persist($email);

        return $email;
    }

    /**
     * @param array<string, string[]> $permissions
     */
    private function setPermission(Role $role, array $permissions): void
    {
        /** @var RoleModel $roleModel */
        $roleModel = $this->getContainer()->get(RoleModel::class);
        $roleModel->setRolePermissions($role, $permissions);
        $this->em->persist($role);
        $this->em->flush();
    }

    private function addPermission(Role $role, string $bundle, string $name, int $bitwise): void
    {
        $permission = new Permission();
        $permission->setBundle($bundle);
        $permission->setName($name);
        $permission->setBitwise($bitwise);
        $role->addPermission($permission);
        $this->em->persist($permission);
    }

    private function assertEmailVersion(int $id, int $expectedVersion, string $message = ''): void
    {
        $this->em->clear();
        $email = $this->em->find(Email::class, $id);
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame($expectedVersion, $email->getVersion(), $message);
    }

    private function findEmailUpdateAuditLogs(Email $email): array
    {
        $auditLogRepository = $this->em->getRepository(AuditLog::class);
        $this->assertInstanceOf(AuditLogRepository::class, $auditLogRepository);

        return $auditLogRepository->findBy([
            'bundle'   => 'email',
            'object'   => 'email',
            'action'   => 'update',
            'objectId' => $email->getId(),
        ], ['id' => 'DESC']);
    }
}
