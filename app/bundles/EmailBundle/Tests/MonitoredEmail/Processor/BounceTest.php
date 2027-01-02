<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\MonitoredEmail\Processor;

use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Mailer\Transport\BounceProcessorInterface;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\EmailBundle\MonitoredEmail\Message;
use Mautic\EmailBundle\MonitoredEmail\Processor\Bounce;
use Mautic\EmailBundle\MonitoredEmail\Processor\Bounce\BouncedEmail;
use Mautic\EmailBundle\MonitoredEmail\Processor\Bounce\Definition\Category;
use Mautic\EmailBundle\MonitoredEmail\Processor\Bounce\Definition\Type;
use Mautic\EmailBundle\MonitoredEmail\Search\ContactFinder;
use Mautic\EmailBundle\MonitoredEmail\Search\Result;
use Mautic\EmailBundle\Tests\MonitoredEmail\Transport\TestTransport;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\TestDox;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\NullTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

final class BounceTest extends \PHPUnit\Framework\TestCase
{
    #[TestDox('Test that the transport interface processes the message appropriately')]
    public function testProcessorInterfaceProcessesMessage(): void
    {
        $transport     = new TestTransport();
        $contactFinder = $this->createMock(ContactFinder::class);
        $contactFinder->method('find')
            ->willReturnCallback(
                function ($email, $bounceAddress): Result {
                    $stat = new Stat();

                    $lead = new Lead();
                    $lead->setEmail($email);
                    $stat->setLead($lead);

                    $email = new Email();
                    $stat->setEmail($email);

                    $result = new Result();
                    $result->setStat($stat);
                    $result->setContacts(
                        [
                            $lead,
                        ]
                    );

                    return $result;
                }
            );

        $emailStatModel = $this->createMock(EmailStatModel::class);
        $emailStatModel->expects($this->once())
            ->method('saveEntity');

        $leadModel = $this->createStub(LeadModel::class);

        $translator = $this->createStub(Translator::class);

        $logger = $this->createStub(Logger::class);

        $doNotContact = $this->createStub(DoNotContact::class);

        $bouncer = new Bounce($transport, $contactFinder, $emailStatModel, $leadModel, $translator, $logger, $doNotContact);

        $message = new Message();
        $this->assertTrue($bouncer->process($message));
    }

    #[TestDox('Test that the message is processed appropriately')]
    public function testContactIsFoundFromMessageAndDncRecordAdded(): void
    {
        $transport     = new NullTransport();
        $contactFinder = $this->createMock(ContactFinder::class);
        $contactFinder->method('find')
            ->willReturnCallback(
                function ($email, $bounceAddress): Result {
                    $stat = new Stat();

                    $lead = new Lead();
                    $lead->setEmail($email);
                    $stat->setLead($lead);

                    $email = new Email();
                    $stat->setEmail($email);

                    $result = new Result();
                    $result->setStat($stat);
                    $result->setContacts(
                        [
                            $lead,
                        ]
                    );

                    return $result;
                }
            );

        $emailStatModel = $this->createMock(EmailStatModel::class);
        $emailStatModel->expects($this->once())
            ->method('saveEntity');

        $leadModel = $this->createStub(LeadModel::class);

        $translator = $this->createStub(Translator::class);

        $logger = $this->createStub(Logger::class);

        $doNotContact = $this->createStub(DoNotContact::class);

        $bouncer = new Bounce($transport, $contactFinder, $emailStatModel, $leadModel, $translator, $logger, $doNotContact);

        $message            = new Message();
        $message->to        = ['contact+bounce_123abc@test.com' => null];
        $message->dsnReport = <<<'DSN'
Original-Recipient: sdfgsdfg@seznan.cz
Final-Recipient: rfc822;sdfgsdfg@seznan.cz
Action: failed
Status: 5.4.4
Diagnostic-Code: DNS; Host not found
DSN;

        $this->assertTrue($bouncer->process($message));
    }

    #[TestDox('Test that a contact is not marked as Do Not Contact when the mailbox is full')]
    public function testDncRecordIsNotAddedForSoftBounce(): void
    {
        $stat = new Stat();

        $this->processDsn($stat, $this->getFullMailboxDsn(), 0);

        $this->assertSame(1, $stat->getRetryCount());
        $this->assertFalse($stat->isFailed());
        $this->assertSame('soft', $stat->getOpenDetails()['bounces'][0]['type']);
    }

