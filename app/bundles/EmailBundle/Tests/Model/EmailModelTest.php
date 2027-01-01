<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Model;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Mautic\CacheBundle\Cache\CacheProviderInterface;
use Mautic\CampaignBundle\Entity\CampaignRepository;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\ChannelBundle\Entity\MessageQueueRepository;
use Mautic\ChannelBundle\Model\MessageQueueModel;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Event\AbstractEntityEvent;
use Mautic\CoreBundle\Event\EntityPostSave;
use Mautic\CoreBundle\Event\EntityPreSave;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\ThemeHelperInterface;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\AbTest\AbTestSettingsService;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\Doctrine\DBALMocker;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatDevice;
use Mautic\EmailBundle\Entity\StatDeviceRepository;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Helper\BotRatioHelper;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\EmailBundle\Helper\StatsCollectionHelper;
use Mautic\EmailBundle\Model\AbTest\EmailVariantConverterService;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\EmailBundle\Model\SendEmailToContact;
use Mautic\EmailBundle\MonitoredEmail\Mailbox;
use Mautic\EmailBundle\Stat\StatHelper;
use Mautic\LeadBundle\Entity\CompanyRepository;
use Mautic\LeadBundle\Entity\DoNotContact as DoNotContactEntity;
use Mautic\LeadBundle\Entity\DoNotContactRepository;
use Mautic\LeadBundle\Entity\FrequencyRuleRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\LeadDeviceRepository;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tests\Helper\ContactTrackingPreferenceHelperTrait;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\LeadBundle\Tracker\DeviceTracker;
use Mautic\PageBundle\Entity\RedirectRepository;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\PageBundle\Entity\TrackableRepository;
use Mautic\PageBundle\Model\TrackableModel;
use Mautic\UserBundle\Model\UserModel;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AllowMockObjectsWithoutExpectations]
final class EmailModelTest extends TestCase
{
    use ContactTrackingPreferenceHelperTrait;

    public const string SEGMENT_A = 'segment A';

    public const string SEGMENT_B = 'segment B';

    /**
     * @var MockObject&LeadDeviceRepository
     */
    private MockObject $leadDeviceRepository;

    /**
     * @var MockObject&IpLookupHelper
     */
    private MockObject $ipLookupHelper;

    /**
     * @var Stub&ThemeHelperInterface
     */
    private Stub $themeHelper;

    private Mailbox&Stub $mailboxHelper;

    /**
     * @var MockObject&MailHelper
     */
    private MockObject $mailHelper;

    /**
     * @var Stub&LeadModel
     */
    private Stub $leadModel;

    private TrackableModel&Stub $trackableModel;

    private UserModel&Stub $userModel;

    private UserHelper&Stub $userHelper;

    /**
     * @var MockObject&Translator
     */
    private MockObject $translator;

    private Email $emailEntity;

    /**
     * @var MockObject&EntityManager
     */
    private MockObject $entityManager;

    /**
     * @var MockObject&StatRepository
     */
    private MockObject $statRepository;

    /**
     * @var MockObject&EmailRepository
     */
    private MockObject $emailRepository;

    /**
     * @var MockObject&EmailStatModel
     */
    private MockObject $emailStatModel;

    /**
     * @var MockObject&FrequencyRuleRepository
     */
    private MockObject $frequencyRepository;

    private MessageQueueModel&Stub $messageModel;

    /**
     * @var MockObject&CompanyModel
     */
    private MockObject $companyModel;

    /**
     * @var MockObject&CompanyRepository
     */
    private MockObject $companyRepository;

    private SendEmailToContact $sendToContactModel;

    /**
     * @var MockObject&DeviceTracker
     */
    private MockObject $deviceTrackerMock;

    private RedirectRepository&Stub $redirectRepositoryMock;

    private EmailModel $emailModel;

    /**
     * @var MockObject&DoNotContact
     */
    private MockObject $doNotContact;

    /**
     * @var MockObject&EventDispatcherInterface
     */
    private MockObject $eventDispatcher;

    /**
     * @var MockObject&BotRatioHelper
     */
    private MockObject $botRatioHelperMock;

