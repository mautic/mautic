<?php

declare(strict_types=1);

namespace Mautic\WebhookBundle\Tests\Functional\Model;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\Entity\NotificationRepository;
use Mautic\CoreBundle\Test\Guzzle\ClientMockTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use Mautic\WebhookBundle\Entity\Event;
use Mautic\WebhookBundle\Entity\Log;
use Mautic\WebhookBundle\Entity\Webhook;
use Mautic\WebhookBundle\Model\WebhookModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\Translation\TranslatorInterface;

final class WebhookModelProcessFailureTest extends MauticMysqlTestCase
{
    use ClientMockTrait;

    private WebhookModel $webhookModel;

    private MockHandler $clientMockHandler;

    protected function setUp(): void
    {
        $this->configParams['queue_mode']             = WebhookModel::IMMEDIATE_PROCESS;
        $this->configParams['disable_auto_unpublish'] = 'testDisableAutoUnpublishIsEnabled' === $this->name();
        $this->configParams['webhook_disable_limit']  = 2;
        parent::setUp();

        $this->webhookModel                = self::$kernel->getContainer()->get(WebhookModel::class);
        $this->clientMockHandler           = new MockHandler();
    }

    /**
     * @param array<int> $logStatusCodes
     */
    #[DataProvider('dataFailureWithPreviousLogs')]
    public function testFailureWithPreviousLogs(array $logStatusCodes, bool $expectedIsPublished, int $expectedNumberOfLogs): void
    {
        $this->clientMockHandler->append(new Response(401));
        $webhook = $this->createWebhook();
        $webhook->setUnHealthySince(new \DateTimeImmutable());
        foreach ($logStatusCodes as $logStatusCode) {
            $this->createWebhookLog($webhook, $logStatusCode);
        }

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertSame($expectedIsPublished, $webhook->getIsPublished());
        $this->assertNumberOfLogs($expectedNumberOfLogs);
    }

    /**
     * @return iterable<mixed>
     */
    public static function dataFailureWithPreviousLogs(): iterable
    {
        yield 'no previous logs' => [[], true, 1];
        yield 'at least one successful previous log' => [[200, 403], true, 3];
        yield 'all failed previous logs' => [[401, 403], false, 3];
    }

    /**
     * A webhook not edited recently stays published and is marked unhealthy when its first answer fails, because the disable limit is not reached yet.
     */
    public function testWebhookStaysPublishedAfterItsFirstFailedAnswer(): void
    {
        $this->getClientMockHandler()->append(new Response(500));
        $webhook = $this->createWebhook();
        $webhook->setWebhookUrl('https://8.8.8.8');

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertTrue($webhook->getIsPublished());
        $this->assertInstanceOf(\DateTimeImmutable::class, $webhook->getMarkedUnhealthyAt());
        $this->assertNumberOfLogs(1);
    }

    public function test404DoesNotProduceRedundantLog(): void
    {
        $this->clientMockHandler->append(new Response(404));

        $webhook = $this->createWebhook();
        $webhook->setUnHealthySince(new \DateTimeImmutable());
        $this->createWebhookLog($webhook, 401);
        $this->createWebhookLog($webhook, 401);

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertFalse($webhook->getIsPublished());
        $this->assertNumberOfLogs(3);
    }

    public function testWebhookIsNotUnpublishedIfModifiedRecently(): void
    {
        $webhook = $this->createWebhook();
        $webhook->setDateModified(new \DateTime('-1 day'));
        $this->createWebhookLog($webhook, 401);
        $this->createWebhookLog($webhook, 401);

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertTrue($webhook->getIsPublished());
        $this->assertNumberOfLogs(3);
    }

    public function testWebhookIsUnpublishedIfNotModifiedRecently(): void
    {
        $webhook = $this->createWebhook();
        $webhook->setUnHealthySince(new \DateTimeImmutable());
        $this->createWebhookLog($webhook, 401);
        $this->createWebhookLog($webhook, 401);

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertFalse($webhook->getIsPublished());
        $this->assertNumberOfLogs(3);
    }

    public function testDisableAutoUnpublishIsEnabled(): void
    {
        $webhook = $this->createWebhook();
        $this->createWebhookLog($webhook, 401);
        $this->createWebhookLog($webhook, 401);

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertTrue($webhook->getIsPublished());
        $this->assertNumberOfLogs(3);
    }

    /**
     * A webhook that was never marked unhealthy is stopped and its owner is notified once, whether its endpoint answers 410 or keeps failing.
     *
     * @param array<int> $logStatusCodes
     */
    #[DataProvider('dataStopOfAWebhookNeverMarkedUnhealthy')]
    public function testWebhookNeverMarkedUnhealthyIsStoppedAndItsOwnerNotified(int $statusCode, array $logStatusCodes): void
    {
        $this->getClientMockHandler()->append(new Response($statusCode));
        $webhook = $this->createWebhook();
        $webhook->setWebhookUrl('https://8.8.8.8');
        foreach ($logStatusCodes as $logStatusCode) {
            $this->createWebhookLog($webhook, $logStatusCode);
        }

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertFalse($webhook->getIsPublished());
        $this->assertSame(
            [self::getContainer()->get(TranslatorInterface::class)->trans('mautic.webhook.stopped')],
            array_column(self::getContainer()->get(NotificationRepository::class)->getNotifications($webhook->getCreatedBy()), 'header')
        );
    }

    /**
     * Returns the status code the endpoint answers and the status codes already logged, for each way a webhook is stopped.
     *
     * @return iterable<string, array{int, array<int>}>
     */
    public static function dataStopOfAWebhookNeverMarkedUnhealthy(): iterable
    {
        yield 'endpoint gone after a successful call' => [410, [200]];
        yield 'endpoint failing again' => [500, [500]];
    }

    private function createWebhook(): Webhook
    {
        $user = $this->em->getRepository(User::class)->findOneBy([]);

        $webhook = new Webhook();
        $webhook->setCreatedBy($user);
        $webhook->setName('Test');
        $webhook->setWebhookUrl('https://domain.tld');
        $webhook->setSecret('secret');
        $webhook->setDateModified(new \DateTime('-1 week'));
        $this->em->persist($webhook);
        $this->em->flush();
        $webhook->setChanges([]);

        return $webhook;
    }

    private function createWebhookEvent(Webhook $webhook): Event
    {
        $event = new Event();
        $event->setWebhook($webhook);
        $event->setEventType('type');
        $this->em->persist($event);

        return $event;
    }

    private function createWebhookLog(Webhook $webhook, int $statusCode): void
    {
        $log = new Log();
        $log->setWebhook($webhook);
        $log->setStatusCode($statusCode);
        $this->em->persist($log);
    }

    private function processWebhook(Webhook $webhook): void
    {
        $event = $this->createWebhookEvent($webhook);
        $queue = $this->webhookModel->queueWebhook($webhook, $event, []);
        $this->webhookModel->processWebhook($webhook, $queue);
    }

    private function assertNumberOfLogs(int $expectedNumberOfLogs): void
    {
        $this->assertSame($expectedNumberOfLogs, $this->em->getRepository(Log::class)->count([]));
    }
}
