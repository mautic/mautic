<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\Events;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\Submission;

final class ConcurrentSubmissionsFunctionalTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    /**
     * The other submission is saved on a second connection, after the first one is inserted and before it is committed.
     * It must not have to wait: two submissions that wait for each other end in a deadlock, and one of them is lost.
     */
    public function testAnotherSubmissionOfTheFormIsSavedBeforeTheFirstOneIsCommitted(): void
    {
        $form            = $this->createForm();
        $submissionTable = $this->em->getClassMetadata(Submission::class)->getTableName();
        $otherConnection = DriverManager::getConnection($this->connection->getParams());
        $otherConnection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $otherVisitor = new class($otherConnection, $submissionTable, (int) $form->getId()) {
            public function __construct(
                private readonly Connection $connection,
                private readonly string $submissionTable,
                private readonly int $formId,
            ) {
            }

            public function postPersist(): void
            {
                $this->connection->insert($this->submissionTable, [
                    'form_id'        => $this->formId,
                    'date_submitted' => '2026-01-01 00:00:00',
                    'referer'        => 'https://example.com/other',
                ]);
            }
        };

        $submission = new Submission();
        $submission->setForm($form);
        $submission->setDateSubmitted(new \DateTime());
        $submission->setReferer('https://example.com/first');

        $this->em->getEventManager()->addEventListener(Events::postPersist, $otherVisitor);

        try {
            $this->em->persist($submission);
            $this->em->flush();
        } finally {
            $this->em->getEventManager()->removeEventListener(Events::postPersist, $otherVisitor);
            $otherConnection->close();
        }

        $this->assertSame(2, $this->em->getRepository(Submission::class)->count(['form' => $form]));

        $this->em->refresh($form);
        $this->assertSame(1, $form->getSubmissionCount(), 'The submission saved through Doctrine is counted.');
    }

    private function createForm(): Form
    {
        $form = new Form();
        $form->setName('Concurrent submissions');
        $form->setAlias('concurrentsub');
        $this->em->persist($form);
        $this->em->flush();

        return $form;
    }
}
