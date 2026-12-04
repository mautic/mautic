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

    /**
     * An unread stat is marked read, with the read time stored in UTC.
     */
    public function testMarkReadIfUnreadMarksAnUnreadStat(): void
    {
        $stat = $this->createStat($this->createEmail('Unread email', 'Unread subject'), '2026-03-20 08:00:00');
        $this->em->flush();

        $this->assertTrue($this->statRepository->markReadIfUnread((string) $stat->getId(), new \DateTimeImmutable('2026-03-20 10:00:00', new \DateTimeZone('Europe/Paris'))));
        $this->assertSame(['is_read' => 1, 'date_read' => '2026-03-20 09:00:00'], $this->fetchReadColumns($stat));
    }

    /**
     * A stat that is read already keeps its read time, and the call says it did not mark it.
     */
    public function testMarkReadIfUnreadLeavesAReadStatAsItIs(): void
    {
        $stat = $this->createStat($this->createEmail('Read email', 'Read subject'), '2026-03-20 08:00:00');
        $this->em->flush();
        $this->statRepository->markReadIfUnread((string) $stat->getId(), new \DateTimeImmutable('2026-03-20 09:00:00', new \DateTimeZone('UTC')));

        $this->assertFalse($this->statRepository->markReadIfUnread((string) $stat->getId(), new \DateTimeImmutable('2026-03-20 11:00:00', new \DateTimeZone('UTC'))));
        $this->assertSame(['is_read' => 1, 'date_read' => '2026-03-20 09:00:00'], $this->fetchReadColumns($stat));
    }

    /**
     * Returns the stored read flag and read time of the stat.
     *
     * @return array{is_read: int, date_read: string|null}
     */
    private function fetchReadColumns(Stat $stat): array
    {
        $table = $this->em->getClassMetadata(Stat::class)->getTableName();
        $row   = $this->connection->fetchAssociative("SELECT is_read, date_read FROM {$table} WHERE id = ?", [$stat->getId()]);
        $this->assertIsArray($row);

        return ['is_read' => (int) $row['is_read'], 'date_read' => $row['date_read']];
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

    private function createStat(Email $email, string $dateSent): Stat
    {
        $stat = new Stat();
        $stat->setEmail($email);
        $stat->setEmailAddress('contact@example.test');
        $stat->setDateSent(new \DateTime($dateSent, new \DateTimeZone('UTC')));
        $this->em->persist($stat);

        return $stat;
    }
}
