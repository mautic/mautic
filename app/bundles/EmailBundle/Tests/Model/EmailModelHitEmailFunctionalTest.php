<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Model;

use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Model\EmailModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class EmailModelHitEmailFunctionalTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    protected $useCleanupRollback = false;

    private const TRACKING_HASH = 'hit-email-retry';

    private const STAT_SAVE_ERROR = 'The stat save failed, as on a lock wait timeout.';

    /**
     * A hit whose stat save fails is retried by the queue, and the retry must not count the read a second time.
     */
    public function testRetriedHitCountsTheReadOnce(): void
    {
        $email   = $this->createSentEmail();
        $request = $this->createOpenRequest();

        $statSaveFailure = new class(self::STAT_SAVE_ERROR) {
            public bool $hasFailed = false;

            /**
             * Takes the message of the error thrown on the first stat update.
             */
            public function __construct(private readonly string $errorMessage)
            {
            }

            /**
             * Fails the first update of a stat, as the database does on a lock wait timeout or a deadlock.
             */
            public function preUpdate(PreUpdateEventArgs $args): void
            {
                if ($this->hasFailed || !$args->getObject() instanceof Stat) {
                    return;
                }

                $this->hasFailed = true;

                throw new \RuntimeException($this->errorMessage);
            }
        };
        $this->em->getEventManager()->addEventListener(Events::preUpdate, $statSaveFailure);

        try {
            $this->hitEmailFromTheQueue($request);
        } catch (\RuntimeException $exception) {
            $this->assertSame(self::STAT_SAVE_ERROR, $exception->getMessage());
        }
        $this->assertTrue($statSaveFailure->hasFailed);

        self::getContainer()->get(ManagerRegistry::class)->resetManager();
        $this->hitEmailFromTheQueue($request);

        $this->assertSame(1, $this->fetchReadCount($email));
    }

    /**
     * The first open counts the read, and a later open of the same stat does not count it again.
     */
    public function testFirstOpenCountsTheReadOnce(): void
    {
        $email   = $this->createSentEmail();
        $request = $this->createOpenRequest();

        $this->hitEmailFromTheQueue($request);
        $this->hitEmailFromTheQueue($request);

        $this->assertSame(1, $this->fetchReadCount($email));
    }

    /**
     * The first open of an email with variants also counts the variant read.
     */
    public function testFirstOpenOfAVariantCountsTheVariantRead(): void
    {
        $email   = $this->createSentEmail();
        $variant = $this->createEmail('Hit email retry variant');
        $variant->setVariantParent($email);
        $this->em->flush();
        $this->em->clear();

        $this->hitEmailFromTheQueue($this->createOpenRequest());

        $this->assertSame(1, $this->fetchReadCount($email));
        $this->assertSame(1, $this->fetchVariantReadCount($email));
    }

    /**
     * Creates an email with one unread stat for a contact, sent an hour ago.
     */
    private function createSentEmail(): Email
    {
        $email = $this->createEmail('Hit email retry');
        $lead  = $this->createLead('Reader', '', 'reader@example.com');

        $stat = new Stat();
        $stat->setEmail($email);
        $stat->setLead($lead);
        $stat->setEmailAddress('reader@example.com');
        $stat->setTrackingHash(self::TRACKING_HASH);
        $stat->setDateSent(new \DateTime('-1 hour'));
        $this->em->persist($stat);
        $this->em->flush();

        return $email;
    }

    /**
     * Creates the tracking pixel request of a mail client and makes it the current request.
     */
    private function createOpenRequest(): Request
    {
        $request = new Request([], [], [], [], [], ['HTTP_USER_AGENT' => 'Mozilla/5.0', 'REMOTE_ADDR' => '218.30.65.12']);
        self::getContainer()->get(RequestStack::class)->push($request);

        return $request;
    }

    /**
     * Records the open with the arguments the queued hit handler passes.
     */
    private function hitEmailFromTheQueue(Request $request): void
    {
        self::getContainer()->get(EmailModel::class)->hitEmail(self::TRACKING_HASH, $request, false, false, new \DateTimeImmutable(), true);
    }

    /**
     * Returns the read count stored for the email.
     */
    private function fetchReadCount(Email $email): int
    {
        $table = $this->em->getClassMetadata(Email::class)->getTableName();

        return (int) $this->connection->fetchOne("SELECT read_count FROM {$table} WHERE id = ?", [$email->getId()]);
    }

    /**
     * Returns the variant read count stored for the email.
     */
    private function fetchVariantReadCount(Email $email): int
    {
        $table = $this->em->getClassMetadata(Email::class)->getTableName();

        return (int) $this->connection->fetchOne("SELECT variant_read_count FROM {$table} WHERE id = ?", [$email->getId()]);
    }
}