    private MockObject&AbTestSettingsService $abTestSettingsServiceMock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ipLookupHelper            = $this->createMock(IpLookupHelper::class);
        $this->themeHelper               = $this->createStub(ThemeHelperInterface::class);
        $this->mailboxHelper             = $this->createStub(Mailbox::class);
        $this->mailHelper                = $this->createMock(MailHelper::class);
        $this->leadModel                 = $this->createStub(LeadModel::class);
        $this->trackableModel            = $this->createStub(TrackableModel::class);
        $this->userModel                 = $this->createStub(UserModel::class);
        $this->userHelper                = $this->createStub(UserHelper::class);
        $this->translator                = $this->createMock(Translator::class);
        $this->emailEntity               = new Email();
        $this->entityManager             = $this->createMock(EntityManager::class);
        $this->statRepository            = $this->createMock(StatRepository::class);
        $this->emailRepository           = $this->createMock(EmailRepository::class);
        $this->frequencyRepository       = $this->createMock(FrequencyRuleRepository::class);
        $this->messageModel              = $this->createStub(MessageQueueModel::class);
        $this->companyModel              = $this->createMock(CompanyModel::class);
        $this->companyRepository         = $this->createMock(CompanyRepository::class);
        $dncModel                        = $this->createMock(DoNotContact::class);
        $this->emailStatModel            = $this->createMock(EmailStatModel::class);
        $statHelper                      = new StatHelper($this->emailStatModel, $this->statRepository);
        $this->sendToContactModel        = new SendEmailToContact($this->mailHelper, $statHelper, $dncModel, $this->translator);
        $this->deviceTrackerMock         = $this->createMock(DeviceTracker::class);
        $this->redirectRepositoryMock    = $this->createStub(RedirectRepository::class);

        $this->ipLookupHelper            = $this->createMock(IpLookupHelper::class);
        $this->themeHelper               = $this->createStub(ThemeHelperInterface::class);
        $this->mailboxHelper             = $this->createStub(Mailbox::class);
        $this->mailHelper                = $this->createMock(MailHelper::class);
        $this->leadModel                 = $this->createStub(LeadModel::class);
        $this->trackableModel            = $this->createStub(TrackableModel::class);
        $this->userModel                 = $this->createStub(UserModel::class);
        $this->userHelper                = $this->createStub(UserHelper::class);
        $this->translator                = $this->createMock(Translator::class);
        $this->emailEntity               = new Email();
        $this->entityManager             = $this->createMock(EntityManager::class);
        $this->statRepository            = $this->createMock(StatRepository::class);
        $this->emailRepository           = $this->createMock(EmailRepository::class);
        $this->frequencyRepository       = $this->createMock(FrequencyRuleRepository::class);
        $this->messageModel              = $this->createStub(MessageQueueModel::class);
        $this->companyModel              = $this->createMock(CompanyModel::class);
        $this->companyRepository         = $this->createMock(CompanyRepository::class);
        $dncModel                        = $this->createMock(DoNotContact::class);
        $this->emailStatModel            = $this->createMock(EmailStatModel::class);
        $statHelper                      = new StatHelper($this->emailStatModel, $this->statRepository);
        $this->sendToContactModel        = new SendEmailToContact($this->mailHelper, $statHelper, $dncModel, $this->translator);
        $this->deviceTrackerMock         = $this->createMock(DeviceTracker::class);
        $this->redirectRepositoryMock    = $this->createStub(RedirectRepository::class);
        $this->doNotContact              = $this->createMock(DoNotContact::class);
        $this->eventDispatcher           = $this->createMock(EventDispatcherInterface::class);
        $this->leadDeviceRepository      = $this->createMock(LeadDeviceRepository::class);
        $this->botRatioHelperMock        = $this->createMock(BotRatioHelper::class);
        $this->abTestSettingsServiceMock = $this->createMock(AbTestSettingsService::class);

        $this->ipLookupHelper->method('isRequestTrackable')->willReturn(true);

        $this->emailModel = new EmailModel(
            $this->ipLookupHelper,
            $this->themeHelper,
            $this->mailboxHelper,
            $this->mailHelper,
            $this->leadModel,
            $this->companyModel,
            $this->trackableModel,
            $this->userModel,
            $this->messageModel,
            $this->sendToContactModel,
            $this->deviceTrackerMock,
            $this->redirectRepositoryMock,
            $this->createStub(CacheProviderInterface::class),
            $this->createStub(ContactTracker::class),
            $this->doNotContact,
            $this->createStub(StatsCollectionHelper::class),
            $this->createStub(CorePermissions::class),
            $this->entityManager,
            $this->eventDispatcher,
            $this->createStub(UrlGeneratorInterface::class),
            $this->translator,
            $this->createStub(UserHelper::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(CoreParametersHelper::class),
            $this->emailStatModel,
            $this->botRatioHelperMock,
            $this->abTestSettingsServiceMock,
            $this->createStub(EmailVariantConverterService::class),
            $this->emailRepository, // $emailRepository
            $this->createStub(StatDeviceRepository::class), // $statDeviceRepository
            $this->leadDeviceRepository, // $leadDeviceRepository
            $this->createStub(CampaignRepository::class), // $campaignRepository
            $this->createStub(DoNotContactRepository::class), // $doNotContactRepository
            $this->createStub(TrackableRepository::class), // $trackableRepository
            $this->createStub(LeadRepository::class), // $leadRepository
            $this->createStub(LeadEventLogRepository::class), // $leadEventLogRepository
            $this->companyRepository, // $companyRepository
            $this->statRepository, // $statRepository
            $this->createTrackingPreferenceHelper(),
        );
    }

