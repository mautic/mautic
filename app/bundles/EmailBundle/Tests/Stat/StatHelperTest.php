<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Stat;

use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\EmailBundle\Stat\Exception\StatNotFoundException;
use Mautic\EmailBundle\Stat\StatHelper;
use Mautic\LeadBundle\Entity\Lead;
use PHPUnit\Framework\Attributes\DataProvider;

final class StatHelperTest extends \PHPUnit\Framework\TestCase
{
    public function testStatsAreCreatedAndDeleted(): void
    {
        $emailStatmodel     = $this->createMock(EmailStatModel::class);
        $mockStatRepository = $this->createMock(StatRepository::class);

        $emailStatmodel->method('getRepository')->willReturn($mockStatRepository);

        $mockStatRepository->expects($this->once())
            ->method('deleteStats')
            ->with([1, 2, 3, 4, 5]);

        $statHelper = new StatHelper($emailStatmodel);

        $mockEmail = $this->createMock(Email::class);
        $mockEmail->method('getId')
            ->willReturn(15);

        $counter = 1;
        while ($counter <= 5) {
            $stat = $this->createMock(Stat::class);

            $stat->method('getId')
                ->willReturn((string) $counter);

            $stat->method('getEmail')
                ->willReturn($mockEmail);

            $lead = $this->createMock(Lead::class);

            $lead->method('getId')
                ->willReturn($counter * 10);

            $stat->method('getLead')
                ->willReturn($lead);

            $emailAddress = "contact{$counter}@test.com";
            $statHelper->storeStat($stat, $emailAddress);

            // Delete it
            try {
                $reference = $statHelper->getStat($emailAddress);
                $this->assertEquals($reference->getLeadId(), $counter * 10);
                $statHelper->markForDeletion($reference);
            } catch (StatNotFoundException) {
                $this->fail("Stat not found for {$emailAddress}");
            }

            ++$counter;
        }

        $statHelper->deletePending();
    }

    public function testStatsThatCouldNotBeDeletedAreDeletedTheNextTime(): void
    {
        $deletedIds     = [];
        $numberOfCalls  = 0;
        $statRepository = $this->createMock(StatRepository::class);
        $statRepository->expects($this->exactly(2))
            ->method('deleteStats')
            ->willReturnCallback(static function (array $ids) use (&$deletedIds, &$numberOfCalls): void {
                if (1 === ++$numberOfCalls) {
                    throw new \RuntimeException('Made up');
                }

                $deletedIds = $ids;
            });
        $emailStatModel = $this->createMock(EmailStatModel::class);
        $emailStatModel->method('getRepository')->willReturn($statRepository);

        $email = $this->createMock(Email::class);
        $email->method('getId')->willReturn(15);
        $stat = $this->createMock(Stat::class);
        $stat->method('getId')->willReturn('1');
        $stat->method('getEmail')->willReturn($email);

        $statHelper = new StatHelper($emailStatModel);
        $statHelper->storeStat($stat, 'contact@test.com');
        $statHelper->markForDeletion($statHelper->getStat('contact@test.com'));

        try {
            $statHelper->deletePending();
            $this->fail('The error must be thrown.');
        } catch (\RuntimeException) {
        }
        $statHelper->reset();

        $statHelper->deletePending();
        $this->assertSame(['1'], $deletedIds);

        $statHelper->deletePending();
        $this->expectException(StatNotFoundException::class);
        $statHelper->getStat('contact@test.com');
    }

    /**
     * @return iterable<string, array{?string, int}>
     */
    public static function provideStatIds(): iterable
    {
        yield 'error before the stat is saved' => [null, 0];
        yield 'error after the stat is saved' => ['1', 1];
    }

    #[DataProvider('provideStatIds')]
    public function testSavedStatIsDeletedWhenAListenerFails(?string $statId, int $numberOfDeletes): void
    {
        $statRepository = $this->createMock(StatRepository::class);
        $statRepository->expects($this->exactly($numberOfDeletes))->method('deleteStats')->with([$statId]);
        $emailStatModel = $this->createMock(EmailStatModel::class);
        $emailStatModel->method('getRepository')->willReturn($statRepository);
        $emailStatModel->method('saveEntity')->willThrowException(new \RuntimeException('Made up'));
        $stat = $this->createMock(Stat::class);
        $stat->method('getId')->willReturn($statId);

        $statHelper = new StatHelper($emailStatModel);
        try {
            $statHelper->storeStat($stat, 'contact@test.com');
            $this->fail('The error must be thrown.');
        } catch (\RuntimeException $error) {
            $this->assertSame('Made up', $error->getMessage());
        }

        $statHelper->deletePending();
    }

    public function testStatsOfTwoContactsWithTheSameAddressAreKeptApart(): void
    {
        $email      = (new Email())->setId(15);
        $statHelper = new StatHelper($this->createStub(EmailStatModel::class));
        foreach ([10, 20] as $contactId) {
            $contact = new Lead();
            $contact->setId($contactId);
            $stat = new Stat();
            $stat->setEmail($email);
            $stat->setLead($contact);
            $statHelper->storeStat($stat, 'shared@test.com');
        }

        $this->assertSame(10, $statHelper->getStat('shared@test.com', 10)->getLeadId());
        $this->assertSame(20, $statHelper->getStat('shared@test.com', 20)->getLeadId());
        $this->assertSame(20, $statHelper->getStat('shared@test.com')->getLeadId());
        $this->expectException(StatNotFoundException::class);
        $statHelper->getStat('shared@test.com', 30);
    }

    public function testExceptionIsThrownIfEmailAddressIsNotFound(): void
    {
        $this->expectException(StatNotFoundException::class);

        $statHelper = new StatHelper($this->createStub(EmailStatModel::class));

        $statHelper->getStat('nada@nada.com');
    }
}
