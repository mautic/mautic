<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Model;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Persisters\Entity\EntityPersister;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\CampaignBundle\Entity\CampaignRepository;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\ChannelBundle\Entity\MessageQueueRepository;
use Mautic\ChannelBundle\Model\MessageQueueModel;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\CacheStorageHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\ThemeHelperInterface;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\AbTest\AbTestSettingsService;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\Doctrine\DBALMocker;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\CopyRepository;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatDevice;
use Mautic\EmailBundle\Entity\StatDeviceRepository;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Event\EmailEvent;
use Mautic\EmailBundle\Exception\SendStoppedException;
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
use Mautic\LeadBundle\Entity\TrackingPreference;
use Mautic\LeadBundle\Entity\TrackingPreferenceRepository;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\LeadBundle\Tracker\DeviceTracker;
use Mautic\PageBundle\Entity\RedirectRepository;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\PageBundle\Entity\TrackableRepository;
use Mautic\PageBundle\Model\TrackableModel;
use Mautic\UserBundle\Model\UserModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class EmailModelTest extends \PHPUnit\Framework\TestCase
{
    public const SEGMENT_A = 'segment A';

    public const SEGMENT_B = 'segment B';

    private const TWO_CONTACTS = [
        1 => ['id' => 1, 'email' => 'someone@domain.com', 'firstname' => 'Some', 'lastname' => 'One'],
        2 => ['id' => 2, 'email' => 'someone2@domain.com', 'firstname' => 'Some', 'lastname' => 'Two', 'preferred_locale' => 'es'],
    ];

    /**
     * @var MockObject&LeadDeviceRepository
     */
    private MockObject $leadDeviceRepository;

    /**
     * @var MockObject&IpLookupHelper
     */
    private MockObject $ipLookupHelper;

    /**
     * @var \PHPUnit\Framework\MockObject\Stub&ThemeHelperInterface
     */
    private \PHPUnit\Framework\MockObject\Stub $themeHelper;

    /**
     * @var \PHPUnit\Framework\MockObject\Stub&Mailbox
     */
    private \PHPUnit\Framework\MockObject\Stub $mailboxHelper;

    /**
     * @var MockObject&MailHelper
     */
    private MockObject $mailHelper;

    /**
     * @var \PHPUnit\Framework\MockObject\Stub&LeadModel
     */
    private \PHPUnit\Framework\MockObject\Stub $leadModel;

    /**
     * @var \PHPUnit\Framework\MockObject\Stub&TrackableModel
     */
    private \PHPUnit\Framework\MockObject\Stub $trackableModel;

    /**
     * @var \PHPUnit\Framework\MockObject\Stub&UserModel
     */
    private \PHPUnit\Framework\MockObject\Stub $userModel;

    /**
     * @var \PHPUnit\Framework\MockObject\Stub&UserHelper
     */
    private \PHPUnit\Framework\MockObject\Stub $userHelper;

    /**
     * @var MockObject&Translator
     */
    private MockObject $translator;

    /**
     * @var MockObject&Email
     */
    private MockObject $emailEntity;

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

    /**
     * @var \PHPUnit\Framework\MockObject\Stub&MessageQueueModel
     */
    private \PHPUnit\Framework\MockObject\Stub $messageModel;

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

    /**
     * @var \PHPUnit\Framework\MockObject\Stub&RedirectRepository
     */
    private \PHPUnit\Framework\MockObject\Stub $redirectRepositoryMock;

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
        $this->emailEntity               = $this->createMock(Email::class);
        $this->entityManager             = $this->createMock(EntityManager::class);
        $this->statRepository            = $this->createMock(StatRepository::class);
        $this->emailRepository           = $this->createMock(EmailRepository::class);
        $this->frequencyRepository       = $this->createMock(FrequencyRuleRepository::class);
        $this->messageModel              = $this->createStub(MessageQueueModel::class);
        $this->companyModel              = $this->createMock(CompanyModel::class);
        $this->companyRepository         = $this->createMock(CompanyRepository::class);
        $dncModel                        = $this->createMock(DoNotContact::class);
        $this->emailStatModel            = $this->createMock(EmailStatModel::class);
        $statHelper                      = new StatHelper($this->emailStatModel);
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
        $this->emailEntity               = $this->createMock(Email::class);
        $this->entityManager             = $this->createMock(EntityManager::class);
        $this->statRepository            = $this->createMock(StatRepository::class);
        $this->emailRepository           = $this->createMock(EmailRepository::class);
        $this->frequencyRepository       = $this->createMock(FrequencyRuleRepository::class);
        $this->messageModel              = $this->createStub(MessageQueueModel::class);
        $this->companyModel              = $this->createMock(CompanyModel::class);
        $this->companyRepository         = $this->createMock(CompanyRepository::class);
        $dncModel                        = $this->createMock(DoNotContact::class);
        $this->emailStatModel            = $this->createMock(EmailStatModel::class);
        $statHelper                      = new StatHelper($this->emailStatModel);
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
            $this->createStub(CacheStorageHelper::class),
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
            $this->createStub(CopyRepository::class), // $copyRepository
            $this->createStub(StatDeviceRepository::class), // $statDeviceRepository
            $this->leadDeviceRepository, // $leadDeviceRepository
            $this->createStub(CampaignRepository::class), // $campaignRepository
            $this->createStub(DoNotContactRepository::class), // $doNotContactRepository
            $this->createStub(TrackableRepository::class), // $trackableRepository
            $this->createStub(LeadRepository::class), // $leadRepository
            $this->createStub(LeadEventLogRepository::class), // $leadEventLogRepository
            $this->companyRepository, // $companyRepository
            $this->createTrackingPreferenceHelper(),
        );

        $this->emailStatModel->method('getRepository')->willReturn($this->statRepository);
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
            $this->createStub(CacheStorageHelper::class),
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
            $this->createStub(CopyRepository::class), // $copyRepository
            $this->createStub(StatDeviceRepository::class), // $statDeviceRepository
            $this->leadDeviceRepository, // $leadDeviceRepository
            $this->createStub(CampaignRepository::class), // $campaignRepository
            $this->createStub(DoNotContactRepository::class), // $doNotContactRepository
            $this->createStub(TrackableRepository::class), // $trackableRepository
            $this->createStub(LeadRepository::class), // $leadRepository
            $this->createStub(LeadEventLogRepository::class), // $leadEventLogRepository
            $this->companyRepository, // $companyRepository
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
            ->willReturnCallback(function () use ($contacts): bool {
                $args = func_get_args();

                return $contacts[$args[0]]['stateExists'];
            });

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

    public function testErrorBeforeContactIsPreparedIsReturnedForThatContact(): void
    {
        $email = $this->prepareEmailToTwoContacts();
        $email->setEmailType('list');
        $checkedContactIds = [];
        $this->statRepository->method('checkContactSentEmail')
            ->willReturnCallback(static function (int $contactId) use (&$checkedContactIds): bool {
                $checkedContactIds[] = $contactId;
                if (2 === count($checkedContactIds)) {
                    throw new \RuntimeException('Made up');
                }

                return false;
            });
        $this->mailHelper->method('queue')->willReturn([true, []]);
        $this->statRepository->expects($this->never())->method('deleteStats');

        $errors = $this->emailModel->sendEmail($email, self::TWO_CONTACTS, ['return_errors' => true, 'continue_on_error' => true]);

        $this->assertSame([$checkedContactIds[1] => MailHelper::UNEXPECTED_ERROR], $errors);
    }

    public function testErrorInTranslationIsReturnedForItsContacts(): void
    {
        $email       = $this->prepareEmailToTwoContacts(2);
        $translation = (new Email())->setId(2);
        $translation->setLanguage('es');
        $email->getTranslationChildren()->set(2, $translation);
        $this->mailHelper->expects($this->once())->method('queue')->willReturn([true, []]);

        $errors = $this->emailModel->sendEmail($email, self::TWO_CONTACTS, ['return_errors' => true, 'continue_on_error' => true]);

        $this->assertSame([2 => MailHelper::UNEXPECTED_ERROR], $errors);
    }

    public function testSendStopsWhenErrorInEmailClosesEntityManager(): void
    {
        $email = $this->prepareEmailToTwoContacts(1, false);
        $this->mailHelper->expects($this->never())->method('queue');

        $sendStoppedException = null;
        try {
            $this->emailModel->sendEmail($email, self::TWO_CONTACTS, ['return_errors' => true, 'continue_on_error' => true]);
        } catch (SendStoppedException $sendStoppedException) {
        }

        $this->assertInstanceOf(SendStoppedException::class, $sendStoppedException);
        $this->assertSame([], $sendStoppedException->getErrors());
        $this->assertEqualsCanonicalizing([1, 2], $sendStoppedException->getUnsentContactIds());
    }

    public function testStatOfAnotherContactWithTheSameAddressIsKept(): void
    {
        $email       = $this->prepareEmailToTwoContacts(1);
        $translation = (new Email())->setId(2);
        $translation->setLanguage('es');
        $email->getTranslationChildren()->set(2, $translation);
        $contacts             = self::TWO_CONTACTS;
        $contacts[1]['email'] = $contacts[2]['email'];
        $this->mailHelper->expects($this->once())->method('queue')->willReturn([true, []]);
        $this->statRepository->expects($this->never())->method('deleteStats');
        $this->emailRepository->expects($this->once())->method('upCountSent')->with(2, 1);

        $errors = $this->emailModel->sendEmail($email, $contacts, ['return_errors' => true, 'continue_on_error' => true]);

        $this->assertSame([1 => MailHelper::UNEXPECTED_ERROR], $errors);
    }

    public function testErrorsAreReturnedWhenStatsCannotBeDeleted(): void
    {
        $email     = $this->prepareEmailToTwoContacts();
        $contactId = null;
        $this->mailHelper->method('setLead')
            ->willReturnCallback(static function (array $contact) use (&$contactId): void {
                $contactId = $contact['id'];
            });
        $this->mailHelper->method('queue')
            ->willReturnCallback(static function () use (&$contactId): array {
                return 2 === $contactId ? [false, ['Not sent']] : [true, []];
            });
        $this->statRepository->expects($this->once())
            ->method('deleteStats')
            ->willThrowException(new \RuntimeException('Made up'));

        $errors = $this->emailModel->sendEmail($email, self::TWO_CONTACTS, ['return_errors' => true, 'continue_on_error' => true]);

        $this->assertSame([2 => 'Not sent'], $errors);
    }

    /**
     * @return iterable<string, array{?int, bool}>
     */
    public static function provideUnexpectedErrors(): iterable
    {
        yield 'the email cannot be prepared' => [1, false];
        yield 'the stats cannot be deleted' => [null, true];
    }

    /**
     * @param ?int $failingEmailId The mailer throws an error when it gets the email with this ID
     */
    #[DataProvider('provideUnexpectedErrors')]
    public function testUnexpectedErrorIsThrownWithoutContinueOnError(?int $failingEmailId, bool $isStatDeletionFailing): void
    {
        $email = $this->prepareEmailToTwoContacts($failingEmailId);
        $this->mailHelper->method('queue')->willReturn([false, ['Not sent']]);
        if ($isStatDeletionFailing) {
            $this->statRepository->method('deleteStats')->willThrowException(new \RuntimeException('Made up'));
        }

        $this->expectExceptionObject(new \RuntimeException('Made up'));
        $this->emailModel->sendEmail($email, self::TWO_CONTACTS, ['return_errors' => true]);
    }

    /**
     * Without the stat the contact counts as not sent, so that the next send of a segment email includes them.
     */
    public function testStatIsDeletedWhenContactCannotJoinTheBatch(): void
    {
        $email = $this->prepareEmailToTwoContacts();
        $this->mailHelper->method('inTokenizationMode')->willReturn(true);
        $this->mailHelper->method('queue')->willThrowException(new \RuntimeException('Made up'));
        $this->statRepository->expects($this->once())->method('deleteStats');

        $this->expectExceptionObject(new \RuntimeException('Made up'));
        $this->emailModel->sendEmail($email, self::TWO_CONTACTS);
    }

    public function testMailerThrowsUnexpectedErrorsWithoutContinueOnError(): void
    {
        $email = $this->prepareEmailToTwoContacts();
        $this->mailHelper->method('queue')->willReturn([true, []]);
        $this->mailHelper->expects($this->atLeastOnce())->method('setShouldReturnErrors')->with(false);

        $this->assertSame([], $this->emailModel->sendEmail($email, self::TWO_CONTACTS, ['return_errors' => true]));
    }

    /**
     * The mailer skips the flush after a fatal error and keeps the contacts. A second flush would send them an empty email.
     */
    public function testLastBatchIsFlushedOnce(): void
    {
        $email = $this->prepareEmailToTwoContacts();
        $this->mailHelper->method('queue')->willReturn([true, []]);
        $this->mailHelper->expects($this->once())->method('flushQueue')->willReturn(false);

        $this->emailModel->sendEmail($email, self::TWO_CONTACTS);
    }

    public function testErrorWhileLastBatchIsSentIsNotLost(): void
    {
        $email = $this->prepareEmailToTwoContacts();
        $this->mailHelper->method('queue')->willReturn([true, []]);
        $this->mailHelper->method('flushQueue')->willThrowException(new \RuntimeException('Made up'));

        $this->expectExceptionObject(new \RuntimeException('Made up'));
        $this->emailModel->sendEmail($email, self::TWO_CONTACTS, ['return_errors' => true, 'continue_on_error' => true]);
    }

    /**
     * @param ?int $failingEmailId The mailer throws an error when it gets the email with this ID
     */
    private function prepareEmailToTwoContacts(?int $failingEmailId = null, bool $isEntityManagerOpen = true): Email
    {
        $email         = (new Email())->setId(1);
        $emailInMailer = null;
        $contactId     = null;
        $this->entityManager->method('isOpen')->willReturn($isEntityManagerOpen);
        $this->translator->method('trans')->willReturnArgument(0);
        $this->companyRepository->method('getCompaniesForContacts')->willReturn([]);
        $this->companyModel->method('getRepository')->willReturn($this->companyRepository);
        $this->mailHelper->method('addTo')->willReturn(true);
        $this->mailHelper->method('setEmail')
            ->willReturnCallback(static function (Email $preparedEmail) use ($failingEmailId, &$emailInMailer): bool {
                if ($preparedEmail->getId() === $failingEmailId) {
                    throw new \RuntimeException('Made up');
                }
                $emailInMailer = $preparedEmail;

                return true;
            });
        $this->mailHelper->method('setLead')
            ->willReturnCallback(static function (array $contact) use (&$contactId): void {
                $contactId = $contact['id'];
            });
        $this->mailHelper->method('createEmailStat')
            ->willReturnCallback(static function () use (&$emailInMailer, &$contactId): Stat {
                $contact = new Lead();
                $contact->setId($contactId);
                $stat = new Stat();
                $stat->setEmail($emailInMailer);
                $stat->setLead($contact);

                return $stat;
            });

        return $email;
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
            ->willReturn(false);

        $this->assertFalse($this->emailModel->setDoNotContactLead($lead, 'comment'));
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

        $leadEntity = (new Lead())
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
            $this->createStub(CacheStorageHelper::class),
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
            $this->createStub(CopyRepository::class), // $copyRepository
            $this->createStub(StatDeviceRepository::class), // $statDeviceRepository
            $this->leadDeviceRepository, // $leadDeviceRepository
            $this->createStub(CampaignRepository::class), // $campaignRepository
            $this->createStub(DoNotContactRepository::class), // $doNotContactRepository
            $this->createStub(TrackableRepository::class), // $trackableRepository
            $this->createStub(LeadRepository::class), // $leadRepository
            $this->createStub(LeadEventLogRepository::class), // $leadEventLogRepository
            $this->companyRepository, // $companyRepository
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

        $reflection = new \ReflectionClass($contactDevice);
        $prop       = $reflection->getProperty('id');
        $prop->setValue($contactDevice, 1);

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
        $list = $this->createMock(LeadList::class);
        $list->method('getName')->willReturn(self::SEGMENT_A);

        $lists = new ArrayCollection([$list]);

        $result = $this->getEmailListStats($lists);

        $this->assertCount(1, $result['datasets']);
        $this->assertEquals(self::SEGMENT_A, $result['datasets'][0]['label']);
    }

    public function testGetEmailListStatsTwoSegments(): void
    {
        $list = $this->createMock(LeadList::class);
        $list->method('getName')->willReturn(self::SEGMENT_A);

        $list2 = $this->createMock(LeadList::class);
        $list2->method('getName')->willReturn(self::SEGMENT_B);

        $lists = new ArrayCollection([$list, $list2]);

        $result = $this->getEmailListStats($lists);

        $this->assertCount(3, $result['datasets']);
        $this->assertEquals(self::SEGMENT_A, $result['datasets'][1]['label']);
        $this->assertEquals(self::SEGMENT_B, $result['datasets'][2]['label']);
    }

    private function createTrackingPreferenceHelper(): ContactTrackingPreferenceHelper
    {
        $unitOfWork = $this->createStub(UnitOfWork::class);
        $unitOfWork->method('getEntityPersister')->willReturn($this->createStub(EntityPersister::class));

        $entityManager = $this->createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn(new ClassMetadata(TrackingPreference::class));
        $entityManager->method('getUnitOfWork')->willReturn($unitOfWork);

        $managerRegistry = $this->createStub(ManagerRegistry::class);
        $managerRegistry->method('getManagerForClass')->willReturn($entityManager);

        return new ContactTrackingPreferenceHelper(new TrackingPreferenceRepository($managerRegistry), $this->createStub(EntityManagerInterface::class));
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

        $this->emailEntity->method('getLists')->willReturn($lists);
        $this->entityManager->method('getConnection')->willReturn($this->createStub(Connection::class));

        $dateFromObject = new \DateTime('now');
        $dateToObject   = new \DateTime('-1 month');

        $this->emailEntity->method('getLists')->willReturn($lists);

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
        $listener   = function (EmailEvent $event) use ($child): void {
            $isChild = $event->getEmail() === $child;
            $this->assertSame($isChild, $this->emailModel->isUpdatingTranslationChildren());
        };
        $this->eventDispatcher->addListener(EmailEvents::EMAIL_PRE_SAVE, $listener);
        $this->eventDispatcher->addListener(EmailEvents::EMAIL_POST_SAVE, $listener);
        $emailRepository = $this->createStub(EmailRepository::class);
        $this->entityManager->method('getRepository')->willReturn($emailRepository);
        $this->emailModel->saveEntity($email);
        $this->assertFalse($this->emailModel->isUpdatingTranslationChildren());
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