    /**
     * Test that an array of contacts are sent emails according to A/B test weights.
     */
    public function testVariantEmailWeightsAreAppropriateForMultipleContacts(): void
    {
        $this->mailHelper->method('getMailer')->willReturn($this->mailHelper);
        $this->mailHelper->method('flushQueue')->willReturn(true);
        $this->mailHelper->method('addTo')->willReturn(true);
        $this->mailHelper->method('queue')->willReturn([true, []]);
        $this->mailHelper->method('setEmail')->willReturn(true);
        $this->translator
            ->method('hasId')
            ->willReturn(false);

        // Configure AbTestSettingsService mock: parent(1)=50%, variantA(2)=25%, variantB(3)=25%
        $this->abTestSettingsServiceMock->method('getAbTestSettings')
            ->willReturn([
                'variants'           => [1 => ['weight' => 50], 2 => ['weight' => 25], 3 => ['weight' => 25]],
                'winnerCriteria'     => null,
                'totalWeight'        => 100,
                'sendWinnerDelay'    => 0,
                'configurationError' => false,
            ]);

        // Setup an email variant email
        $variantDate = new \DateTime();
        $parentEmail = new class() extends Email {
            public function getId(): int
            {
                return 1;
            }
        };

        $variantA = new class() extends Email {
            public function getId(): int
            {
                return 2;
            }
        };
        $variantA->setVariantParent($parentEmail);
        $variantA->setVariantStartDate($variantDate);
        $variantA->setVariantSettings(['weight' => '25']);

        $variantB = new class() extends Email {
            public function getId(): int
            {
                return 3;
            }
        };
        $variantB->setVariantParent($parentEmail);
        $variantB->setVariantStartDate($variantDate);
        $variantB->setVariantSettings(['weight' => '25']);

        $parentEmail->addVariantChild($variantA);
        $parentEmail->addVariantChild($variantB);
        $parentEmail->setVariantStartDate($variantDate);

        $this->mailHelper->method('createEmailStat')
            ->willReturnCallback(function () use ($parentEmail): Stat {
                $stat = new Stat();
                $stat->setEmail($parentEmail);

                return $stat;
            });

        $this->emailRepository->method('getDoNotEmailList')
            ->willReturn([]);

        $this->frequencyRepository->method('getAppliedFrequencyRules')
            ->willReturn([]);

        $this->companyRepository->method('getCompaniesForContacts')
            ->willReturn([]);

        $this->companyModel->method('getRepository')
            ->willReturn($this->companyRepository);

        $count    = 12;
        $contacts = [];
        while ($count > 0) {
            $contacts[] = [
                'id'        => $count,
                'email'     => "email{$count}@domain.com",
                'firstname' => "firstname{$count}",
                'lastname'  => "lastname{$count}",
            ];
            --$count;
        }

        $this->emailModel->sendEmail($parentEmail, $contacts);

        $this->assertSame(6, $parentEmail->getVariantSentCount());
        $this->assertSame(3, $variantA->getVariantSentCount());
        $this->assertSame(3, $variantB->getVariantSentCount());
        $this->assertSame(6, $parentEmail->getSentCount());
        $this->assertSame(3, $variantA->getSentCount());
        $this->assertSame(3, $variantB->getSentCount());

        $emailSettings = $this->emailModel->getEmailSettings($parentEmail);

        // Sent counts should be as follows
        // ID 1 => 6 50%
        // ID 2 => 3 25%
        // ID 3 => 3 25%

        $counts = [];
        foreach ($emailSettings as $id => $details) {
            $counts[] = "{$id}:{$details['variantCount']}";
        }
        $counts = implode('; ', $counts);

        $this->assertEquals(6, $emailSettings[1]['variantCount'], $counts);
        $this->assertEquals(3, $emailSettings[2]['variantCount'], $counts);
        $this->assertEquals(3, $emailSettings[3]['variantCount'], $counts);
    }

