<?php

declare(strict_types=1);

namespace Mautic\PageBundle\Tests\Controller;

use Mautic\CoreBundle\Helper\ClickthroughHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Entity\Redirect;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class PublicControllerRedirectTest extends MauticMysqlTestCase
{
    #[DataProvider('redirectTypeOptions')]
    public function testValidationRedirectWithoutUrl(string $redirectUrl, string $expectedMessage): void
    {
        $crawler    = $this->client->request(Request::METHOD_GET, '/s/pages/new');
        $saveButton = $crawler->selectButton('Save');
        $form       = $saveButton->form();
        $form['page[title]']->setValue('Redirect test');
        $form['page[redirectType]']->setValue((string) Response::HTTP_MOVED_PERMANENTLY);
        $form['page[redirectUrl]']->setValue($redirectUrl);
        $form['page[template]']->setValue('mautic_code_mode');

        $this->client->submit($form);

        $this->assertStringContainsString($expectedMessage, (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function redirectTypeOptions(): iterable
    {
        yield 'redirect set, empty redirect URL' => ['', 'A value is required.'];
        yield 'redirect set, invalid redirect URL' => ['invalid.url', 'This value is not a valid URL.'];
        yield 'redirect set, valid redirect URL' => ['https://valid.url', 'Edit Page - Redirect test'];
    }

    public function testCreateRedirectWithNoUrlForExistingPages(): void
    {
        $page = new Page();
        $page->setTitle('Page A');
        $page->setAlias('page-a');
        $page->setIsPublished(false);
        $page->setRedirectType((string) Response::HTTP_MOVED_PERMANENTLY);
        $this->em->persist($page);
        $this->em->flush();

        $this->logoutUser();

        $this->client->request(Request::METHOD_GET, '/page-a');

        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    #[DataProvider('redirectUrlProvider')]
    public function testRedirectWithSpecialCharsInQuery(string $url): void
    {
        $redirect = new Redirect();
        $redirect->setUrl($url);
        $redirect->setRedirectId('57cf5a66a9f9414f301082cf0');
        $this->em->persist($redirect);
        $this->em->flush();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, sprintf('/r/%s', $redirect->getRedirectId()));

        $response = $this->client->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->assertSame($url, $response->getTargetUrl());
    }

    /**
     * @return iterable<string, array<string, string>>
     */
    public static function redirectUrlProvider(): iterable
    {
        yield 'The spaces in the query part must not be encoded with plus signs.' => [
            'url' => 'https://google.com?q=this%20has%20spaces',
        ];

        yield 'The dot in the query part must not be replaced with underscore.' => [
            'url' => 'https://google.com?registrants.source=email',
        ];
    }

    public function testRedirectWithCorrectHitUrl(): void
    {
        $url            = 'https://example.com/test?registrants.source=email';
        $emailAddress   = 'testemail@domain.tld';
        $lead           = new Lead();
        $lead->setEmail($emailAddress);
        $this->em->persist($lead);

        $stat = new Stat();
        $stat->setTrackingHash('62970e83798e0668813916');
        $stat->setDateSent(new \DateTime());
        $stat->setEmailAddress($emailAddress);
        $this->em->persist($stat);

        $redirect = new Redirect();
        $redirect->setUrl($url);
        $redirect->setRedirectId('57cf5a66a9f9414f301082cf0');
        $this->em->persist($redirect);
        $this->em->flush();

        $ct = $this->getEncodedClickThroughValue($stat->getTrackingHash(), $lead->getId());

        $this->logoutUser();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $ct));

        $response = $this->client->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->assertSame($url, $response->getTargetUrl(), 'The dots in the query part must be preserved.');

        $hit = $this->em->getRepository(Hit::class)->findOneBy(['url' => $url]);
        $this->assertInstanceOf(Hit::class, $hit);
    }

    #[DataProvider('privacySignalProvider')]
    public function testRedirectWithPrivacySignalHeaderTracksEmailClick(string $header, string $value, string $emailAddress, string $emailName, string $emailSubject, string $trackingHash, string $redirectId): void
    {
        $url = 'https://example.com/test?registrants.source=email';

        $lead = new Lead();
        $lead->setEmail($emailAddress);
        $this->em->persist($lead);

        $email = new Email();
        $email->setName($emailName);
        $email->setSubject($emailSubject);
        $this->em->persist($email);
        $this->em->flush();

        $stat = new Stat();
        $stat->setTrackingHash($trackingHash);
        $stat->setDateSent(new \DateTime());
        $stat->setEmailAddress($emailAddress);
        $stat->setEmail($email);
        $stat->setLead($lead);
        $this->em->persist($stat);
        $this->em->flush();

        $redirect = new Redirect();
        $redirect->setUrl($url);
        $redirect->setRedirectId($redirectId);
        $this->em->persist($redirect);
        $this->em->flush();

        $ct = ClickthroughHelper::encodeArrayForUrl(
            [
                'source'  => ['email', $email->getId()],
                'email'   => $email->getId(),
                'stat'    => $stat->getTrackingHash(),
                'lead'    => $lead->getId(),
                'channel' => [
                    'email' => $email->getId(),
                ],
            ]
        );

        $this->logoutUser();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $ct), [], [], [$header => $value]);

        $response = $this->client->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);
        $this->assertSame($url, $response->getTargetUrl());

        $hit = $this->em->getRepository(Hit::class)->findOneBy(['url' => $url]);
        $this->assertInstanceOf(Hit::class, $hit);
        $this->assertSame($email->getId(), $hit->getEmail()->getId());

        $this->em->refresh($stat);
        $this->assertTrue($stat->isRead(), 'An explicit email click should mark the email stat as read.');
    }

    public function testRedirectWithInvalidClickThroughIsTrackedWithoutPrivacySignal(): void
    {
        $url = 'https://example.com/test-invalid-clickthrough';

        $redirect = new Redirect();
        $redirect->setUrl($url);
        $redirect->setRedirectId('57cf5a66a9f9414f301082cf3');
        $this->em->persist($redirect);
        $this->em->flush();

        $this->logoutUser();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $this->getInvalidClickThroughValue()), [], [], ['REMOTE_ADDR' => '73.77.245.52']);

        $response = $this->client->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);

        $hit = $this->em->getRepository(Hit::class)->findOneBy(['url' => $url]);
        $this->assertInstanceOf(Hit::class, $hit, 'A redirect without a privacy signal is tracked.');
    }

    public function testRedirectWithInvalidClickThroughIsNotTrackedWithPrivacySignal(): void
    {
        $url = 'https://example.com/test-invalid-clickthrough-privacy';

        $redirect = new Redirect();
        $redirect->setUrl($url);
        $redirect->setRedirectId('57cf5a66a9f9414f301082cf4');
        $this->em->persist($redirect);
        $this->em->flush();

        $this->logoutUser();

        $this->client->followRedirects(false);
        $this->client->request(Request::METHOD_GET, sprintf('/r/%s?ct=%s', $redirect->getRedirectId(), $this->getInvalidClickThroughValue()), [], [], ['REMOTE_ADDR' => '73.77.245.52', 'HTTP_DNT' => '1']);

        $response = $this->client->getResponse();
        $this->assertInstanceOf(RedirectResponse::class, $response);
        self::assertResponseStatusCodeSame(Response::HTTP_FOUND);

        $hit = $this->em->getRepository(Hit::class)->findOneBy(['url' => $url]);
        $this->assertNotInstanceOf(Hit::class, $hit, 'A clickthrough value that cannot be verified is not an explicit email click, so the privacy signal still applies.');
    }

    /**
     * @return iterable<string, array{header: string, value: string, emailAddress: string, emailName: string, emailSubject: string, trackingHash: string, redirectId: string}>
     */
    public static function privacySignalProvider(): iterable
    {
        yield 'Sec-GPC header' => [
            'header'        => 'HTTP_SEC_GPC',
            'value'         => '1',
            'emailAddress'  => 'testemail@domain.tld',
            'emailName'     => 'Privacy test email',
            'emailSubject'  => 'Privacy test subject',
            'trackingHash'  => '62970e83798e0668813917',
            'redirectId'    => '57cf5a66a9f9414f301082cf1',
        ];

        yield 'DNT header' => [
            'header'        => 'HTTP_DNT',
            'value'         => '1',
            'emailAddress'  => 'testemail2@domain.tld',
            'emailName'     => 'DNT test email',
            'emailSubject'  => 'DNT test subject',
            'trackingHash'  => '62970e83798e0668813918',
            'redirectId'    => '57cf5a66a9f9414f301082cf2',
        ];
    }

    private function getEncodedClickThroughValue(string $trackingHash, int $leadId): string
    {
        return ClickthroughHelper::encodeArrayForUrl(
            [
                'source' => [],
                'email'  => null,
                'stat'   => $trackingHash,
                'lead'   => $leadId,
            ]
        );
    }

    /**
     * A clickthrough value that cannot be decoded, so the redirect cannot be
     * attributed to a tracked email click.
     */
    private function getInvalidClickThroughValue(): string
    {
        return urlencode(base64_encode('not-a-clickthrough-value'));
    }
}
