<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Tests\Functional;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\ORM\Events;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\Entity\SubmissionRepository;
use Mautic\FormBundle\Model\FormModel;

final class ConcurrentSubmissionsFunctionalTest extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    /**
     * Two submissions that are both inserted before either one changes the count of their form wait for each other in a
     * deadlock, and one of them is lost. So the first one must keep the second one waiting before it is inserted itself.
     */
    public function testAnotherSubmissionOfTheFormWaitsUntilTheFirstOneIsSaved(): void
    {
        $form            = $this->createForm();
        $submissionTable = $this->em->getClassMetadata(Submission::class)->getTableName();
        $otherConnection = DriverManager::getConnection($this->connection->getParams());
        $otherConnection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');

        $otherVisitor = new class($otherConnection, $submissionTable, (int) $form->getId()) {
            public bool $isWaiting = false;

            public function __construct(
                private readonly Connection $connection,
                private readonly string $submissionTable,
                private readonly int $formId,
            ) {
            }

            public function onFlush(): void
            {
                try {
                    $this->submit();
                } catch (LockWaitTimeoutException) {
                    $this->isWaiting = true;
                }
            }

            public function submit(): void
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

        $this->em->getEventManager()->addEventListener(Events::onFlush, $otherVisitor);

        try {
            self::getContainer()->get(SubmissionRepository::class)->saveEntity($submission);
        } finally {
            $this->em->getEventManager()->removeEventListener(Events::onFlush, $otherVisitor);
        }

        $this->assertTrue($otherVisitor->isWaiting, 'The other submission waits before the first one is inserted.');

        $otherVisitor->submit();
        $otherConnection->close();
        $this->assertSame(2, $this->em->getRepository(Submission::class)->count(['form' => $form]));

        $this->em->refresh($form);
        $this->assertSame(1, $form->getSubmissionCount(), 'The submission saved through Doctrine is counted.');
    }

    private function createForm(): Form
    {
        $form = new Form();
        $form->setName('Concurrent submissions');
        $form->setAlias('concurrentsub');
        self::getContainer()->get(FormModel::class)->saveEntity($form);

        return $form;
    }
}
