<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Model;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\AssetBundle\Model\AssetModel;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Helper\ThemeHelper;
use Mautic\EmailBundle\Entity\CopyRepository;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\Exception\FailedToSendToContactException;
use Mautic\EmailBundle\Helper\DTO\AddressDTO;
use Mautic\EmailBundle\Helper\FromEmailHelper;
use Mautic\EmailBundle\Helper\MailHashHelper;
use Mautic\EmailBundle\Helper\MailHelper;
use Mautic\EmailBundle\Helper\SMimeHelper;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\EmailBundle\Model\SendEmailToContact;
use Mautic\EmailBundle\MonitoredEmail\Mailbox;
use Mautic\EmailBundle\Stat\StatHelper;
use Mautic\EmailBundle\Tests\Helper\Transport\BatchTransport;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\PageBundle\Model\RedirectModel;
use Mautic\PageBundle\Model\TrackableModel;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Routing\Router;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class SendEmailToContactTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @var array<array<string,int|string>>
     */
    private array $contacts = [
        [
            'id'        => 1,
            'email'     => 'contact1@somewhere.com',
            'firstname' => 'Contact',
            'lastname'  => '1',
            'owner_id'  => 1,
        ],
        [
            'id'        => 2,
            'email'     => 'contact2@somewhere.com',
            'firstname' => 'Contact',
            'lastname'  => '2',
            'owner_id'  => 0,
        ],
        [
            'id'        => 3,
            'email'     => 'contact3@somewhere.com',
            'firstname' => 'Contact',
            'lastname'  => '3',
            'owner_id'  => 2,
        ],
        [
            'id'        => 4,
            'email'     => 'contact4@somewhere.com',
            'firstname' => 'Contact',
            'lastname'  => '4',
            'owner_id'  => 1,
        ],
    ];

    private MockObject&FromEmailHelper $fromEmaiHelper;

    private MockObject&CoreParametersHelper $coreParametersHelper;

    private \PHPUnit\Framework\MockObject\Stub&Mailbox $mailbox;

    private \PHPUnit\Framework\MockObject\Stub&LoggerInterface $loggerMock;

    private MailHashHelper $mailHashHelper;

    private \PHPUnit\Framework\MockObject\Stub&TranslatorInterface $translator;

    private MockObject&MailHelper $mailHelper;

    private MockObject&DoNotContact $dncModel;

    private MockObject&EmailStatModel $emailStatModel;

    private \PHPUnit\Framework\MockObject\Stub&Environment $twig;

    private MockObject&SMimeHelper $sMimeHelper;

    private \PHPUnit\Framework\MockObject\Stub&EventDispatcherInterface $dispatcher;

    private \PHPUnit\Framework\MockObject\Stub&PathsHelper $pathsHelper;

    private \PHPUnit\Framework\MockObject\Stub&AssetModel $assetModel;

    private \PHPUnit\Framework\MockObject\Stub&TrackableModel $trackableModel;

    private \PHPUnit\Framework\MockObject\Stub&RedirectModel $redirectModel;

    private StatHelper $statHelper;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dncModel             = $this->createMock(DoNotContact::class);
        $this->mailHelper           = $this->createMock(MailHelper::class);
        $this->emailStatModel       = $this->createMock(EmailStatModel::class);
        $this->statHelper           = new StatHelper($this->emailStatModel);
        $this->fromEmaiHelper       = $this->createMock(FromEmailHelper::class);
        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);
        $this->mailbox              = $this->createStub(Mailbox::class);
        $this->loggerMock           = $this->createStub(LoggerInterface::class);
        $this->mailHashHelper       = new MailHashHelper($this->coreParametersHelper);
        $this->translator           = $this->createStub(TranslatorInterface::class);
        $this->twig                 = $this->createStub(Environment::class);
        $this->sMimeHelper          = $this->createMock(SMimeHelper::class);
        $this->pathsHelper          = $this->createStub(PathsHelper::class);
        $this->dispatcher           = $this->createStub(EventDispatcherInterface::class);
        $this->assetModel           = $this->createStub(AssetModel::class);
        $this->trackableModel       = $this->createStub(TrackableModel::class);
        $this->redirectModel        = $this->createStub(RedirectModel::class);

        $this->sMimeHelper->method('signContent')
            ->willReturnCallback(fn (MauticMessage $message): MauticMessage => $message);

        $this->fromEmaiHelper->method('getFrom')
            ->willReturn(new AddressDTO('someone@somewhere.com'));
    }

    #[TestDox('Tests that all contacts are temporarily failed if an Email entity happens to be incorrectly configured')]
    public function testContactsAreFailedIfSettingEmailEntityFails(): void
    {
        $this->mailHelper->method('setEmail')
            ->willReturn(false);

        // This should not be called because contact emails are just fine; the problem is with the email entity
        $this->dncModel->expects($this->never())
            ->method('addDncForContact');

        $model = new SendEmailToContact($this->mailHelper, $this->statHelper, $this->dncModel, $this->translator);

        $email = new Email();
        $model->setEmail($email);

        foreach ($this->contacts as $contact) {
            try {
                $model->setContact($contact)
                    ->send();
            } catch (FailedToSendToContactException) {
            }
        }

        $model->finalFlush();

        $failedContacts = $model->getFailedContacts();

        $this->assertCount(4, $failedContacts);
    }

    #[TestDox('Tests that bad emails are failed')]
    public function testExceptionIsThrownIfEmailIsSentToBadContact(): void
    {
        $emailMock = $this->createMock(Email::class);
        $emailMock
            ->method('getId')
            ->willReturn(1);

        $this->mailHelper->method('setEmail')
            ->willReturn(true);
        $this->mailHelper->method('addTo')
            ->willReturnCallback(
                fn ($email): bool => '@bad.com' !== $email
            );
        $this->mailHelper->method('queue')
            ->willReturn([true, []]);

        $stat = new Stat();
        $stat->setEmail($emailMock);
        $this->mailHelper->method('createEmailStat')
            ->willReturn($stat);

        $this->dncModel->expects($this->once())
            ->method('addDncForContact');

        $model = new SendEmailToContact($this->mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($emailMock);

        $contacts             = $this->contacts;
        $contacts[0]['email'] = '@bad.com';

        $exceptionThrown = false;
        foreach ($contacts as $contact) {
            try {
                $model->setContact($contact)
                    ->send();
            } catch (FailedToSendToContactException) {
                $exceptionThrown = true;
            }
        }

        if (!$exceptionThrown) {
            $this->fail('FailedToSendToContactException not thrown');
        }

        $model->finalFlush();

        $failedContacts = $model->getFailedContacts();

        $this->assertCount(1, $failedContacts);
    }

    #[TestDox('Test a tokenized transport that limits batches does not throw BatchQueueMaxException on subsequent contacts when one fails')]
    public function testBadEmailDoesNotCauseBatchQueueMaxExceptionOnSubsequentContacts(): void
    {
        /** @var Email&MockObject $emailMock */
        $emailMock = $this->createMock(Email::class);
        $emailMock->method('getId')->willReturn(1);
        $emailMock->method('getFromAddress')->willReturn('test@mautic.com');
        $emailMock->method('getSubject')->willReturn('Subject');
        $emailMock->method('getCustomHtml')->willReturn('<html>{unsubscribe_url}</html>');

        // Use our test token transport limiting to 1 recipient per queue
        $transport = new BatchTransport(false, 1);
        $mailer    = new Mailer($transport);

        $routerMock  = $this->createStub(Router::class);

        $requestStack = new RequestStack();

        $this->fromEmaiHelper->method('getFromAddressConsideringOwner')
            ->willReturn(new AddressDTO('someone@somewhere.com'));

        $this->coreParametersHelper->method('get')->willReturnCallback(
            fn ($param): string => match ($param) {
                'mailer_from_email' => 'nobody@nowhere.com',
                'secret_key'        => 'secret',
                default             => '',
            }
        );

        $themeHelper = $this->createMock(ThemeHelper::class);
        $themeHelper->expects($this->never())
            ->method('checkForTwigTemplate');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never()) // Never to make sure that the mock is properly tested if needed.
            ->method('getReference');

        /** @var MailHelper&MockObject $mailHelper */
        $mailHelper = $this->getMockBuilder(MailHelper::class)
            ->setConstructorArgs([
                $mailer,
                $this->fromEmaiHelper,
                $this->coreParametersHelper,
                $this->mailbox,
                $this->loggerMock,
                $this->mailHashHelper,
                $routerMock,
                $this->twig,
                $themeHelper,
                $this->pathsHelper,
                $this->dispatcher,
                $requestStack,
                $entityManager,
                $this->assetModel,
                $this->trackableModel,
                $this->redirectModel,
                $this->sMimeHelper,
                $this->emailStatModel,
                $this->createStub(CopyRepository::class),
            ])
            ->onlyMethods(['createEmailStat'])
            ->getMock();

        $mailHelper->method('createEmailStat')
            ->willReturnCallback(
                function () use ($emailMock): Stat {
                    $stat = new Stat();
                    $stat->setEmail($emailMock);

                    /** @var Lead&MockObject $leadMock */
                    $leadMock = $this->createMock(Lead::class);
                    $leadMock->method('getId')
                        ->willReturn(1);

                    $stat->setLead($leadMock);

                    return $stat;
                }
            );

        // Enable queueing
        $mailHelper->enableQueue();

        $this->dncModel->expects($this->once())
            ->method('addDncForContact');

        $model = new SendEmailToContact($mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($emailMock);

        $contacts             = $this->contacts;
        $contacts[0]['email'] = '@bad.com';

        foreach ($contacts as $contact) {
            try {
                $model->setContact($contact)
                    ->send();
            } catch (FailedToSendToContactException) {
                // We're good here
            }
        }

        $model->finalFlush();

        $failedContacts = $model->getFailedContacts();

        $this->assertCount(1, $failedContacts);

        // Our fake transport should have processed 3 metadatas
        $this->assertCount(3, $transport->getMetadatas());

        // We made it this far so all of the emails were processed despite a bad email in the batch
    }

    #[TestDox('A full tokenized batch is sent with the hash of a contact who is in that batch')]
    public function testFullBatchDoesNotCarryTheContactWhoDidNotFit(): void
    {
        /** @var Email&MockObject $emailMock */
        $emailMock = $this->createMock(Email::class);
        $emailMock->method('getId')->willReturn(1);
        $emailMock->method('getFromAddress')->willReturn('test@mautic.com');
        $emailMock->method('getSubject')->willReturn('Subject');
        $emailMock->method('getCustomHtml')->willReturn('<html>Hello</html>');

        $transport = new BatchTransport(false, 1);
        $mailer    = new Mailer($transport);

        $this->fromEmaiHelper->method('getFromAddressConsideringOwner')
            ->willReturn(new AddressDTO('someone@somewhere.com'));

        $this->coreParametersHelper->method('get')->willReturnCallback(
            fn ($param): string => match ($param) {
                'mailer_from_email' => 'nobody@nowhere.com',
                'secret_key'        => 'secret',
                default             => '',
            }
        );

        $themeHelper = $this->createMock(ThemeHelper::class);
        $themeHelper->expects($this->never())
            ->method('checkForTwigTemplate');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never())
            ->method('getReference');

        /** @var MailHelper&MockObject $mailHelper */
        $mailHelper = $this->getMockBuilder(MailHelper::class)
            ->setConstructorArgs([
                $mailer,
                $this->fromEmaiHelper,
                $this->coreParametersHelper,
                $this->mailbox,
                $this->loggerMock,
                $this->mailHashHelper,
                $this->createStub(Router::class),
                $this->twig,
                $themeHelper,
                $this->pathsHelper,
                $this->dispatcher,
                new RequestStack(),
                $entityManager,
                $this->assetModel,
                $this->trackableModel,
                $this->redirectModel,
                $this->sMimeHelper,
                $this->emailStatModel,
                $this->createStub(CopyRepository::class),
            ])
            ->onlyMethods(['createEmailStat'])
            ->getMock();

        $mailHelper->method('createEmailStat')
            ->willReturnCallback(
                function () use ($emailMock): Stat {
                    $stat = new Stat();
                    $stat->setEmail($emailMock);

                    return $stat;
                }
            );

        $mailHelper->enableQueue();

        $model = new SendEmailToContact($mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($emailMock);

        foreach ([$this->contacts[0], $this->contacts[1]] as $contact) {
            $model->setContact($contact)->send();
        }

        $model->finalFlush();

        $metadatas  = $transport->getMetadatas();
        $leadHashes = $transport->getLeadIdHashes();
        $this->assertCount(2, $metadatas);
        $this->assertCount(2, $leadHashes);

        foreach ($metadatas as $index => $metadata) {
            $hashes = array_column($metadata, 'hashId');
            $this->assertContains($leadHashes[$index], $hashes);
        }

        $this->assertNotContains($leadHashes[0], array_column($metadatas[1], 'hashId'));
    }

    #[TestDox('Test a tokenized transport that fills tokens correctly')]
    public function testBatchQueueContactsHaveTokensHydrated(): void
    {
        $this->coreParametersHelper->expects($this->atLeast(2))
            ->method('get')
            ->willReturnMap([['mailer_from_email', null, 'nobody@nowhere.com'], ['secret_key', null, 'secret']]);

        $emailMock = $this->createMock(Email::class);
        $emailMock->method('getId')->willReturn(1);
        $emailMock->method('getFromAddress')->willReturn('test@mautic.com');
        $emailMock->method('getSubject')->willReturn('Subject');
        $emailMock->method('getCustomHtml')->willReturn('Hi {contactfield=firstname}');

        // Use our test token transport limiting to 1 recipient per queue
        $transport = new BatchTransport(false, 1);
        $mailer    = new Mailer($transport);

        // Mock factory to remove when factory is completely gone.
        $this->coreParametersHelper->method('get')
            ->willReturnCallback(
                fn ($param): string => match ($param) {
                    default => '',
                }
            );

        $mockDispatcher = $this->createMock(EventDispatcher::class);
        $mockDispatcher->method('dispatch')
            ->willReturnCallback(
                function (EmailSendEvent $event, ?string $eventName): EmailSendEvent {
                    $lead = $event->getLead();

                    $tokens = [];
                    foreach ($lead as $field => $value) {
                        $tokens["{contactfield={$field}}"] = $value;
                    }
                    $tokens['{hash}'] = $event->getIdHash();

                    $event->addTokens($tokens);

                    return $event;
                }
            );

        $copyRepoMock  = $this->createStub(CopyRepository::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('getRepository')->willReturn($copyRepoMock);

        $this->fromEmaiHelper->method('getFromAddressConsideringOwner')
            ->willReturn(new AddressDTO('someone@somewhere.com'));

        $themeHelper = $this->createMock(ThemeHelper::class);
        $themeHelper->expects($this->never())
            ->method('checkForTwigTemplate');

        $mailHelper = $this->getMockBuilder(MailHelper::class)
            ->setConstructorArgs([
                $mailer,
                $this->fromEmaiHelper,
                $this->coreParametersHelper,
                $this->mailbox,
                $this->loggerMock,
                $this->mailHashHelper,
                $this->createStub(Router::class),
                $this->twig,
                $themeHelper,
                $this->createStub(PathsHelper::class),
                $mockDispatcher,
                new RequestStack(),
                $entityManager,
                $this->createStub(AssetModel::class),
                $this->createStub(TrackableModel::class),
                $this->createStub(RedirectModel::class),
                $this->sMimeHelper,
                $this->emailStatModel,
                $this->createStub(CopyRepository::class),
            ])
            ->onlyMethods([])
            ->getMock();

        // Enable queueing
        $mailHelper->enableQueue();

        $this->emailStatModel->method('saveEntity')
            ->willReturnCallback(
                function (Stat $stat): void {
                    $tokens = $stat->getTokens();
                    $this->assertGreaterThan(1, count($tokens));
                    $this->assertEquals($stat->getTrackingHash(), $tokens['{hash}']);
                }
            );

        $model = new SendEmailToContact($mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($emailMock);

        foreach ($this->contacts as $contact) {
            try {
                $model->setContact($contact)
                    ->send();
            } catch (FailedToSendToContactException) {
                // We're good here
            }
        }

        $model->finalFlush();

        $this->assertCount(4, $transport->getMetadatas());
    }

    #[TestDox('Test that stat entries are saved in batches of 20')]
    public function testThatStatEntriesAreCreatedAndPersistedEveryBatch(): void
    {
        $this->coreParametersHelper->expects($this->atLeast(2))->method('get')->willReturnMap([['mailer_from_email', null, 'nobody@nowhere.com'], ['secret_key', null, 'secret']]);

        $emailMock = $this->createMock(Email::class);
        $emailMock->method('getId')->willReturn(1);
        $emailMock->method('getFromAddress')->willReturn('test@mautic.com');
        $emailMock->method('getSubject')->willReturn('Subject');
        $emailMock->method('getCustomHtml')->willReturn('<html>{unsubscribe_url}</html>');

        // Use our test token transport limiting to 1 recipient per queue
        $transport = new BatchTransport(false, 1);
        $mailer    = new Mailer($transport);

        $this->coreParametersHelper->method('get')
            ->willReturnCallback(
                fn ($param): string => match ($param) {
                    default => '',
                }
            );
        $routerMock = $this->createStub(Router::class);

        $this->fromEmaiHelper->method('getFromAddressConsideringOwner')
            ->willReturn(new AddressDTO('someone@somewhere.com'));

        $themeHelper = $this->createMock(ThemeHelper::class);
        $themeHelper->expects($this->never())
            ->method('checkForTwigTemplate');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never()) // Never to make sure that the mock is properly tested if needed.
            ->method('getReference');

        $requestStack = new RequestStack();

        $mailHelper = $this->getMockBuilder(MailHelper::class)
            ->setConstructorArgs([
                $mailer,
                $this->fromEmaiHelper,
                $this->coreParametersHelper,
                $this->mailbox,
                $this->loggerMock,
                $this->mailHashHelper,
                $routerMock,
                $this->twig,
                $themeHelper,
                $this->pathsHelper,
                $this->dispatcher,
                $requestStack,
                $entityManager,
                $this->assetModel,
                $this->trackableModel,
                $this->redirectModel,
                $this->sMimeHelper,
                $this->emailStatModel,
                $this->createStub(CopyRepository::class),
            ])
            ->onlyMethods(['createEmailStat'])
            ->getMock();

        $mailHelper->expects($this->exactly(21))
            ->method('createEmailStat')
            ->willReturnCallback(
                function () use ($emailMock): Stat {
                    $stat = new Stat();
                    $stat->setEmail($emailMock);

                    $leadMock = $this->createMock(Lead::class);
                    $leadMock->method('getId')->willReturn(1);

                    $stat->setLead($leadMock);

                    return $stat;
                }
            );

        // Enable queueing
        $mailHelper->enableQueue();

        // Here's the test; this should be called after 20 contacts are processed
        $this->emailStatModel->expects($this->exactly(21))
            ->method('saveEntity');

        $this->dncModel->expects($this->never())
            ->method('addDncForContact');

        $model = new SendEmailToContact($mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($emailMock);

        // Let's generate 20 bogus contacts
        $contacts = [];
        $counter  = 0;
        while ($counter <= 20) {
            $contacts[] = [
                'id'        => $counter,
                'email'     => 'email'.uniqid().'@somewhere.com',
                'firstname' => 'Contact',
                'lastname'  => uniqid(),
            ];

            ++$counter;
        }

        foreach ($contacts as $contact) {
            try {
                $model->setContact($contact)
                    ->send();
            } catch (FailedToSendToContactException $exception) {
                $this->fail('FailedToSendToContactException thrown: '.$exception->getMessage());
            }
        }

        $model->finalFlush();

        $failedContacts = $model->getFailedContacts();
        $this->assertCount(0, $failedContacts);
        $this->assertCount(21, $transport->getMetadatas());
    }

    #[TestDox('Test that a failed email from the transport is handled')]
    public function testThatAFailureFromTransportIsHandled(): void
    {
        $this->coreParametersHelper->expects($this->atLeast(2))->method('get')->willReturnMap([['mailer_from_email', null, 'nobody@nowhere.com'], ['secret_key', null, 'secret']]);

        $emailMock = $this->createMock(Email::class);
        $emailMock->method('getId')->willReturn(1);
        $emailMock->method('getFromAddress')->willReturn('test@mautic.com');
        $emailMock->method('getSubject')->willReturn(''); // The subject must be empty for the email to fail.
        $emailMock->method('getCustomHtml')->willReturn('<html>{unsubscribe_url}</html>');

        // Use our test token transport limiting to 1 recipient per queue
        $transport = new BatchTransport(true, 1);
        $mailer    = new Mailer($transport);

        $this->coreParametersHelper->method('get')
            ->willReturnCallback(
                fn ($param): string => match ($param) {
                    default => '',
                }
            );

        $this->fromEmaiHelper->method('getFromAddressConsideringOwner')->willReturn(new AddressDTO('someone@somewhere.com'));
        $routerMock = $this->createStub(Router::class);

        $themeHelper = $this->createMock(ThemeHelper::class);
        $themeHelper->expects($this->never())
            ->method('checkForTwigTemplate');

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never()) // Never to make sure that the mock is properly tested if needed.
            ->method('getReference');

        $requestStack = new RequestStack();

        /** @var MockObject&MailHelper $mailHelper */
        $mailHelper = $this->getMockBuilder(MailHelper::class)
            ->setConstructorArgs([
                $mailer,
                $this->fromEmaiHelper,
                $this->coreParametersHelper,
                $this->mailbox,
                $this->loggerMock,
                $this->mailHashHelper,
                $routerMock,
                $this->twig,
                $themeHelper,
                $this->pathsHelper,
                $this->dispatcher,
                $requestStack,
                $entityManager,
                $this->assetModel,
                $this->trackableModel,
                $this->redirectModel,
                $this->sMimeHelper,
                $this->emailStatModel,
                $this->createStub(CopyRepository::class),
            ])
            ->onlyMethods(['createEmailStat'])
            ->getMock();

        $mailHelper->method('createEmailStat')
            ->willReturnCallback(
                function () use ($emailMock): Stat {
                    $stat = new Stat();
                    $stat->setEmail($emailMock);

                    $leadMock = $this->createMock(Lead::class);
                    $leadMock->method('getId')->willReturn(1);

                    $stat->setLead($leadMock);

                    return $stat;
                }
            );

        // Enable queueing
        $mailHelper->enableQueue();

        $this->dncModel->expects($this->never())->method('addDncForContact');

        $model = new SendEmailToContact($mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($emailMock);

        foreach ($this->contacts as $contact) {
            try {
                $model->setContact($contact)->send();
            } catch (FailedToSendToContactException) {
                // We're good here
            }
        }

        $model->finalFlush();

        $failedContacts = $model->getFailedContacts();

        $this->assertCount(1, $failedContacts);

        $counts = $model->getSentCounts();

        // Should have increased to 4, one failed via the transport so back down to 3
        $this->assertEquals(3, $counts[1]);

        // One error message from the transport
        $errorMessages = $model->getErrors();
        $this->assertCount(1, $errorMessages);
    }

    #[TestDox('Test that sending an email with invalid Bcc address is handled')]
    public function testThatInvalidBccFailureIsHandled(): void
    {
        defined('MAUTIC_ENV') || define('MAUTIC_ENV', 'test');

        /** @var MockObject&FromEmailHelper $fromEmailHelper */
        $fromEmailHelper = $this->createStub(FromEmailHelper::class);

        /** @var MockObject&CoreParametersHelper $coreParametersHelper */
        $coreParametersHelper = $this->createMock(CoreParametersHelper::class);

        /** @var MockObject&Mailbox $mailbox */
        $mailbox = $this->createStub(Mailbox::class);

        /** @var MockObject&LoggerInterface $logger */
        $logger = $this->createStub(LoggerInterface::class);

        /** @var MockObject&RouterInterface $router */
        $router = $this->createStub(RouterInterface::class);

        /** @var MockObject&Environment $twig */
        $twig = $this->createStub(Environment::class);

        $themeHelper = $this->createMock(ThemeHelper::class);
        $themeHelper->expects($this->never())
            ->method('checkForTwigTemplate');

        $coreParametersHelper->expects($this->atLeast(3))->method('get')
            ->willReturnMap(
                [
                    ['mailer_from_email', null, 'nobody@nowhere.com'],
                    ['mailer_from_name', null, 'No Body'],
                    ['mailer_return_path', false, null],
                ]
            );

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->expects($this->never()) // Never to make sure that the mock is properly tested if needed.
            ->method('getReference');

        $requestStack = new RequestStack();

        $mailer         = new Mailer(new BatchTransport());
        $mailHelper     = new MailHelper(
            $mailer,
            $fromEmailHelper,
            $coreParametersHelper,
            $mailbox,
            $logger,
            $this->mailHashHelper,
            $router,
            $twig,
            $themeHelper,
            $this->pathsHelper,
            $this->dispatcher,
            $requestStack,
            $entityManager,
            $this->assetModel,
            $this->trackableModel,
            $this->redirectModel,
            $this->sMimeHelper,
            $this->emailStatModel,
            $this->createStub(CopyRepository::class),
        );
        $dncModel       = $this->createStub(DoNotContact::class);
        $translator     = $this->createStub(TranslatorInterface::class);
        $model          = new SendEmailToContact($mailHelper, $this->statHelper, $dncModel, $translator);
        $emailMock      = $this->createMock(Email::class);
        $emailMock->method('getId')->willReturn(1);
        $emailMock->method('getSubject')->willReturn('subject');
        $emailMock->method('getCustomHtml')->willReturn('content');

        // Set invalid BCC (should use comma as separator)
        $emailMock
            ->method('getBccAddress')
            ->willReturn('test@mautic.com; test@mautic.com');

        $model->setEmail($emailMock);

        $stat = new Stat();
        $stat->setEmail($emailMock);

        $this->expectException(FailedToSendToContactException::class);
        $this->expectExceptionMessage('Email "test@mautic.com; test@mautic.com" does not comply with addr-spec of RFC 2822.');

        // Send should trigger the FailedToSendToContactException
        $model->setContact($this->contacts[0])->send();
    }

    #[TestDox('Test that flush calls getErrors even when flushQueue returns true')]
    public function testFlushCallsGetErrorsWhenFlushQueueReturnsTrue(): void
    {
        $emailMock = $this->createMock(Email::class);
        $emailMock->method('getId')->willReturn(1);

        $this->mailHelper->method('setEmail')
            ->willReturn(true);

        // flushQueue returns true (no fatal error)
        $this->mailHelper->method('flushQueue')
            ->willReturn(true);

        // getErrors should be called even though flushQueue returned true
        // This is the key behavior change - previously getErrors was only called when flushQueue returned false
        $this->mailHelper->expects($this->once())
            ->method('getErrors')
            ->willReturn([]);

        $model = new SendEmailToContact($this->mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($emailMock);

        // Flush should call getErrors regardless of flushQueue's return value
        $model->flush();
    }

    #[TestDox('Test that flush processes failures even when flushQueue returns true')]
    public function testFlushProcessesFailuresWhenFlushQueueReturnsTrue(): void
    {
        $emailMock = $this->createMock(Email::class);
        $emailMock->method('getId')->willReturn(1);

        $this->mailHelper->method('setEmail')
            ->willReturn(true);

        // Create a stat that will be found by statHelper
        $stat = new Stat();
        $stat->setEmail($emailMock);
        $leadMock = $this->createMock(Lead::class);
        $leadMock->method('getId')->willReturn(123);
        $stat->setLead($leadMock);

        // Add the stat to statHelper so it can be found during processSendFailures
        $this->statHelper->storeStat($stat, 'failed@example.com');

        // flushQueue returns true (no fatal error - some emails succeeded)
        $this->mailHelper->method('flushQueue')
            ->willReturn(true);

        // But getErrors still returns failures for emails that failed
        // This is the critical scenario: partial batch failure
        $sendFailures = [
            'failures' => ['failed@example.com'],
            'Error sending to failed@example.com',
        ];
        $this->mailHelper->method('getErrors')
            ->willReturn($sendFailures);

        $model = new SendEmailToContact($this->mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($emailMock);

        // Initialize the email sent count so downEmailSentCount doesn't trigger warnings
        $reflection = new \ReflectionClass($model);
        $property = $reflection->getProperty('emailSentCounts');
        $property->setValue($model, [1 => 1]); // Email ID 1 has 1 sent

        // Before the fix, this would not process the failure because flushQueue returned true
        // After the fix, failures are processed regardless of flushQueue's return value
        $model->flush();

        $failedContacts = $model->getFailedContacts();
        $this->assertCount(1, $failedContacts);
        $this->assertEquals('failed@example.com', $failedContacts[123]);
    }

    #[TestDox('Test that flush skips getErrors when emailEntityId is not set')]
    public function testFlushSkipsGetErrorsWhenNoEmailEntity(): void
    {
        // When emailEntityId is null, flushQueue and getErrors should not be called at all
        $this->mailHelper->expects($this->never())
            ->method('flushQueue');

        $this->mailHelper->expects($this->never())
            ->method('getErrors');

        $model = new SendEmailToContact($this->mailHelper, $this->statHelper, $this->dncModel, $this->translator);

        // Don't set an email entity - emailEntityId will remain null
        $model->flush();
    }

    public function testPreSendFailureDoesNotDeleteAnEarlierStatForTheSameAddress(): void
    {
        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn(9);
        $this->prepareStatRollbackMailer($email, function (?\Closure $callback, int $attempt): array {
            if (1 === $attempt && null !== $callback) {
                $callback();

                return [true, []];
            }

            return [false, ['vetoed']];
        });

        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->never())->method('deleteStats');
        $this->emailStatModel->method('getRepository')->willReturn($repository);

        $model = new SendEmailToContact($this->mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($email);
        $model->setContact($this->sharedAddressContact(1, 'Ada'))->send();

        try {
            $model->setContact($this->sharedAddressContact(2, 'Grace'))->send();
            $this->fail('The vetoed send was expected to fail.');
        } catch (FailedToSendToContactException) {
        }

        $model->finalFlush();
        $this->assertSame([9 => 1], $model->getSentCounts());
    }

    public function testFailedSendDeletesTheStatCreatedForThatAttempt(): void
    {
        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn(9);
        $this->prepareStatRollbackMailer($email, function (?\Closure $callback, int $attempt): array {
            if (null !== $callback) {
                $callback();
            }

            return [false, ['transport failed']];
        });

        $repository = $this->createMock(StatRepository::class);
        $repository->expects($this->once())->method('deleteStats')->with(['stat-a']);
        $this->emailStatModel->method('getRepository')->willReturn($repository);

        $model = new SendEmailToContact($this->mailHelper, $this->statHelper, $this->dncModel, $this->translator);
        $model->setEmail($email);

        try {
            $model->setContact($this->sharedAddressContact(1, 'Ada'))->send();
            $this->fail('The failed send was expected to throw.');
        } catch (FailedToSendToContactException) {
        }

        $model->finalFlush();
        $this->assertSame([9 => 0], $model->getSentCounts());
    }

    /**
     * @param \Closure(?\Closure, int): array{0: bool, 1: array<int, string>} $queue
     */
    private function prepareStatRollbackMailer(Email&MockObject $email, \Closure $queue): void
    {
        $this->emailStatModel->method('saveEntity')->willReturnCallback(static function (Stat $stat): void {
            (new \ReflectionProperty(Stat::class, 'id'))->setValue($stat, 'stat-a');
        });
        $this->mailHelper->method('setEmail')->willReturn(true);
        $this->mailHelper->method('addTo')->willReturn(true);
        $this->mailHelper->method('inTokenizationMode')->willReturn(false);
        $this->mailHelper->method('createEmailStat')->willReturnCallback(static function () use ($email): Stat {
            $stat = new Stat();
            $stat->setEmail($email);

            return $stat;
        });

        $callback = null;
        $attempts = 0;
        $this->mailHelper->method('afterTokensAreGenerated')->willReturnCallback(static function (\Closure $registered) use (&$callback): void {
            $callback = $registered;
        });
        $this->mailHelper->method('queue')->willReturnCallback(function () use (&$callback, &$attempts, $queue): array {
            return $queue($callback, ++$attempts);
        });
    }

    /**
     * @return array{id: int, email: string, firstname: string, lastname: string}
     */
    private function sharedAddressContact(int $id, string $firstname): array
    {
        return [
            'id'        => $id,
            'email'     => 'shared@example.com',
            'firstname' => $firstname,
            'lastname'  => 'Doe',
        ];
    }
}