    #[TestDox('Test that a contact is not marked as Do Not Contact when the delivery is only delayed')]
    public function testDncRecordIsNotAddedForDelayedDelivery(): void
    {
        $stat = new Stat();

        $this->processDsn($stat, <<<'DSN'
Original-Recipient: rfc822;contact@test.com
Final-Recipient: rfc822;contact@test.com
Action: delayed
Status: 4.4.1
Diagnostic-Code: X-Postfix; connect to mx.test.com[192.0.2.1]:25: Connection timed out
DSN, 0);

        $this->assertFalse($stat->isFailed());
    }

    #[TestDox('Test that a contact is marked as Do Not Contact when the soft bounce limit is reached')]
    public function testDncRecordIsAddedWhenSoftBounceLimitIsReached(): void
    {
        $stat = new Stat();
        $stat->setRetryCount(4);

        $this->processDsn($stat, $this->getFullMailboxDsn(), 1);

        $this->assertTrue($stat->isFailed());
    }

    #[TestDox('Test that a contact is marked as Do Not Contact on the first hard bounce')]
    public function testDncRecordIsAddedForHardBounce(): void
    {
        $stat = new Stat();

        $this->processDsn($stat, $this->getUnknownUserDsn(), 1);

        $this->assertTrue($stat->isFailed());
    }

    #[TestDox('Test that a contact is marked as Do Not Contact on a hard bounce when the sent email is not known')]
    public function testDncRecordIsAddedForHardBounceWithoutStat(): void
    {
        $this->processDsn(null, $this->getUnknownUserDsn(), 1);
    }

    #[TestDox('Test that a contact is marked as Do Not Contact when a transport returns a hard bounce that is not flagged as final')]
    public function testDncRecordIsAddedForHardBounceFromTransportWithoutFinalFlag(): void
    {
        $this->processTransportBounce(Type::HARD, Category::UNKNOWN, 1);
    }

    #[TestDox('Test that a contact is not marked as Do Not Contact when a transport returns a soft bounce')]
    public function testDncRecordIsNotAddedForSoftBounceFromTransport(): void
    {
        $this->processTransportBounce(Type::SOFT, Category::FULL, 0);
    }

    #[TestDox('Test that a soft bounce is ignored when the sent email is not known')]
    public function testDncRecordIsNotAddedForSoftBounceWithoutStat(): void
    {
        $this->processDsn(null, $this->getFullMailboxDsn(), 0);
    }

    private function processTransportBounce(string $type, string $category, int $expectedDncRecords): void
    {
        $bounce = (new BouncedEmail())
            ->setContactEmail('contact@test.com')
            ->setType($type)
            ->setRuleCategory($category);

        $transport = new class($bounce) implements TransportInterface, BounceProcessorInterface {
            public function __construct(private readonly BouncedEmail $bounce)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                return null;
            }

            public function __toString(): string
            {
                return 'test://';
            }

            public function processBounce(Message $message): BouncedEmail
            {
                return $this->bounce;
            }
        };

        $this->processMessage($transport, new Message(), null, $expectedDncRecords);
    }

    private function processDsn(?Stat $stat, string $dsnReport, int $expectedDncRecords): void
    {
        $message            = new Message();
        $message->to        = ['contact+bounce_123abc@test.com' => null];
        $message->dsnReport = $dsnReport;

        $this->processMessage(new NullTransport(), $message, $stat, $expectedDncRecords);
    }

    private function processMessage(TransportInterface $transport, Message $message, ?Stat $stat, int $expectedDncRecords): void
    {
        $result = new Result();
        $result->setContacts([new Lead()]);
        if ($stat) {
            $result->setStat($stat);
        }

        $contactFinder = $this->createStub(ContactFinder::class);
        $contactFinder->method('find')->willReturn($result);

        $doNotContact = $this->createMock(DoNotContact::class);
        $doNotContact->expects($this->exactly($expectedDncRecords))->method('addDncForContact');

        $bouncer = new Bounce(
            $transport,
            $contactFinder,
            $this->createStub(EmailStatModel::class),
            $this->createStub(LeadModel::class),
            $this->createStub(Translator::class),
            $this->createStub(Logger::class),
            $doNotContact
        );

        $this->assertTrue($bouncer->process($message));
    }

    private function getUnknownUserDsn(): string
    {
        return <<<'DSN'
Original-Recipient: rfc822;contact@test.com
Final-Recipient: rfc822;contact@test.com
Action: failed
Status: 5.1.1
Diagnostic-Code: smtp; 550 5.1.1 User unknown
DSN;
    }

    private function getFullMailboxDsn(): string
    {
        return <<<'DSN'
Original-Recipient: rfc822;contact@test.com
Final-Recipient: rfc822;contact@test.com
Action: failed
Status: 5.2.2
Diagnostic-Code: smtp; 552 5.2.2 Over quota
DSN;
    }
}
