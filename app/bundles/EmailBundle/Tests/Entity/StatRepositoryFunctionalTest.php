<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Entity;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatRepository;

final class StatRepositoryFunctionalTest extends MauticMysqlTestCase
{
    private StatRepository $statRepository;

    protected function setUp(): void
    {
        parent::setUp();

        /** @var StatRepository $repository */
        $repository           = $this->em->getRepository(Stat::class);
        $this->statRepository = $repository;
    }

    /**
     * Test window from 2026-01-01 00:00 to 2026-01-02 00:00 UTC. A has 10 emails sent in the window:
     * 2 opened in the window, 6 opened after it, 2 not opened. B has 10 sent and 3 opened in the window.
     * The emails opened late still count as sent, so A has 2 of 10 (20%) and B 3 of 10 (30%).
     * C has no emails sent.
     */
    public function testGetOpenedRatesKeepsEmailsOpenedAfterTheEndDateAsSent(): void
    {
        [$emailA, $emailB, $emailC] = $this->createAbTestStats();

        $rates = $this->statRepository->getOpenedRates(
            [(int) $emailA->getId(), (int) $emailB->getId(), (int) $emailC->getId()],
            new \DateTime('2026-01-01 00:00:00', new \DateTimeZone('UTC')),
            new \DateTime('2026-01-02 00:00:00', new \DateTimeZone('UTC'))
        );

        $this->assertSame(['totalCount' => 10, 'readCount' => 2, 'readRate' => 20.0], $rates[$emailA->getId()]);
        $this->assertSame(['totalCount' => 10, 'readCount' => 3, 'readRate' => 30.0], $rates[$emailB->getId()]);
        $this->assertSame(['totalCount' => 0, 'readCount' => 0, 'readRate' => 0], $rates[$emailC->getId()]);
    }

    /**
     * Without an end date, every email sent since the start date counts, with every open:
     * A has 11 sent (one after the test window) and 9 opened, B has 10 sent and 3 opened.
     */
    public function testGetOpenedRatesWithoutEndDateCountsAllOpens(): void
    {
        [$emailA, $emailB, $emailC] = $this->createAbTestStats();

        $rates = $this->statRepository->getOpenedRates(
            [(int) $emailA->getId(), (int) $emailB->getId(), (int) $emailC->getId()],
            new \DateTime('2026-01-01 00:00:00', new \DateTimeZone('UTC'))
        );

        $this->assertSame(['totalCount' => 11, 'readCount' => 9, 'readRate' => 81.82], $rates[$emailA->getId()]);
        $this->assertSame(['totalCount' => 10, 'readCount' => 3, 'readRate' => 30.0], $rates[$emailB->getId()]);
        $this->assertSame(['totalCount' => 0, 'readCount' => 0, 'readRate' => 0], $rates[$emailC->getId()]);
    }

    /**
     * @return array{Email, Email, Email}
     */
    private function createAbTestStats(): array
    {
        $emailA = $this->createEmail('Variant A', 'Subject A');
        $emailB = $this->createEmail('Variant B', 'Subject B');
        $emailC = $this->createEmail('Variant C', 'Subject C');

        $this->createReadStats($emailA, 2, '2026-01-01 10:00:00', '2026-01-01 12:00:00');
        $this->createReadStats($emailA, 6, '2026-01-01 10:00:00', '2026-01-03 09:00:00');
        $this->createReadStats($emailA, 2, '2026-01-01 10:00:00', null);
        // Sent before the start and after the end of the test window
        $this->createReadStats($emailA, 1, '2025-12-31 20:00:00', '2026-01-01 01:00:00');
        $this->createReadStats($emailA, 1, '2026-01-02 06:00:00', '2026-01-02 07:00:00');

        $this->createReadStats($emailB, 3, '2026-01-01 10:00:00', '2026-01-01 15:00:00');
        $this->createReadStats($emailB, 7, '2026-01-01 10:00:00', null);

        $this->em->flush();

        return [$emailA, $emailB, $emailC];
    }

    private function createReadStats(Email $email, int $count, string $dateSent, ?string $dateRead): void
    {
        for ($i = 0; $i < $count; ++$i) {
            $stat = new Stat();
            $stat->setEmail($email);
            $stat->setEmailAddress('contact'.$i.'@example.test');
            $stat->setDateSent(new \DateTime($dateSent, new \DateTimeZone('UTC')));
            if (null !== $dateRead) {
                $stat->setIsRead(true);
                $stat->setDateRead(new \DateTime($dateRead, new \DateTimeZone('UTC')));
            }
            $this->em->persist($stat);
        }
    }

    public function testGetEmailSentLastDateIncludesVariantParentStats(): void
    {
        $parentEmail = $this->createEmail('Parent email', 'Parent subject');
        $childEmail  = $this->createEmail('Child email', 'Child subject');
        $childEmail->setVariantParent($parentEmail);

        $this->createStat($parentEmail, '2026-03-10 09:00:00');
        $this->createStat($childEmail, '2026-03-20 09:00:00');
        $this->em->flush();

        $this->assertSame('2026-03-20 09:00:00', $this->statRepository->getEmailSentLastDate((int) $parentEmail->getId()));
    }

    public function testGetEmailSentLastDateReturnsNullWithoutStats(): void
    {
        $email = $this->createEmail('No stats email', 'No stats subject');
        $this->em->flush();

        $this->assertNull($this->statRepository->getEmailSentLastDate((int) $email->getId()));
    }

    private function createEmail(string $name, string $subject): Email
    {
        $email = new Email();
        $email->setName($name);
        $email->setSubject($subject);
        $email->setEmailType('list');
        $this->em->persist($email);

        return $email;
    }

    private function createStat(Email $email, string $dateSent): void
    {
        $stat = new Stat();
        $stat->setEmail($email);
        $stat->setEmailAddress('contact@example.test');
        $stat->setDateSent(new \DateTime($dateSent, new \DateTimeZone('UTC')));
        $this->em->persist($stat);
    }
}
