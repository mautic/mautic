<?php

declare(strict_types=1);

namespace Mautic\NotificationBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\NotificationBundle\Tests\NotificationTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class NotificationControllerTest extends MauticMysqlTestCase
{
    use NotificationTrait;

    /**
     * Smoke test to ensure the '/s/notifications' route loads.
     */
    public function testIndexRouteSuccessfullyLoads(): void
    {
        $this->client->request(Request::METHOD_GET, '/s/notifications');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
    }

    public function testIndexRouteCanFilterByLanguage(): void
    {
        $germanNotification = $this->createNotification($this->em);
        $germanNotification->setName('German notification');
        $germanNotification->setLanguage('de_DE');

        $englishNotification = $this->createNotification($this->em);
        $englishNotification->setName('English notification');
        $englishNotification->setLanguage('en_US');

        $this->em->flush();
        $this->em->clear();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/notifications?search=lang%3Ade');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('German notification', $crawler->text());
        $this->assertStringNotContainsString('English notification', $crawler->text());

        $crawler = $this->client->request(Request::METHOD_GET, '/s/notifications?search=%21lang%3Ade');

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('English notification', $crawler->text());
        $this->assertStringNotContainsString('German notification', $crawler->text());
    }

    /**
     * Smoke test to ensure the '/s/notifications/new' route loads.
     */
    public function testNewRouteSuccessfullyLoads(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/notifications/new');
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());
        $this->assertCount(1, $crawler->filter('#notification-preview'));
        $this->assertCount(1, $crawler->filter('[data-notification-preview="heading"]'));
        $this->assertCount(1, $crawler->filter('[data-notification-preview="message"]'));
        $this->assertCount(1, $crawler->filter('[data-notification-preview="button"].hide'));
    }

    public function testNewWebNotificationValidSubmit(): void
    {
        $crawler     = $this->client->request(Request::METHOD_GET, '/s/notifications/new');
        $formCrawler = $crawler->filter('form[name=notification]');
        $this->assertCount(1, $formCrawler);

        $form    = $formCrawler->form();
        $form->setValues([
            'notification[name]'      => 'Some Name',
            'notification[heading]'   => 'Some Heading',
            'notification[message]'   => 'some message',
        ]);
        $crawler = $this->client->submit($form);

        $this->assertStringContainsString('Some Name has been created!', $crawler->text());
    }

    public function testNewWebNotificationValidationErrors(): void
    {
        $crawler = $this->client->request(Request::METHOD_GET, '/s/notifications/new');
        $this->assertValidationErrors($crawler);
    }

    public function testEditWebNotificationValidationErrors(): void
    {
        $notification = $this->createNotification($this->em);
        $this->em->flush();
        $this->em->clear();

        $crawler = $this->client->request(Request::METHOD_GET, '/s/notifications/edit/'.$notification->getid());
        $this->assertValidationErrors($crawler);
    }

    private function assertValidationErrors(Crawler $crawler): void
    {
        $formCrawler = $crawler->filter('form[name=notification]');
        $this->assertCount(1, $formCrawler);

        // test blank errors
        $form = $formCrawler->form();
        $form->setValues([
            'notification[name]'      => '',
            'notification[heading]'   => '',
            'notification[message]'   => '',
        ]);
        $crawler     = $this->client->submit($form);
        $formCrawler = $crawler->filter('form[name=notification]');
        $this->assertCount(1, $formCrawler);
        $this->assertMatchesRegularExpression('/A name is required\./', $formCrawler->text());
        $this->assertMatchesRegularExpression('/A heading is required\./', $formCrawler->text());
        $this->assertMatchesRegularExpression('/A message is required\./', $formCrawler->text());
    }
}
