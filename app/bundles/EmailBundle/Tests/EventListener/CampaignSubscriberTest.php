<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Doctrine\Common\Collections\ArrayCollection;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\LeadEventLog;
use Mautic\CampaignBundle\Event\PendingEvent;
use Mautic\CampaignBundle\EventCollector\Accessor\Event\ActionAccessor;
use Mautic\CampaignBundle\Executioner\RealTimeExecutioner;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\EventListener\CampaignSubscriber;
use Mautic\EmailBundle\Exception\EmailCouldNotBeSentException;
use Mautic\EmailBundle\Helper\MarketingEmailLock;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\Model\SendEmailToUser;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\LeadModel;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CampaignSubscriberTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&SendEmailToUser
     */
    private \PHPUnit\Framework\MockObject\MockObject $sendEmailToUser;

    private CampaignSubscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sendEmailToUser     = $this->createMock(SendEmailToUser::class);

        $this->subscriber = new CampaignSubscriber(
            $this->createStub(EmailModel::class),
            $this->createStub(RealTimeExecutioner::class),
            $this->sendEmailToUser,
            $this->createStub(TranslatorInterface::class),
            $this->createStub(LeadModel::class),
            $this->createStub(StatRepository::class)
        );
    }

    public function testLegacySixArgumentConstructorRemainsSupported(): void
    {
        $subscriber = new CampaignSubscriber(
            $this->createStub(EmailModel::class),
            $this->createStub(RealTimeExecutioner::class),
            $this->sendEmailToUser,
            $this->createStub(TranslatorInterface::class),
            $this->createStub(LeadModel::class),
            $this->createStub(StatRepository::class)
        );
        $subscriber->onEmailPreSend();
        $this->assertSame(6, (new \ReflectionMethod(CampaignSubscriber::class, '__construct'))->getNumberOfRequiredParameters());
    }

    public function testOnCampaignTriggerActionSendEmailToUserWithWrongEventType(): void
    {
        $eventAccessor = $this->createStub(ActionAccessor::class);
        $event         = new Event();
        $lead          = (new Lead())->setEmail('tester@mautic.org');

        $event->setType(Event::TYPE_ACTION);

        $leadEventLog = $this->createMock(LeadEventLog::class);
        $leadEventLog
            ->method('getLead')
            ->willReturn($lead);
        $leadEventLog
            ->method('getId')
            ->willReturn(6);

        $logs = new ArrayCollection([$leadEventLog]);

        $pendingEvent = new PendingEvent($eventAccessor, $event, $logs);
        $this->subscriber->onCampaignTriggerActionSendEmailToUser($pendingEvent);

        $this->assertCount(0, $pendingEvent->getSuccessful());
        $this->assertCount(0, $pendingEvent->getFailures());
    }

    public function testOnCampaignTriggerActionSendEmailToUserWithSendingTheEmail(): void
    {
        $eventAccessor = $this->createStub(ActionAccessor::class);
        $event         = (new Event())->setType('email.send.to.user');
        $lead          = (new Lead())->setEmail('tester@mautic.org');

        $leadEventLog = $this->createMock(LeadEventLog::class);
        $leadEventLog
            ->method('getLead')
            ->willReturn($lead);
        $leadEventLog
            ->method('getId')
            ->willReturn(0);
        $leadEventLog
            ->method('setIsScheduled')
            ->with(false)
            ->willReturn($leadEventLog);

        $logs = new ArrayCollection([$leadEventLog]);

        $pendingEvent = new PendingEvent($eventAccessor, $event, $logs);
        $this->subscriber->onCampaignTriggerActionSendEmailToUser($pendingEvent);

        $this->assertCount(1, $pendingEvent->getSuccessful());
        $this->assertCount(0, $pendingEvent->getFailures());
    }

    public function testOnCampaignTriggerActionSendEmailToUserWithError(): void
    {
        $eventAccessor = $this->createStub(ActionAccessor::class);
        $event         = (new Event())->setType('email.send.to.user');
        $lead          = (new Lead())->setEmail('tester@mautic.org');

        $leadEventLog = $this->createMock(LeadEventLog::class);
        $leadEventLog
            ->method('getLead')
            ->willReturn($lead);
        $leadEventLog
            ->method('getId')
            ->willReturn(0);
        $leadEventLog
            ->method('setIsScheduled')
            ->with(false)
            ->willReturn($leadEventLog);
        $leadEventLog
            ->method('getMetadata')
            ->willReturn([]);

        $logs = new ArrayCollection([$leadEventLog]);

        $this->sendEmailToUser->expects($this->once())
            ->method('sendEmailToUsers')
            ->with([], $lead)
            ->willThrowException(new EmailCouldNotBeSentException('Something happened'));

        $pendingEvent = new PendingEvent($eventAccessor, $event, $logs);
        $this->subscriber->onCampaignTriggerActionSendEmailToUser($pendingEvent);

        $this->assertCount(0, $pendingEvent->getSuccessful());

        $failures = $pendingEvent->getFailures();
        $this->assertCount(1, $failures);
        /** @var LeadEventLog $failure */
        $failure    = $failures->first();
        $failedLead = $failure->getLead();
        $this->assertInstanceOf(Lead::class, $failedLead);

        $this->assertSame('tester@mautic.org', $failedLead->getEmail());
    }

    /**
     * @throws \Mautic\CampaignBundle\Executioner\Exception\NoContactsFoundException
     * @throws \Doctrine\ORM\ORMException
     */
    public function testOnCampaignTriggerActionSendEmailToContactWithWrongEventType(): void
    {
        $eventAccessor = $this->createStub(ActionAccessor::class);
        $event         = new Event();
        $lead          = (new Lead())->setEmail('tester@mautic.org');

        $leadEventLog = $this->createMock(LeadEventLog::class);
        $leadEventLog
            ->method('getLead')
            ->willReturn($lead);
        $leadEventLog
            ->method('getId')
            ->willReturn(6);

        $logs = new ArrayCollection([$leadEventLog]);

        $pendingEvent = new PendingEvent($eventAccessor, $event, $logs);
        $this->subscriber->onCampaignTriggerActionSendEmailToContact($pendingEvent);

        $this->assertCount(0, $pendingEvent->getSuccessful());
        $this->assertCount(0, $pendingEvent->getFailures());
    }

    public function testReleaseFailureStillFreesEveryContactGroup(): void
    {
        $directory = sys_get_temp_dir().'/mautic-campaign-cleanup-'.bin2hex(random_bytes(6));
        mkdir($directory, 0775, true);
        $paths = $this->createStub(\Mautic\CoreBundle\Helper\PathsHelper::class);
        $paths->method('getSystemPath')->willReturn($directory.'/cache');
        $parameters = $this->createStub(\Mautic\CoreBundle\Helper\CoreParametersHelper::class);
        $parameters->method('get')->willReturnMap([['cache_adapter', 'mautic.cache.adapter.filesystem']]);
        $other = new MarketingEmailLock($paths, $parameters);
        $failure = new \RuntimeException('First contact cleanup failed.');
        $releaseErrors = [$failure, new \RuntimeException('Second contact cleanup failed.')];
        $realStore = new \Symfony\Component\Lock\Store\FlockStore($directory.'/run');
        $store = $this->createStub(\Symfony\Component\Lock\PersistingStoreInterface::class);
        $store->method('save')->willReturnCallback($realStore->save(...));
        $store->method('exists')->willReturnCallback($realStore->exists(...));
        $store->method('putOffExpiration')->willReturnCallback($realStore->putOffExpiration(...));
        $store->method('delete')->willReturnCallback(static function (\Symfony\Component\Lock\Key $key) use ($realStore, &$releaseErrors): void {
            $realStore->delete($key);
            if ($error = array_shift($releaseErrors)) {
                throw $error;
            }
        });
        $guard = new MarketingEmailLock($paths, $parameters, factory: new \Symfony\Component\Lock\LockFactory($store));
        $email = $this->createStub(\Mautic\EmailBundle\Entity\Email::class);
        $email->method('isPublished')->willReturn(true);
        $email->method('getVariantChildren')->willReturn(new ArrayCollection());
        $email->method('getCategory')->willReturn(null);
        $emailModel = $this->createStub(EmailModel::class);
        $emailModel->method('getEntity')->willReturn($email);
        $stats = $this->createStub(StatRepository::class);
        $stats->method('getSentCountForContacts')->willReturn([]);
        $emailModel->method('getStatRepository')->willReturn($stats);
        $emailModel->method('sendEmail')->willReturn([]);
        $subscriber = new CampaignSubscriber($emailModel, $this->createStub(RealTimeExecutioner::class), $this->sendEmailToUser, $this->createStub(TranslatorInterface::class), $this->createStub(LeadModel::class), $stats, $guard);
        $logs = [];
        foreach ([1, 2] as $contactId) {
            $lead = $this->createStub(Lead::class);
            $lead->method('getId')->willReturn($contactId);
            $lead->method('getProfileFields')->willReturn(['email' => 'contact'.$contactId.'@example.test']);
            $lead->method('getPrimaryIdentifier')->willReturn('contact'.$contactId.'@example.test');
            $lead->method('getOwner')->willReturn(null);
            $log = $this->createStub(LeadEventLog::class);
            $log->method('getId')->willReturn($contactId);
            $log->method('getLead')->willReturn($lead);
            $log->method('setIsScheduled')->willReturnSelf();
            $logs[$contactId] = $log;
        }
        $event = (new Event())->setType('email.send');
        $event->setProperties(['email' => 10, 'email_type' => \Mautic\EmailBundle\Helper\MailHelper::EMAIL_TYPE_MARKETING]);
        $pending = new PendingEvent($this->createStub(ActionAccessor::class), $event, new ArrayCollection($logs));

        try {
            try {
                $subscriber->onCampaignTriggerActionSendEmailToContact($pending);
                $this->fail('The first cleanup error must reach the caller.');
            } catch (\RuntimeException $exception) {
                $this->assertSame($failure, $exception->getPrevious());
            }
            $this->assertCount(2, $pending->getSuccessful());
            $available = $other->acquire([10], 2);
            $this->assertNotNull($available, 'The second contact must be released despite the first cleanup error.');
            $other->release($available);
            $sameWorker = $guard->acquire([10], 1);
            $this->assertNotNull($sameWorker, 'Draining the chunk must also clear recipient bookkeeping.');
            $guard->release($sameWorker);
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($directory);
        }
    }
}
