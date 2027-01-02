<?php

declare(strict_types=1);

namespace Mautic\WebhookBundle\Tests\Functional\Model;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Mautic\CoreBundle\Entity\NotificationRepository;
use Mautic\CoreBundle\Test\Guzzle\ClientMockTrait;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\UserBundle\Entity\User;
use Mautic\WebhookBundle\Entity\Event;
use Mautic\WebhookBundle\Entity\Log;
use Mautic\WebhookBundle\Entity\Webhook;
use Mautic\WebhookBundle\Event\WebhookEvent;
use Mautic\WebhookBundle\Model\WebhookModel;
use Mautic\WebhookBundle\WebhookEvents;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class WebhookModelProcessFailureTest extends MauticMysqlTestCase
{
    use ClientMockTrait;

    private const WEBHOOK_URL = 'https://8.8.8.8';

    private WebhookModel $webhookModel;

    protected function setUp(): void
    {
        $this->configParams['queue_mode']             = WebhookModel::IMMEDIATE_PROCESS;
        $this->configParams['disable_auto_unpublish'] = 'testDisableAutoUnpublishIsEnabled' === $this->name();
        $this->configParams['webhook_disable_limit']  = match ($this->name()) {
            'testStopMessageNamesTheLogMaximumWhenItIsLower' => 100,
            'testWebhookIsNeverStoppedWithoutADisableLimit'  => 0,
            default                                          => 2,
        };
        $this->configParams['webhook_log_max'] = 'testStopMessageNamesTheLogMaximumWhenItIsLower' === $this->name() ? 3 : 1000;
        parent::setUp();

        $this->webhookModel = self::$kernel->getContainer()->get(WebhookModel::class);
    }

    /**
     * The disable limit is 2 here. The failed call counts itself, whether the endpoint answers with an error or not at all.
     *
     * @param array<int> $logStatusCodes
     */
    #[DataProvider('dataFailureWithPreviousLogs')]
    public function testFailureWithPreviousLogs(Response|ConnectException $answer, array $logStatusCodes, bool $expectedIsPublished): void
    {
        $this->getClientMockHandler()->append($answer);
        $webhook = $this->createWebhook();
        $webhook->setUnHealthySince(new \DateTimeImmutable());
        foreach ($logStatusCodes as $logStatusCode) {
            $this->createWebhookLog($webhook, $logStatusCode);
        }

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertSame($expectedIsPublished, $webhook->getIsPublished());
        $this->assertTrue($expectedIsPublished || null !== $webhook->getMarkedUnhealthyAt(), 'A stopped webhook is marked unhealthy.');
        $this->assertLoggedStatusCodes([...$logStatusCodes, $answer instanceof Response ? $answer->getStatusCode() : 'N/A']);
    }

    /**
     * Returns the answer to the call, the status codes already logged and whether the webhook stays published.
     *
     * @return iterable<string, array{Response|ConnectException, array<int>, bool}>
     */
    public static function dataFailureWithPreviousLogs(): iterable
    {
        $answers = [
            'error answer' => new Response(401),
            'no answer'    => new ConnectException('Connection refused', new Request('POST', self::WEBHOOK_URL)),
        ];

        foreach ($answers as $name => $answer) {
            yield $name.', no previous logs' => [$answer, [], true];
            yield $name.', previous call successful' => [$answer, [403, 200], true];
            yield $name.', previous call failed' => [$answer, [403], false];
            yield $name.', previous call failed after a successful one' => [$answer, [200, 403], false];
        }
    }

    /**
     * A webhook not edited recently stays published and is marked unhealthy when its first answer fails, because the disable limit is not reached yet.
     */
    public function testWebhookStaysPublishedAfterItsFirstFailedAnswer(): void
    {
        $this->getClientMockHandler()->append(new Response(500));
        $webhook = $this->createWebhook();

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertTrue($webhook->getIsPublished());
        $this->assertInstanceOf(\DateTimeImmutable::class, $webhook->getMarkedUnhealthyAt());
        $this->assertLoggedStatusCodes([500]);
    }

    public function test404DoesNotProduceRedundantLog(): void
    {
        $this->getClientMockHandler()->append(new Response(404));

        $webhook = $this->createWebhook();
        $webhook->setUnHealthySince(new \DateTimeImmutable());
        $this->createWebhookLog($webhook, 401);

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertFalse($webhook->getIsPublished());
        $this->assertLoggedStatusCodes([401, 404]);
    }

    public function testWebhookIsNotUnpublishedIfModifiedRecently(): void
    {
        $this->getClientMockHandler()->append(new Response(401));
        $webhook = $this->createWebhook();
        $webhook->setDateModified(new \DateTime('-1 day'));
        $this->createWebhookLog($webhook, 401);

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertTrue($webhook->getIsPublished());
        $this->assertLoggedStatusCodes([401, 401]);
    }

    public function testWebhookIsUnpublishedIfNotModifiedRecently(): void
    {
        $this->getClientMockHandler()->append(new Response(401));
        $webhook = $this->createWebhook();
        $webhook->setUnHealthySince(new \DateTimeImmutable());
        $this->createWebhookLog($webhook, 401);

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertFalse($webhook->getIsPublished());
        $this->assertLoggedStatusCodes([401, 401]);
    }

    public function testDisableAutoUnpublishIsEnabled(): void
    {
        $this->getClientMockHandler()->append(new Response(401));
        $webhook = $this->createWebhook();
        $this->createWebhookLog($webhook, 401);

        $this->em->flush();
        $this->processWebhook($webhook);

        $this->assertTrue($webhook->getIsPublished());
        $this->assertLoggedStatusCodes([401, 401]);
    }

    /**
     * Only 3 logs are kept here, so the third failed call in a row stops the webhook, and the message says 3 and not the disable limit of 100.
     */
    public function testStopMessageNamesTheLogMaximumWhenItIsLower(): void
    {
        $this->getClientMockHandler()->append(new Response(500), $this->createConnectException(), $this->createConnectException());
        $webhook = $this->createWebhook();

        $this->processWebhook($webhook);
        $this->processWebhook($webhook);
        $this->assertTrue($webhook->getIsPublished());

        $this->processWebhook($webhook);
        $this->assertFalse($webhook->getIsPublished());

        $lastLog = $this->em->getRepository(Log::class)->findOneBy([], ['id' => 'DESC']);
        $this->assertInstanceOf(Log::class, $lastLog);
        $this->assertSame(
            'Connection refused '.self::getContainer()->get(TranslatorInterface::class)->trans('mautic.webhook.killed', ['%limit%' => 3]),
            $lastLog->getNote()
        );
    }

    public function testWebhookIsNeverStoppedWithoutADisableLimit(): void
    {
        $this->getClientMockHandler()->append(new Response(500), $this->createConnectException());
        $webhook = $this->createWebhook();

        $this->processWebhook($webhook);
        $this->processWebhook($webhook);

        $this->assertTrue($webhook->getIsPublished());
        $this->assertLoggedStatusCodes([500, 'N/A']);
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

    /**
     * The 410 answer is also the second failed call in a row here, which is the disable limit. The webhook is stopped once, for the 410.
     */
    public function testWebhookGoneAtTheDisableLimitIsStoppedOnce(): void
    {
        $this->getClientMockHandler()->append(new Response(410));
        $webhook = $this->createWebhook();
        $this->createWebhookLog($webhook, 500);
        $this->em->flush();

        $stopReasons = [];
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(
            WebhookEvents::WEBHOOK_KILL,
            static function (WebhookEvent $event) use (&$stopReasons): void {
                $stopReasons[] = $event->getReason();
            }
        );

        $this->processWebhook($webhook);

        $this->assertFalse($webhook->getIsPublished());
        $this->assertInstanceOf(\DateTimeImmutable::class, $webhook->getMarkedUnhealthyAt());
        $this->assertSame(['mautic.webhook.stopped.reason.410'], $stopReasons);
    }

    /**
     * Returns a webhook whose URL has an IP address, so that no test needs a DNS server.
     */
    private function createWebhook(): Webhook
    {
        $user = $this->em->getRepository(User::class)->findOneBy([]);

        $webhook = new Webhook();
        $webhook->setCreatedBy($user);
        $webhook->setName('Test');
        $webhook->setWebhookUrl(self::WEBHOOK_URL);
        $webhook->setSecret('secret');
        $webhook->setDateModified(new \DateTime('-1 week'));
        $this->em->persist($webhook);
        $this->em->flush();
        $webhook->setChanges([]);

        return $webhook;
    }

    private function createConnectException(): ConnectException
    {
        return new ConnectException('Connection refused', new Request('POST', self::WEBHOOK_URL));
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

    /**
     * Checks the status codes of all logs, oldest first. The code of a call without an answer is "N/A".
     *
     * @param array<int|string> $expectedStatusCodes
     */
    private function assertLoggedStatusCodes(array $expectedStatusCodes): void
    {
        $this->assertSame(
            array_map(strval(...), $expectedStatusCodes),
            array_map(static fn (Log $log): string => (string) $log->getStatusCode(), $this->em->getRepository(Log::class)->findBy([], ['id' => 'ASC']))
        );
    }
}
