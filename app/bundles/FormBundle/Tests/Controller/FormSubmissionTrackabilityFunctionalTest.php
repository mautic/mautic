<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Controller;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CoreBundle\Entity\AuditLog;
use Mautic\CoreBundle\Entity\AuditLogRepository;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Entity\IpAddressRepository;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDeviceRepository;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\PointsChangeLog;
use Mautic\LeadBundle\Entity\PointsChangeLogRepository;
use Mautic\LeadBundle\Entity\UtmTag;
use Mautic\PointBundle\Entity\LeadPointLog;
use Mautic\PointBundle\Entity\LeadPointLogRepository;
use Mautic\PointBundle\Entity\LeadTriggerLog;
use Mautic\PointBundle\Entity\LeadTriggerLogRepository;
use Mautic\PointBundle\Entity\Point;
use Mautic\PointBundle\Entity\Trigger;
use Mautic\PointBundle\Entity\TriggerEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A visitor who sends a privacy signal can still submit a form, but is not tracked.
 */
final class FormSubmissionTrackabilityFunctionalTest extends MauticMysqlTestCase
{
    private const string USER_AGENT = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) Version/17.5 Safari/605.1.15';

    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        $this->configParams['form_track_submitters'] = !str_contains((string) $this->dataName(), 'submitters not tracked');

        parent::setUp();
    }

    /**
     * @return iterable<string, array{array<string, string>, bool}>
     */
    public static function trackabilityProvider(): iterable
    {
        yield 'Do Not Track' => [['HTTP_DNT' => '1'], false];
        yield 'Global Privacy Control' => [['HTTP_SEC_GPC' => '1'], false];
        yield 'trackable visitor, submitters not tracked' => [[], false];
        yield 'trackable visitor' => [[], true];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('trackabilityProvider')]
    public function testSubmissionTracksTheVisitorOnlyWhenTheRequestIsTrackable(array $server, bool $expectTracking): void
    {
        $formId = $this->createForm([
            [
                'label'        => 'Email',
                'type'         => 'email',
                'alias'        => 'email',
                'mappedObject' => 'contact',
                'mappedField'  => 'email',
            ],
            [
                'label'        => 'Company',
                'type'         => 'text',
                'alias'        => 'company',
                'mappedObject' => 'company',
                'mappedField'  => 'companyname',
            ],
        ], actions: [[
            'name'       => 'Record UTM tags',
            'type'       => 'lead.addutmtags',
            'properties' => [],
        ]]);
        $this->createFormSubmitPointAction($formId);
        $this->createPointTrigger();

        // The visitor is sent back to the referer after submitting, so it points at the form page itself
        $page    = "http://localhost/form/{$formId}";
        $referer = $page.'?email=visitor%40example.com&utm_source=newsletter&utm_recipient_id=12345&recipient_id=12345#form';

        $this->logoutUser();
        $this->submitForm($formId, ['mauticform[email]' => 'visitor@example.com', 'mauticform[company]' => 'Acme'], $server + ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_REFERER' => $referer, 'HTTP_USER_AGENT' => self::USER_AGENT]);

        $cookieJar = $this->client->getCookieJar();
        $this->assertSame($expectTracking, $cookieJar->get('mautic_device_id') instanceof Cookie);
        $this->assertSame($expectTracking, $cookieJar->get('mtc_id') instanceof Cookie);

        $this->em->clear();
        $submissions = $this->getContainer()->get(SubmissionRepository::class)->findBy(['form' => $formId]);
        $this->assertCount(1, $submissions);
        $submission = $submissions[0];

        $this->assertSame($expectTracking, null !== $submission->getIpAddress());
        $this->assertSame($expectTracking, null !== $submission->getTrackingId());

        // An untracked submitter's referer keeps the campaign UTM tags, and drops the email, the recipient IDs and the fragment
        $this->assertSame($expectTracking ? $referer : $page.'?utm_source=newsletter', $submission->getReferer());

        // The submitted data is still saved to the contact
        $contact = $submission->getLead();
        $this->assertSame('visitor@example.com', $contact?->getEmail());

        // The "Record UTM tags" action keeps the campaign source, and follows the same rules for an untracked submitter
        $utmTag = $this->getContainer()->get(\Mautic\LeadBundle\Entity\UtmTagRepository::class)->findOneBy(['lead' => $contact]);
        $this->assertInstanceOf(UtmTag::class, $utmTag);
        $this->assertSame('newsletter', $utmTag->getUtmSource());
        $this->assertSame($expectTracking ? $referer : $page.'?utm_source=newsletter', $utmTag->getReferer());
        $this->assertSame($expectTracking ? self::USER_AGENT : null, $utmTag->getUserAgent());
        // The form submit URL's query string (the form ID) is kept only for a tracked submitter
        $this->assertSame($expectTracking, str_contains((string) $utmTag->getUrl(), '?'));
        $this->assertSame($expectTracking, [] !== $utmTag->getQuery());
        $this->assertSame($expectTracking, !$contact->getIpAddresses()->isEmpty());
        $this->assertSame($expectTracking, [] !== $this->getContainer()->get(LeadDeviceRepository::class)->findBy(['lead' => $contact]));

        // The visitor's IP address is not saved anywhere, not even on its own
        $this->assertSame($expectTracking, $this->getContainer()->get(IpAddressRepository::class)->findOneBy(['ipAddress' => '203.0.113.9']) instanceof IpAddress);

        // The visitor still gets the points, the points log just has no IP
        $this->assertSame(5, $contact->getPoints());
        $pointsChangeLog = $this->getContainer()->get(PointsChangeLogRepository::class)->findOneBy(['lead' => $contact]);
        $this->assertInstanceOf(PointsChangeLog::class, $pointsChangeLog);
        $this->assertSame($expectTracking, null !== $pointsChangeLog->getIpAddress());
        $pointLog = $this->getContainer()->get(LeadPointLogRepository::class)->findOneBy(['lead' => $contact]);
        $this->assertInstanceOf(LeadPointLog::class, $pointLog);
        $this->assertSame($expectTracking, null !== $pointLog->getIpAddress());

        // The point trigger fired for the new contact keeps no IP either
        $triggerLog = $this->getContainer()->get(LeadTriggerLogRepository::class)->findOneBy(['lead' => $contact]);
        $this->assertInstanceOf(LeadTriggerLog::class, $triggerLog);
        $this->assertSame($expectTracking, null !== $triggerLog->getIpAddress());

        // Neither do the audit log entries for the contact and the company the submission created
        $auditLogs = array_merge(
            $this->getContainer()->get(AuditLogRepository::class)->findBy(['object' => 'lead', 'objectId' => $contact->getId()]),
            $this->getContainer()->get(AuditLogRepository::class)->findBy(['object' => 'company'])
        );
        $this->assertCount(2, array_unique(array_map(static fn (AuditLog $log): string => $log->getObject(), $auditLogs)));
        foreach ($auditLogs as $auditLog) {
            $this->assertSame($expectTracking ? '203.0.113.9' : '', $auditLog->getIpAddress(), $auditLog->getObject().' '.$auditLog->getAction());
        }
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('trackabilityProvider')]
    public function testUtmTagsComeFromTheSubmitUrlAndTheReferringPageNotTheReturnUrl(array $server, bool $expectTracking): void
    {
        $formId = $this->createForm([
            [
                'label'        => 'Email',
                'type'         => 'email',
                'alias'        => 'email',
                'mappedObject' => 'contact',
                'mappedField'  => 'email',
            ],
        ], actions: [[
            'name'       => 'Record UTM tags',
            'type'       => 'lead.addutmtags',
            'properties' => [],
        ]]);

        // The form sends the visitor to another page than the one it was submitted from, and that page has no UTM tags
        $returnUrl = '/thanks';
        $referer   = 'http://localhost/signup?utm_campaign=referring-page&utm_source=newsletter&recipient_id=12345#form';

        $this->logoutUser();
        $this->client->followRedirects(false);
        $this->client->request(
            Request::METHOD_POST,
            "/form/submit?formId={$formId}&utm_campaign=submit-url&recipient_id=12345",
            ['mauticform' => ['formId' => $formId, 'email' => 'visitor@example.com', 'return' => $returnUrl]],
            [],
            $server + ['HTTP_REFERER' => $referer]
        );
        $this->assertResponseRedirects();

        $this->em->clear();
        $submission = $this->getContainer()->get(\Mautic\FormBundle\Entity\SubmissionRepository::class)->findOneBy(['form' => $formId]);
        $this->assertInstanceOf(Submission::class, $submission);
        $this->assertSame($returnUrl, $submission->getReferer());
        $this->assertSame($expectTracking, null !== $submission->getTrackingId());

        $utmTag = $this->getContainer()->get(\Mautic\LeadBundle\Entity\UtmTagRepository::class)->findOneBy(['lead' => $submission->getLead()]);
        $this->assertInstanceOf(UtmTag::class, $utmTag);

        // A tag on the submit URL wins, and the referring page fills in the tags the submit URL does not have
        $this->assertSame('submit-url', $utmTag->getUtmCampaign());
        $this->assertSame('newsletter', $utmTag->getUtmSource());

        // An untracked submitter's record keeps the submission's sanitized referer, and the recipient ID is not saved anywhere
        $this->assertSame($expectTracking ? $referer : $returnUrl, $utmTag->getReferer());
        $this->assertSame($expectTracking, str_contains((string) json_encode([$utmTag->getReferer(), $utmTag->getUrl(), $utmTag->getQuery()]), '12345'));
        if (!$expectTracking) {
            $this->assertSame(['utm_campaign' => 'submit-url'], $utmTag->getQuery());
        }
    }

    public function testAnonymousSubmissionWithPrivacySignalCreatesNoContact(): void
    {
        // Without a contact field there is nothing to save to a contact, so an untracked visitor gets none
        $formId = $this->createForm([['label' => 'Comment', 'type' => 'text', 'alias' => 'comment']]);

        $this->logoutUser();
        $this->submitForm($formId, ['mauticform[comment]' => 'Hello'], ['HTTP_DNT' => '1']);

        $this->assertNotInstanceOf(Cookie::class, $this->client->getCookieJar()->get('mautic_device_id'));

        $this->em->clear();
        $submission = $this->getContainer()->get(SubmissionRepository::class)->findOneBy(['form' => $formId]);
        $this->assertInstanceOf(Submission::class, $submission);
        $this->assertNotInstanceOf(IpAddress::class, $submission->getIpAddress());
        $this->assertNotInstanceOf(Lead::class, $submission->getLead());
        $this->assertSame([], $this->getContainer()->get(LeadRepository::class)->findAll());
    }

    public function testUntrackedVisitorCanSubmitFormWithFieldsHiddenByProgressiveProfiling(): void
    {
        // Only the first field is shown, so the second required field can't block the submission
        $this->client->request(Request::METHOD_POST, '/api/forms/new', [
            'name'                      => 'Trackability form',
            'formType'                  => 'standalone',
            'isPublished'               => true,
            'inKioskMode'               => 0,
            'progressiveProfilingLimit' => 1,
            'fields'                    => [
                [
                    'label'        => 'Email',
                    'type'         => 'email',
                    'alias'        => 'email',
                    'mappedObject' => 'contact',
                    'mappedField'  => 'email',
                    'isRequired'   => true,
                ],
                [
                    'label'        => 'First name',
                    'type'         => 'text',
                    'alias'        => 'firstname',
                    'mappedObject' => 'contact',
                    'mappedField'  => 'firstname',
                    'isRequired'   => true,
                ],
            ],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $formId = (int) json_decode((string) $this->client->getResponse()->getContent(), true)['form']['id'];

        $this->logoutUser();
        $crawler = $this->client->request(Request::METHOD_GET, "/form/{$formId}", [], [], ['HTTP_DNT' => '1']);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('[name="mauticform[firstname]"]'));

        $form = $crawler->filter('form[id=mauticform_trackabilityform]')->form();
        $form->setValues(['mauticform[email]' => 'visitor@example.com']);
        $this->client->submit($form, [], ['HTTP_DNT' => '1']);
        $this->assertResponseIsSuccessful();

        $this->em->clear();
        $submission = $this->getContainer()->get(SubmissionRepository::class)->findOneBy(['form' => $formId]);
        $this->assertInstanceOf(Submission::class, $submission);
        $this->assertSame('visitor@example.com', $submission->getLead()?->getEmail());
    }

    public function testPointsChangedByFormAndCampaignActionsKeepNoIpForUntrackedVisitor(): void
    {
        // The form's "Adjust contact's points" action and a campaign "Change points" action both log points with an IP
        $this->client->request(Request::METHOD_POST, '/api/forms/new', [
            'name'        => 'Trackability form',
            'formType'    => 'campaign',
            'isPublished' => true,
            'fields'      => [[
                'label'        => 'Email',
                'type'         => 'email',
                'alias'        => 'email',
                'mappedObject' => 'contact',
                'mappedField'  => 'email',
            ]],
            'actions'     => [[
                'name'       => 'Adjust points',
                'type'       => 'lead.pointschange',
                'properties' => ['operator' => 'plus', 'points' => 3],
            ]],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $formId = (int) json_decode((string) $this->client->getResponse()->getContent(), true)['form']['id'];
        $this->createCampaignChangingPointsOnSubmit($formId);

        $this->logoutUser();
        $this->submitForm($formId, ['mauticform[email]' => 'visitor@example.com'], ['HTTP_DNT' => '1', 'REMOTE_ADDR' => '203.0.113.9']);

        $this->em->clear();
        $contact = $this->getContainer()->get(LeadRepository::class)->findOneBy(['email' => 'visitor@example.com']);
        $this->assertInstanceOf(Lead::class, $contact);
        $this->assertSame(7, $contact->getPoints());

        $pointsChangeLogs = $this->getContainer()->get(PointsChangeLogRepository::class)->findBy(['lead' => $contact]);
        $this->assertEqualsCanonicalizing(['campaign', 'form'], array_map(static fn (PointsChangeLog $log): string => $log->getType(), $pointsChangeLogs));
        foreach ($pointsChangeLogs as $pointsChangeLog) {
            $this->assertNotInstanceOf(IpAddress::class, $pointsChangeLog->getIpAddress(), $pointsChangeLog->getType());
        }
        $this->assertNotInstanceOf(IpAddress::class, $this->getContainer()->get(IpAddressRepository::class)->findOneBy(['ipAddress' => '203.0.113.9']));
    }

    public function testFormActionsUpdateTheExistingContactMatchedByEmailForUntrackedVisitor(): void
    {
        $existingContact = new Lead();
        $existingContact->setEmail('returning@example.com');
        $this->em->persist($existingContact);
        $this->em->flush();

        $this->client->request(Request::METHOD_POST, '/api/forms/new', [
            'name'        => 'Trackability form',
            'formType'    => 'standalone',
            'isPublished' => true,
            'fields'      => [[
                'label'        => 'Email',
                'type'         => 'email',
                'alias'        => 'email',
                'mappedObject' => 'contact',
                'mappedField'  => 'email',
            ]],
            'actions'     => [
                [
                    'name'       => 'Adjust points',
                    'type'       => 'lead.pointschange',
                    'properties' => ['operator' => 'plus', 'points' => 3],
                ],
                [
                    'name'       => 'Update contact',
                    'type'       => 'lead.updatelead',
                    'properties' => ['lastname' => 'Returning'],
                ],
            ],
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());
        $formId = (int) json_decode((string) $this->client->getResponse()->getContent(), true)['form']['id'];

        $this->logoutUser();
        $this->submitForm($formId, ['mauticform[email]' => 'returning@example.com'], ['HTTP_DNT' => '1']);

        $this->em->clear();
        $contacts = $this->getContainer()->get(\Mautic\LeadBundle\Entity\LeadRepository::class)->findAll();
        $this->assertCount(1, $contacts);
        $this->assertSame($existingContact->getId(), $contacts[0]->getId());
        $this->assertSame(3, $contacts[0]->getPoints());
        $this->assertSame('Returning', $contacts[0]->getLastname());
    }

    /**
     * @return iterable<string, array{bool, array<string, string>, bool}>
     */
    public static function trackingPermissionProvider(): iterable
    {
        yield 'standard form, Do Not Track' => [false, ['HTTP_DNT' => '1'], false];
        yield 'standard form, Global Privacy Control' => [false, ['HTTP_SEC_GPC' => '1'], false];
        yield 'kiosk form, trackable visitor' => [true, [], false];
        yield 'kiosk form, Do Not Track' => [true, ['HTTP_DNT' => '1'], false];
        yield 'standard form, trackable visitor, submitters not tracked' => [false, [], false];
        yield 'kiosk form, trackable visitor, submitters not tracked' => [true, [], false];
        yield 'standard form, Do Not Track, submitters not tracked' => [false, ['HTTP_DNT' => '1'], false];
        yield 'standard form, trackable visitor' => [false, [], true];
    }

    /**
     * Evidence for the Privacy Project (2a): no tracking cookie is set before the visitor allows tracking.
     *
     * The cookie jar holds every Set-Cookie header the visitor received while viewing and submitting the form.
     *
     * @param array<string, string> $server
     */
    #[DataProvider('trackingPermissionProvider')]
    public function testNoTrackingCookieIsSetUnlessTrackingIsPermitted(bool $inKioskMode, array $server, bool $trackingPermitted): void
    {
        $formId = $this->createForm([[
            'label'        => 'Email',
            'type'         => 'email',
            'alias'        => 'email',
            'mappedObject' => 'contact',
            'mappedField'  => 'email',
        ]], $inKioskMode);

        $this->logoutUser();
        $this->client->getCookieJar()->clear();
        $this->submitForm($formId, ['mauticform[email]' => 'visitor@example.com'], $server);

        $cookieNames     = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $this->client->getCookieJar()->all());
        $trackingCookies = array_values(array_intersect(['mautic_device_id', 'mtc_id', 'mautic_referer_id'], $cookieNames));

        $this->assertSame($trackingPermitted ? ['mautic_device_id', 'mtc_id'] : [], $trackingCookies);
    }

    private function createFormSubmitPointAction(int $formId): void
    {
        $point = new Point();
        $point->setName('Submits the form');
        $point->setType('form.submit');
        $point->setDelta(5);
        $point->setRepeatable(false);
        $point->setIsPublished(true);
        $point->setProperties(['forms' => [$formId]]);
        $this->em->persist($point);
        $this->em->flush();
    }

    private function createCampaignChangingPointsOnSubmit(int $formId): void
    {
        $form = $this->em->getReference(Form::class, $formId);

        $campaign = new Campaign();
        $campaign->setName('Change points on submit');
        $campaign->setIsPublished(true);
        $this->assertInstanceOf(Form::class, $form);
        $campaign->addForm($form);

        $decision = new Event();
        $decision->setName('Submits the form');
        $decision->setType('form.submit');
        $decision->setEventType('decision');
        $decision->setOrder(1);
        $decision->setProperties(['forms' => [$formId]]);
        $decision->setCampaign($campaign);

        $action = new Event();
        $action->setName('Add points');
        $action->setType('lead.changepoints');
        $action->setEventType('action');
        $action->setOrder(2);
        $action->setParent($decision);
        $action->setDecisionPath('yes');
        $action->setTriggerMode('immediate');
        $action->setProperties(['points' => 4]);
        $action->setCampaign($campaign);
        $decision->addChild($action);

        $campaign->addEvent(1, $decision);
        $campaign->addEvent(2, $action);

        $this->em->persist($campaign);
        $this->em->persist($decision);
        $this->em->persist($action);
        $this->em->flush();
        $this->em->clear();
    }

    private function createPointTrigger(): void
    {
        // A 0-point trigger fires for every new contact
        $trigger = new Trigger();
        $trigger->setName('Tag new contacts');
        $trigger->setPoints(0);
        $trigger->setIsPublished(true);

        $event = new TriggerEvent();
        $event->setName('Add a tag');
        $event->setType('lead.changetags');
        $event->setProperties(['add_tags' => ['new-contact'], 'remove_tags' => []]);
        $event->setTrigger($trigger);
        $trigger->addTriggerEvent('new', $event);

        $this->em->persist($trigger);
        $this->em->persist($event);
        $this->em->flush();
    }

    /**
     * @param list<array<string, string>> $fields
     * @param list<array<string, mixed>>  $actions
     */
    private function createForm(array $fields, bool $inKioskMode = false, array $actions = []): int
    {
        $this->client->request(Request::METHOD_POST, '/api/forms/new', [
            'name'        => 'Trackability form',
            'formType'    => 'standalone',
            'isPublished' => true,
            'inKioskMode' => $inKioskMode,
            'fields'      => $fields,
            'actions'     => $actions,
        ]);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED, (string) $this->client->getResponse()->getContent());

        return (int) json_decode((string) $this->client->getResponse()->getContent(), true)['form']['id'];
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $server
     */
    private function submitForm(int $formId, array $values, array $server): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, "/form/{$formId}", [], [], $server);
        $this->assertResponseIsSuccessful();

        $form = $crawler->filter('form[id=mauticform_trackabilityform]')->form();
        $form->setValues($values);
        $this->client->submit($form, [], $server);
        $this->assertResponseIsSuccessful();
    }
}
