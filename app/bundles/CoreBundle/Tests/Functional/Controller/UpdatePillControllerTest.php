<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Helper\UpdateHelper;
use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\UserEntityTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;

final class UpdatePillControllerTest extends MauticMysqlTestCase
{
    use UserEntityTrait;

    public function testUpdatePillRendersOnFullPage(): void
    {
        $this->enableUpdateNotice('https://www.mautic.org/blog/');

        $crawler = $this->client->request(Request::METHOD_GET, '/s/dashboard');

        $this->assertResponseIsSuccessful();
        $pill = $crawler->filter('li[data-update-pill]');
        $this->assertCount(1, $pill);
        $this->assertStringNotContainsString('hide', (string) $pill->attr('class'));
        $this->assertCount(1, $pill->filter('a.announcement-pill[href="https://www.mautic.org/blog/"]'));
    }

    public function testUpdatePillRendersInFragmentResponse(): void
    {
        $this->enableUpdateNotice('https://www.mautic.org/blog/');

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/dashboard');

        $this->assertResponseIsSuccessful();
        $updatePill = $this->getUpdatePillFromFragment();
        $this->assertSame('https://www.mautic.org/blog/', (new Crawler($updatePill))->filter('a.announcement-pill')->attr('href'));
        $this->assertStringContainsString('7.1.0', $updatePill);
    }

    public function testUpdatePillDropsUnsafeAnnouncementLink(): void
    {
        $this->enableUpdateNotice('javascript:alert(1)');

        $crawler = $this->client->request(Request::METHOD_GET, '/s/dashboard');

        $this->assertResponseIsSuccessful();
        $pill = $crawler->filter('li[data-update-pill]');
        $this->assertCount(0, $pill->filter('a.announcement-pill'));
        $this->assertCount(1, $pill->filter('span.announcement-pill--static'));
    }

    public function testUpdatePillIsEmptyForNonAdminUser(): void
    {
        $this->enableUpdateNotice('https://www.mautic.org/blog/');

        $role = $this->createRole('perm_user_view');
        $user = $this->createUser('update-pill@mautic-test.com', 'update-pill', 'Update', 'Pill', $role);
        $this->em->flush();
        $this->loginOtherUser($user);

        $this->client->xmlHttpRequest(Request::METHOD_GET, '/s/dashboard');

        $this->assertResponseIsSuccessful();
        $this->assertSame('', $this->getUpdatePillFromFragment());
    }

    private function enableUpdateNotice(string $announcement): void
    {
        $updateHelper = $this->createMock(UpdateHelper::class);
        $updateHelper->method('fetchData')->willReturn([
            'version'      => '7.1.0',
            'announcement' => $announcement,
        ]);

        self::getContainer()->set(UpdateHelper::class, $updateHelper);
        self::getContainer()->get(NotificationModel::class)->setDisableUpdates(false);
    }

    private function getUpdatePillFromFragment(): string
    {
        $content = json_decode($this->client->getResponse()->getContent(), true);

        return $content['notifications']['updatePill'];
    }
}
