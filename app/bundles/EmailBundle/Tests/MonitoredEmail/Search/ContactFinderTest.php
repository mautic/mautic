<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\MonitoredEmail\Search;

use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\MonitoredEmail\Processor\Address;
use Mautic\EmailBundle\MonitoredEmail\Search\ContactFinder;
use Mautic\EmailBundle\MonitoredEmail\Search\Result;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContactFinder::class)]
#[CoversClass(Result::class)]
#[CoversClass(Address::class)]
final class ContactFinderTest extends TestCase
{
    #[TestDox('Contact should be found via contact email address')]
    public function testContactFoundByDelegationForAddress(): void
    {
        $lead = new Lead();
        $lead->setEmail('contact@email.com');

        $statRepository = $this->createMock(StatRepository::class);
        $statRepository->expects($this->never())
            ->method('findOneBy');

        $leadRepository = $this->createMock(LeadRepository::class);
        $leadRepository->expects($this->once())
            ->method('getContactsByEmail')
            ->willReturn([$lead]);

        $logger = $this->createStub(Logger::class);

        $finder = new ContactFinder($statRepository, $leadRepository, $logger);
        $result = $finder->find($lead->getEmail(), 'contact@test.com');

        $this->assertEquals([$lead], $result->getContacts());
    }

    #[TestDox('Contact should be found via a hash in to email address')]
    public function testContactFoundByDelegationForHash(): void
    {
        $lead = new Lead();
        $lead->setEmail('contact@email.com');

        $stat = new Stat();
        $stat->setLead($lead);

        $statRepository = $this->createMock(StatRepository::class);
        $statRepository->expects($this->once())
            ->method('findOneBy')
            ->willReturnCallback(
                function (array $criteria) use ($stat): Stat {
                    $this->assertArrayHasKey('trackingHash', $criteria);
                    $stat->setTrackingHash($criteria['trackingHash']);

                    $email = new Email();
                    $stat->setEmail($email);

                    return $stat;
                }
            );

        $leadRepository = $this->createMock(LeadRepository::class);
        $leadRepository->expects($this->never())
            ->method('getContactsByEmail');

        $logger = $this->createStub(Logger::class);

        $finder = new ContactFinder($statRepository, $leadRepository, $logger);
        $result = $finder->find($lead->getEmail(), 'test+unsubscribe_123abc@test.com');

        $this->assertEquals($result->getStat(), $stat);
        $this->assertEquals([$lead], $result->getContacts());
    }

    #[TestDox('Missing email address should give an empty result')]
    public function testNoContactFoundForNullAddress(): void
    {
        $leadRepository = $this->createMock(LeadRepository::class);
        $leadRepository->expects($this->never())
            ->method('getContactsByEmail');

        $finder = new ContactFinder(
            $this->createStub(StatRepository::class),
            $leadRepository,
            $this->createStub(Logger::class)
        );

        $this->assertSame([], $finder->findByAddress(null)->getContacts());
    }
}