    /**
     * Test that sending emails to contacts one at a time are according to A/B test weights.
     */
    public function testVariantEmailWeightsAreAppropriateForMultipleContactsSentOneAtATime(): void
    {
        $this->mailHelper->method('getMailer')->willReturn($this->mailHelper);
        $this->mailHelper->method('flushQueue')->willReturn(true);
        $this->mailHelper->method('addTo')->willReturn(true);
        $this->mailHelper->method('queue')->willReturn([true, []]);
        $this->mailHelper->method('setEmail')->willReturn(true);
        $this->translator
            ->method('hasId')
            ->willReturn(false);

        // Configure AbTestSettingsService mock: parent(1)=50%, variantA(2)=25%, variantB(3)=25%
        $this->abTestSettingsServiceMock->method('getAbTestSettings')
            ->willReturn([
                'variants'           => [1 => ['weight' => 50], 2 => ['weight' => 25], 3 => ['weight' => 25]],
                'winnerCriteria'     => null,
                'totalWeight'        => 100,
                'sendWinnerDelay'    => 0,
                'configurationError' => false,
            ]);

        // Setup an email variant email
        $variantDate = new \DateTime();
        $parentEmail = new class() extends Email {
            public function getId(): int
            {
                return 1;
            }
        };

        $variantA = new class() extends Email {
            public function getId(): int
            {
                return 2;
            }
        };
        $variantA->setVariantParent($parentEmail);
        $variantA->setVariantStartDate($variantDate);
        $variantA->setVariantSettings(['weight' => '25']);

        $variantB = new class() extends Email {
            public function getId(): int
            {
                return 3;
            }
        };
        $variantB->setVariantParent($parentEmail);
        $variantB->setVariantStartDate($variantDate);
        $variantB->setVariantSettings(['weight' => '25']);

        $parentEmail->addVariantChild($variantA);
        $parentEmail->addVariantChild($variantB);
        $parentEmail->setVariantStartDate($variantDate);

        $this->mailHelper->method('createEmailStat')
            ->willReturnCallback(function () use ($parentEmail): Stat {
                $stat = new Stat();
                $stat->setEmail($parentEmail);

                return $stat;
            });

        $this->emailRepository->method('getDoNotEmailList')
            ->willReturn([]);

        $this->frequencyRepository->method('getAppliedFrequencyRules')
            ->willReturn([]);

        $this->companyRepository->method('getCompaniesForContacts')
            ->willReturn([]);

        $this->companyModel->method('getRepository')
            ->willReturn($this->companyRepository);

        $count   = 12;
        $results = [];
        while ($count > 0) {
            $contact = [
                'id'        => $count,
                'email'     => "email{$count}@domain.com",
                'firstname' => "firstname{$count}",
                'lastname'  => "lastname{$count}",
            ];
            --$count;

            $results[] = $this->emailModel->sendEmail($parentEmail, [$contact]);
        }

        $emailSettings = $this->emailModel->getEmailSettings($parentEmail);

        // Sent counts should be as follows
        // ID 1 => 6 50%
        // ID 2 => 3 25%
        // ID 3 => 3 25%

        $counts = [];
        foreach ($emailSettings as $id => $details) {
            $counts[] = "{$id}:{$details['variantCount']}";
        }
        $counts = implode('; ', $counts);

        $this->assertEquals(6, $emailSettings[1]['variantCount'], $counts);
        $this->assertEquals(3, $emailSettings[2]['variantCount'], $counts);
        $this->assertEquals(3, $emailSettings[3]['variantCount'], $counts);
    }

    /**
     * Test that DoNotContact is honored.
     */
    public function testDoNotContactIsHonored(): void
    {
        $this->translator
            ->method('hasId')
            ->willReturn(false);

        $this->emailRepository->method('getDoNotEmailList')
            ->willReturn([1 => 'someone@domain.com']);

        // If it makes it to the point of calling getContactCompanies then DNC failed
        $this->companyRepository->expects($this->exactly(0))
            ->method('getCompaniesForContacts');

        $email = new class() extends Email {
            public function getId(): int
            {
                return 1;
            }
        };

        $this->assertCount(0, $this->emailModel->sendEmail($email, [1 => ['id' => 1, 'email' => 'someone@domain.com']]));
    }

