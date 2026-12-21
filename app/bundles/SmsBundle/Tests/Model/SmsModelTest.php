<?php

declare(strict_types=1);

namespace Mautic\SmsBundle\Tests\Model;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CacheBundle\Cache\CacheProviderInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\PageBundle\Model\TrackableModel;
use Mautic\SmsBundle\Collection\RecipientCollection;
use Mautic\SmsBundle\Entity\Sms;
use Mautic\SmsBundle\Entity\SmsRepository;
use Mautic\SmsBundle\Entity\StatRepository;
use Mautic\SmsBundle\Form\Type\SmsType;
use Mautic\SmsBundle\Helper\DTO\SmsRecipientDTO;
use Mautic\SmsBundle\Model\SmsModel;
use Mautic\SmsBundle\Sms\TransportChain;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class SmsModelTest extends TestCase
{
    private Stub&EntityManagerInterface $entityManger;

    private Stub&LeadModel $leadModel;

    private Stub&TrackableModel $pageTrackableModel;

    private MockObject&TransportChain $transport;

    private MockObject&CorePermissions $security;

    private MockObject&EventDispatcherInterface $dispatcher;

    private Stub&UrlGeneratorInterface $urlGenerator;

    private MockObject&TranslatorInterface $translator;

    private Stub&UserHelper $userHelper;

    private Stub&LoggerInterface $logger;

    private Stub&CoreParametersHelper $coreParametersHelper;

    private MockObject&SmsRepository $smsRepository;

    private SmsModel $smsModel;

    protected function setUp(): void
    {
        $this->pageTrackableModel   = $this->createStub(TrackableModel::class);
        $this->leadModel            = $this->createStub(LeadModel::class);
        $this->transport            = $this->createMock(TransportChain::class);
        $this->entityManger         = $this->createStub(EntityManagerInterface::class);
        $this->security             = $this->createMock(CorePermissions::class);
        $this->dispatcher           = $this->createMock(EventDispatcherInterface::class);
        $this->urlGenerator         = $this->createStub(UrlGeneratorInterface::class);
        $this->translator           = $this->createMock(TranslatorInterface::class);
        $this->userHelper           = $this->createStub(UserHelper::class);
        $this->logger               = $this->createStub(LoggerInterface::class);
        $this->coreParametersHelper = $this->createStub(CoreParametersHelper::class);
        $this->smsRepository        = $this->createMock(SmsRepository::class);
        $this->dispatcher->method('dispatch')
            ->willReturnArgument(0);
        $this->smsModel             = new SmsModel(
            $this->pageTrackableModel,
            $this->leadModel,
            $this->transport,
            $this->createStub(CacheProviderInterface::class),
            $this->entityManger,
            $this->security,
            $this->dispatcher,
            $this->urlGenerator,
            $this->translator,
            $this->userHelper,
            $this->logger,
            $this->coreParametersHelper,
            $this->smsRepository, // $smsRepository
            $this->createStub(StatRepository::class), // $statRepository
            $this->createStub(LeadListRepository::class), // $leadListRepository
        );
    }

    /**
     * Test to get lookup results when class name is sent as a parameter.
     */
    public function testGetLookupResultsWhenTypeIsClass(): void
    {
        $entities = [['name' => 'Mautic', 'id' => 1, 'language' => 'cs'], ['name' => 'Mautic MMS', 'id' => 2, 'media' => ['test.jpg'], 'language' => 'cs']];

        $this->smsRepository->expects($this->once())->method('getSmsList')
            ->with('', 10, 0, true, null)
            ->willReturn($entities);

        $this->security->expects($this->once())->method('isGranted')
            ->with('sms:smses:viewother')
            ->willReturn(true);

        $this->translator
            ->expects($this->once())
            ->method('trans')
            ->with('mautic.sms.form.mms')
            ->willReturn('MMS');

        $textMessages = $this->smsModel->getLookupResults(SmsType::class);
        $this->assertSame('Mautic', $textMessages['cs'][1], 'Mautic is the right text message name');
        $this->assertSame('[MMS] Mautic MMS', $textMessages['cs'][2], 'Mautic is the right text message name');
    }

    public function testSendSmsNotPublished(): void
    {
        $sms = new Sms();
        $sms->setIsPublished(false);
        $lead = new Lead();
        $lead->setId(1);
        $results = $this->smsModel->sendSms($sms, $lead);
        $this->assertFalse((bool) $results[1]['sent']);
        $this->assertSame('mautic.sms.campaign.failed.unpublished', $results[1]['status']);
    }

    public function testSendSMSTest(): void
    {
        $this->sendMessage();
    }

    public function testSendMMSTest(): void
    {
        $this->sendMessage(true);
    }

    public function testSendSmsReportsTransportErrorAsFailed(): void
    {
        $sms = new Sms();
        ReflectionHelper::setValue($sms, 'id', 1);
        $sms->setMessage('test');

        $lead1 = new Lead();
        $lead1->setMobile('+1234567890');
        $lead1->setId(1);

        $lead2 = new Lead();
        $lead2->setMobile('+123456790');
        $lead2->setId(2);

        $smsRepository = $this->createMock(SmsRepository::class);
        $smsRepository->expects($this->once())
            ->method('upCount')
            ->with(1, 'sent', 1);

        $statRepository = $this->createMock(StatRepository::class);
        $statRepository->expects($this->once())
            ->method('saveEntities')
            ->with($this->callback(function (array $stats) use ($lead1): bool {
                $this->assertSame([1], array_keys($stats));
                $this->assertSame($stats[1]->getLead(), $lead1);
                return true;
            }));

        $smsModel = new SmsModel(
            $this->pageTrackableModel,
            $this->leadModel,
            $this->transport,
            $this->createStub(CacheProviderInterface::class),
            $this->entityManger,
            $this->security,
            $this->dispatcher,
            $this->urlGenerator,
            $this->translator,
            $this->userHelper,
            $this->logger,
            $this->coreParametersHelper,
            $smsRepository,
            $statRepository,
            $this->createStub(LeadListRepository::class),
        );

        $this->transport->expects($this->once())
            ->method('sendBatchSms')
            ->willReturnCallback(function (RecipientCollection $recipientCollection): RecipientCollection {
                $recipientCollection->getFieldByKey(1)->setResult(true);
                $recipientCollection->getFieldByKey(2)->setResult('Twilio returned an unexpected response.');

                return $recipientCollection;
            });

        $results = $smsModel->sendSms($sms, [$lead1, $lead2]);

        $this->assertTrue($results[1]['sent']);
        $this->assertSame('mautic.sms.timeline.status.delivered', $results[1]['status']);
        $this->assertFalse($results[2]['sent']);
        $this->assertSame('Twilio returned an unexpected response.', $results[2]['status']);
    }

    private function sendMessage(bool $isMMS = false): void
    {
        $sms = new Sms();
        ReflectionHelper::setValue($sms, 'id', 1);
        $sms->setMessage('test');
        if ($isMMS) {
            $sms->setMedia(['test,png']);
        }

        $lead1 = new Lead();
        $lead1->setMobile('+1234567890');
        $lead1->setId(1);

        $lead2 = new Lead();
        $lead2->setMobile('+123456790');
        $lead2->setId(2);

        $smsRepo = $this->createMock(SmsRepository::class);

        // Partial mock, mocks just getRepository
        $smsModel = $this->getMockBuilder(SmsModel::class)
            ->setConstructorArgs([
                $this->pageTrackableModel,
                $this->leadModel,
                $this->transport,
                $this->createStub(CacheProviderInterface::class),
                $this->entityManger,
                $this->security,
                $this->dispatcher,
                $this->urlGenerator,
                $this->translator,
                $this->userHelper,
                $this->logger,
                $this->coreParametersHelper,
                $smsRepo,
                $this->createStub(StatRepository::class),
                $this->createStub(LeadListRepository::class),
            ])
            ->onlyMethods(['getRepository'])
            ->getMock();

        $smsRepo->expects($this->once())
            ->method('upCount')
            ->with($sms->getId(), 'sent', 2);

        $smsModel->method('getRepository')
            ->willReturn($this->createStub(SmsRepository::class));

        if ($isMMS) {
            $this->transport->expects($this->once())
                ->method('sendMMS')
                ->willReturnCallback(fn (RecipientCollection $recipientCollection): RecipientCollection => $this->setRecipientResult($recipientCollection));
        } else {
            $this->transport->expects($this->once())
                ->method('sendBatchSms')
                ->willReturnCallback(fn (RecipientCollection $recipientCollection): RecipientCollection => $this->setRecipientResult($recipientCollection));
        }

        $results = $smsModel->sendSms($sms, [$lead1, $lead2], ['channel' => ['campaign.event', 1]]);
        $this->assertCount(2, $results);
    }

    /**
     * @param RecipientCollection<SmsRecipientDTO> $recipientCollection
     *
     * @return RecipientCollection<SmsRecipientDTO>
     */
    private function setRecipientResult(RecipientCollection $recipientCollection): RecipientCollection
    {
        /** @var SmsRecipientDTO $recipient */
        foreach ($recipientCollection as $recipient) {
            $recipient->setResult(true);
        }

        return $recipientCollection;
    }
}