    #[DataProvider('dataStatRecordExistance')]
    public function testSendSegmentEmailToContact(bool $recordExist): void
    {
        $sendToContactModelMock  = $this->createMock(SendEmailToContact::class);
        $emailModel              = new EmailModel(
            $this->ipLookupHelper,
            $this->themeHelper,
            $this->mailboxHelper,
            $this->mailHelper,
            $this->leadModel,
            $this->companyModel,
            $this->trackableModel,
            $this->userModel,
            $this->messageModel,
            $sendToContactModelMock,
            $this->deviceTrackerMock,
            $this->redirectRepositoryMock,
            $this->createStub(CacheProviderInterface::class),
            $this->createStub(ContactTracker::class),
            $this->doNotContact,
            $this->createStub(StatsCollectionHelper::class),
            $this->createStub(CorePermissions::class),
            $this->entityManager,
            $this->eventDispatcher,
            $this->createStub(UrlGeneratorInterface::class),
            $this->translator,
            $this->createStub(UserHelper::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(CoreParametersHelper::class),
            $this->emailStatModel,
            $this->botRatioHelperMock,
            $this->abTestSettingsServiceMock,
            $this->createStub(EmailVariantConverterService::class),
            $this->emailRepository, // $emailRepository
            $this->createStub(StatDeviceRepository::class), // $statDeviceRepository
            $this->leadDeviceRepository, // $leadDeviceRepository
            $this->createStub(CampaignRepository::class), // $campaignRepository
            $this->createStub(DoNotContactRepository::class), // $doNotContactRepository
            $this->createStub(TrackableRepository::class), // $trackableRepository
            $this->createStub(LeadRepository::class), // $leadRepository
            $this->createStub(LeadEventLogRepository::class), // $leadEventLogRepository
            $this->companyRepository, // $companyRepository
            $this->statRepository, // $statRepository
            $this->createTrackingPreferenceHelper(),
        );

        $contacts = [
            1 => ['id' => 1, 'email' => 'someone@domain.com', 'stateExists' => $recordExist],
            2 => ['id' => 2, 'email' => 'someone2@domain.com', 'stateExists' => false],
        ];

        $sendToContactModelMock
            ->method('setEmail')
            ->willReturn($sendToContactModelMock);

        $this->companyRepository->method('getCompaniesForContacts')
            ->willReturn([]);

        $this->statRepository->method('checkContactSentEmail')
            ->willReturnCallback(fn(...$args): bool => $contacts[$args[0]]['stateExists']);

        $this->companyModel->method('getRepository')
            ->willReturn($this->companyRepository);

        $email = new class() extends Email {
            public function getId(): int
            {
                return 1;
            }
        };

        $email->setEmailType('list');

        $sendToContactModelMock->expects($this->exactly($recordExist ? 1 : 2))
            ->method('setContact')
            ->willReturn($sendToContactModelMock);

        $sendToContactModelMock->expects($this->once())
            ->method('getErrors')
            ->willReturn(['Mailer error abc because of xyz']);

        $sendToContactModelMock->expects($this->once())
            ->method('getSentCounts')
            ->willReturn([]);

        $emailModel->sendEmail($email, $contacts);
    }

    /**
     * Test that DoNotContact works just with lead.
     */
    public function testDoNotContactLead(): void
    {
        $lead = new Lead();
        $lead->setId(42);
        $this->doNotContact->expects($this->once())
            ->method('addDncForContact')
            ->with(42, 'email', DoNotContactEntity::BOUNCED, 'comment', true)
            ->willReturn(null);

        $this->assertNotInstanceOf(DoNotContactEntity::class, $this->emailModel->setDoNotContactLead($lead, 'comment'));
    }

    /**
     * Test that message is queued for a frequency rule value.
     */
    public function testFrequencyRulesAreAppliedAndMessageGetsQueued(): void
    {
        $this->translator
            ->method('hasId')
            ->willReturn(false);

        $this->emailRepository->method('getDoNotEmailList')
            ->willReturn([]);
        $this->frequencyRepository->method('getAppliedFrequencyRules')
            ->willReturn([['lead_id' => 1, 'frequency_number' => 1, 'frequency_time' => 'DAY']]);

        $leadEntity = new Lead()
            ->setEmail('someone@domain.com');

        $this->entityManager
            ->method('getReference')
            ->willReturn(
                $leadEntity
            );

        $coreParametersHelper = $this->createStub(CoreParametersHelper::class);

        $messageModel = new MessageQueueModel(
            $this->entityManager,
            $this->createStub(CorePermissions::class),
            $this->eventDispatcher,
            $this->createStub(UrlGeneratorInterface::class),
            $this->translator,
            $this->userHelper,
            $this->createStub(LoggerInterface::class),
            $coreParametersHelper,
        );
        $messageModel->autowireMessageQueueModel(
            $this->leadModel,
            $this->companyModel,
            $this->createStub(MessageQueueRepository::class),
            $this->frequencyRepository,
            $this->createStub(LeadRepository::class)
        );

        $emailModel = new EmailModel(
            $this->ipLookupHelper,
            $this->themeHelper,
            $this->mailboxHelper,
            $this->mailHelper,
            $this->leadModel,
            $this->companyModel,
            $this->trackableModel,
            $this->userModel,
            $messageModel,
            $this->sendToContactModel,
            $this->deviceTrackerMock,
            $this->redirectRepositoryMock,
            $this->createStub(CacheProviderInterface::class),
            $this->createStub(ContactTracker::class),
            $this->doNotContact,
            $this->createStub(StatsCollectionHelper::class),
            $this->createStub(CorePermissions::class),
            $this->entityManager,
            $this->eventDispatcher,
            $this->createStub(UrlGeneratorInterface::class),
            $this->translator,
            $this->createStub(UserHelper::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(CoreParametersHelper::class),
            $this->emailStatModel,
            $this->botRatioHelperMock,
            $this->abTestSettingsServiceMock,
            $this->createStub(EmailVariantConverterService::class),
            $this->emailRepository, // $emailRepository
            $this->createStub(StatDeviceRepository::class), // $statDeviceRepository
            $this->leadDeviceRepository, // $leadDeviceRepository
            $this->createStub(CampaignRepository::class), // $campaignRepository
            $this->createStub(DoNotContactRepository::class), // $doNotContactRepository
            $this->createStub(TrackableRepository::class), // $trackableRepository
            $this->createStub(LeadRepository::class), // $leadRepository
            $this->createStub(LeadEventLogRepository::class), // $leadEventLogRepository
            $this->companyRepository, // $companyRepository
            $this->statRepository, // $statRepository
            $this->createTrackingPreferenceHelper(),
        );

        $email = new class() extends Email {
            public function getId(): int
            {
                return 1;
            }
        };

        $result = $emailModel->sendEmail(
            $email,
            [
                1 => [
                    'id'        => 1,
                    'email'     => 'someone@domain.com',
                    'firstname' => 'someone',
                    'lastname'  => 'someone',
                ],
            ],
            ['email_type' => MailHelper::EMAIL_TYPE_MARKETING]
        );
        $this->assertCount(0, $result, print_r($result, true));
    }

    public function testHitEmailSavesEmailStatAndDeviceStatInTwoTransactions(): void
    {
        $contact       = new Lead();
        $stat          = new Stat();
        $request       = new Request();
        $contactDevice = new LeadDevice();
        $ipAddress     = new IpAddress();

        $stat->setLead($contact);

        $this->ipLookupHelper->expects($this->once())
            ->method('getIpAddress')
            ->willReturn($ipAddress);

        $this->deviceTrackerMock->expects($this->once())
            ->method('createDeviceFromUserAgent')
            ->with($contact)
            ->willReturn($contactDevice);

        $this->emailStatModel->expects($this->once())
            ->method('saveEntity')
            ->with($this->isInstanceOf(Stat::class));
        $matcher = $this->once();

        $this->entityManager->expects($matcher)
            ->method('persist')
            ->willReturnCallback(
                function (...$parameters) use ($matcher, $stat, $ipAddress): void {
                    if (1 === $matcher->numberOfInvocations()) {
                        $callback = function ($statDevice) use ($stat, $ipAddress): void {
                            $this->assertInstanceOf(StatDevice::class, $statDevice);
                            $this->assertSame($stat, $statDevice->getStat());
                            $this->assertSame($ipAddress, $statDevice->getIpAddress());
                        };
                        $callback($parameters[0]);
                    }
                }
            );

        $this->entityManager->expects($this->exactly(2))
            ->method('flush');

        $this->leadDeviceRepository->expects($this->never())
            ->method('find');

        $this->botRatioHelperMock->expects($this->once())
            ->method('isHitByBot')
            ->willReturn(false);

        $this->emailModel->hitEmail($stat, $request);
    }

    public function testHitEmailReloadsLeadDevice(): void
    {
        $contact       = new Lead();
        $stat          = new Stat();
        $request       = new Request();
        $contactDevice = new LeadDevice();
        $ipAddress     = new IpAddress();

        ReflectionHelper::setEntityId($contactDevice, 1);

        $stat->setLead($contact);

        $this->ipLookupHelper->expects($this->once())
            ->method('getIpAddress')
            ->willReturn($ipAddress);

        $this->deviceTrackerMock->expects($this->once())
            ->method('createDeviceFromUserAgent')
            ->with($contact)
            ->willReturn($contactDevice);

        $this->leadDeviceRepository
            ->expects($this->once())
            ->method('find')
            ->with($contactDevice->getId())
            ->willReturn($contactDevice);
        $matcher = $this->exactly(1);

        $this->entityManager->expects($matcher)
            ->method('persist')
            ->willReturnCallback(
                function (...$parameters) use ($matcher, $stat, $ipAddress): void {
                    if (1 === $matcher->numberOfInvocations()) {
                        $callback = function ($statDevice) use ($stat, $ipAddress): void {
                            $this->assertInstanceOf(StatDevice::class, $statDevice);
                            $this->assertSame($stat, $statDevice->getStat());
                            $this->assertSame($ipAddress, $statDevice->getIpAddress());
                        };
                        $callback($parameters[0]);
                    }
                }
            );

        $this->entityManager->expects($this->exactly(2))
            ->method('flush');

        $this->botRatioHelperMock->expects($this->once())
            ->method('isHitByBot')
            ->willReturn(false);

        $this->emailModel->hitEmail($stat, $request);
    }

    public function testGetLookupResultsWithNameIsKey(): void
    {
        $this->emailRepository->expects($this->once())
            ->method('getEmailList')
            ->with(
                '',
                0,
                0,
                null,
                false,
                null,
                [],
                null
            )
            ->willReturn([
                [
                    'id'       => 123,
                    'name'     => 'Email 123',
                    'language' => 'EN',
                ],
            ]);

        $this->assertSame(
            ['EN' => ['Email 123' => 123]],
            $this->emailModel->getLookupResults('email', '', 0, 0, ['name_is_key' => true])
        );
    }

    public function testGetLookupResultsWithWithDefaultOptions(): void
    {
        $this->emailRepository->expects($this->once())
            ->method('getEmailList')
            ->with(
                '',
                0,
                0,
                null,
                false,
                null,
                [],
                null
            )
            ->willReturn([
                [
                    'id'       => 123,
                    'name'     => 'Email 123',
                    'language' => 'EN',
                ],
            ]);

        $this->assertSame(
            ['EN' => [123 => 'Email 123 (123)']],
            $this->emailModel->getLookupResults('email', '', 0, 0)
        );
    }

    public function testGetEmailListStatsOneSegment(): void
    {
        $list = new LeadList();
        $list->setName(self::SEGMENT_A);

        $lists = new ArrayCollection([$list]);

        $result = $this->getEmailListStats($lists);

        $this->assertCount(1, $result['datasets']);
        $this->assertEquals(self::SEGMENT_A, $result['datasets'][0]['label']);
    }

    public function testGetEmailListStatsTwoSegments(): void
    {
        $list = new LeadList();
        $list->setName(self::SEGMENT_A);

        $list2 = new LeadList();
        $list2->setName(self::SEGMENT_B);

        $lists = new ArrayCollection([$list, $list2]);

        $result = $this->getEmailListStats($lists);

        $this->assertCount(3, $result['datasets']);
        $this->assertEquals(self::SEGMENT_A, $result['datasets'][1]['label']);
        $this->assertEquals(self::SEGMENT_B, $result['datasets'][2]['label']);
    }

    /**
     * @return array<string, mixed>
     */
    private function getEmailListStats(ArrayCollection $lists): array
    {
        $trackableRepo    = $this->createMock(TrackableRepository::class);
        $doNotContactRepo = $this->createMock(DoNotContactRepository::class);

        $this->entityManager
            ->method('getRepository')
            ->willReturnMap(
                [
                    [Stat::class, $this->statRepository],
                    [DoNotContactEntity::class, $doNotContactRepo],
                    [Trackable::class, $trackableRepo],
                ]
            );

        foreach ($lists as $list) {
            $this->emailEntity->addList($list);
        }
        $this->entityManager->method('getConnection')->willReturn($this->createStub(Connection::class));

        $dateFromObject = new \DateTime('now');
        $dateToObject   = new \DateTime('-1 month');

        return $this->emailModel->getEmailListStats($this->emailEntity, true, $dateFromObject, $dateToObject);
    }

    public function testGetBestHours(): void
    {
        $dbalMock = new DBALMocker($this);
        $dbalMock->setQueryResponse(
            [
                [
                    'hour'  => 0,
                    'count' => 0,
                ],
                [
                    'hour'  => 1,
                    'count' => 4,
                ],
                [
                    'hour'  => 2,
                    'count' => 10,
                ],
                [
                    'hour'  => 3,
                    'count' => 6,
                ],
            ]
        );
        $mockConnection = $dbalMock->getMockConnection();

        $this->entityManager->method('getConnection')->willReturn($mockConnection);

        $chartData = $this->emailModel->getBestHours(
            'date_read',
            new \DateTime(),
            new \DateTime()
        );

        $this->assertSame([0, 1, 2, 3], $chartData['labels']);
        $this->assertSame([0.0, 20.0, 50.0, 30.0], $chartData['datasets'][0]['data']);
    }

    public function testIsUpdatingTranslationChildren(): void
    {
        $email = new Email();
        $email->setEmailType('list');
        $email->addTranslationChild($child = new Email());
        $calls    = [];
        $listener = function (AbstractEntityEvent $event) use ($child, &$calls): void {
            $isChild = $event->getEntity() === $child;
            $this->assertSame($isChild, $this->emailModel->isUpdatingTranslationChildren());
            $calls[] = [$event::class, $isChild];
        };
        // mock dispatcher, so run the listener on dispatch
        $this->eventDispatcher->method('hasListeners')->willReturn(true);
        $this->eventDispatcher->method('dispatch')->willReturnCallback(function (object $event) use ($listener): object {
            if ($event instanceof EntityPreSave || $event instanceof EntityPostSave) {
                $listener($event);
            }

            return $event;
        });
        $emailRepository = $this->createStub(EmailRepository::class);
        $this->entityManager->method('getRepository')->willReturn($emailRepository);
        $this->emailModel->saveEntity($email);
        $this->assertFalse($this->emailModel->isUpdatingTranslationChildren());

        $this->assertContains([EntityPreSave::class, false], $calls);
        $this->assertContains([EntityPostSave::class, false], $calls);
        $this->assertContains([EntityPreSave::class, true], $calls);
        $this->assertContains([EntityPostSave::class, true], $calls);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideLinkAttributes(): iterable
    {
        yield 'no style' => ['', false];
        yield 'block' => ['style="color: red; display: block"', true];
        yield 'block, in upper case and single quotes' => ["STYLE='DISPLAY:BLOCK'", true];
        yield 'block, without quotes' => ['style=display:block', true];
        yield 'block, then inline' => ['style="display: block; display: inline"', false];
        yield 'block, then the default' => ['style="display: block; display: initial"', false];
        yield 'block, then an unknown value' => ['style="display: block; display: made-up"', true];
        yield 'block, then inline with an unknown keyword' => ['style="display: block; display: inline made-up"', true];
        yield 'block with an unknown keyword' => ['style="display: block made-up"', false];
        yield 'block with a quoted text' => ['style="display: block \'text\'"', false];
        yield 'block with two layouts' => ['style="display: block flex grid"', false];
        yield 'important block, then inline' => ['style="display: block !important; display: inline"', true];
        yield 'important inline, then block' => ['style="display: inline !important; display: block"', false];
        yield 'inline as the second keyword' => ['style="display: flow inline"', false];
        yield 'block as the second keyword' => ['style="display: ruby block"', true];
        yield 'a list item in the line' => ['style="display: list-item inline flow-root"', false];
        yield 'a list item with a layout that it cannot have' => ['style="display: list-item flex"', false];
        yield 'block in a comment' => ['style="/* display: block; */ color: red"', false];
        yield 'block in a quoted text' => ['style="display: inline; --note: \';display: block;\'"', false];
        yield 'block in an address' => ['style="background: url(image;display:block;)"', false];
        yield 'block in nested brackets' => ['style="--note: {(a) ;display: block;}"', false];
        yield 'block after an attribute with a greater than sign' => ['title="a > b" style="display: block"', true];
        yield 'block in another attribute' => ['style="color: red" title="display: block"', false];
        yield 'block in an attribute with a similar name' => ['data-style="display: block"', false];
        yield 'a style as the text of another attribute' => ['title=" style=display:block"', false];
        yield 'block in a second style attribute' => ['style="display: inline" style="display: block"', false];
    }

    /**
     * A space at the edge of a link splits a word only when the link is shown in the line. A link shown as a block is apart already.
     */
    #[DataProvider('provideLinkAttributes')]
    public function testASpaceAtTheEdgeOfALinkOnlySplitsAWordInTheLine(string $attributes, bool $isShownAsBlock): void
    {
        $email = new Email();
        $email->setCustomHtml("<p>some<a {$attributes}>thing</a></p>");
        $email->setPlainText('Stored plain text');

        $isOutdated = $this->emailModel->isPlainTextOutdated($email, "<p>some<a {$attributes}> thing</a></p>");

        $this->assertSame(!$isShownAsBlock, $isOutdated);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideEditedBodies(): iterable
    {
        yield 'the same body' => ['<p>Text</p>', '<p>Text</p>', false];
        yield 'no line breaks between the tags' => ["<div>\n  <p>Text</p>\n</div>", '<div><p>Text</p></div>', false];
        yield 'no line breaks beside an attribute with a greater than sign' => ["<div>\n  <p title=\"a > b\">\n    Text\n  </p>\n</div>", '<div><p title="a > b">Text</p></div>', false];
        yield 'another address of a link' => ['<a href="https://example.com/a">Text</a>', '<a href="https://example.com/b">Text</a>', true];
        yield 'a space removed from an attribute' => ['<img alt="Big sale">', '<img alt="Bigsale">', true];
        yield 'another element' => ['<p><b>Text</b></p>', '<p><i>Text</i></p>', true];
        yield 'a line break changed in a pre element' => ["<pre>One\nTwo</pre>", '<pre>One Two</pre>', true];
        yield 'a space added where the style shows it' => ['<p style="white-space:pre">One Two</p>', '<p style="white-space:pre">One  Two</p>', true];
        yield 'a line break changed where the style shows it' => ["<p style=\"color:red;White-Space: Pre-Line\">One\nTwo</p>", '<p style="color:red;White-Space: Pre-Line">One Two</p>', true];
        yield 'no line breaks where the style does not show them' => ["<p style=\"white-space:nowrap\">\n  Text\n</p>", '<p style="white-space:nowrap">Text</p>', false];
    }

    /**
     * The stored plain text no longer fits after every edit that a reader can see.
     */
    #[DataProvider('provideEditedBodies')]
    public function testAnEditThatAReaderSeesMakesThePlainTextOutdated(string $storedBody, string $editedBody, bool $isOutdated): void
    {
        $email = new Email();
        $email->setCustomHtml($storedBody);
        $email->setPlainText('Stored plain text');

        $this->assertSame($isOutdated, $this->emailModel->isPlainTextOutdated($email, $editedBody));
    }

    /**
     * @return iterable<int, bool[]>
     */
    public static function dataStatRecordExistance(): iterable
    {
        yield [true];
        yield [false];
    }
}
