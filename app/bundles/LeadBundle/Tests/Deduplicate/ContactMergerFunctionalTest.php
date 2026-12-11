<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Deduplicate;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Deduplicate\ContactMerger;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CompanyLeadRepository;
use Mautic\LeadBundle\Entity\DoNotContact;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\DoNotContact as DoNotContactModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\StageBundle\Entity\Stage;
use PHPUnit\Framework\Attributes\DataProvider;

final class ContactMergerFunctionalTest extends MauticMysqlTestCase
{
    public function testMergedContactFound(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);
        $this->assertInstanceOf(LeadModel::class, $model);

        /** @var ContactMerger $merger */
        $merger = self::getContainer()->get(ContactMerger::class);
        $this->assertInstanceOf(ContactMerger::class, $merger);

        $bob = new Lead();
        $bob->setFirstname('Bob')
            ->setLastname('Smith')
            ->setEmail('bob.smith@test.com');
        $model->saveEntity($bob);
        $bobId = $bob->getId();

        $jane = new Lead();
        $jane->setFirstname('Jane')
            ->setLastname('Smith')
            ->setEmail('jane.smith@test.com');
        $model->saveEntity($jane);
        $janeId = $jane->getId();

        $merger->merge($jane, $bob);

        // Bob should have been merged into Jane
        $jane = $model->getEntity($janeId);
        $this->assertInstanceOf(Lead::class, $jane);
        $this->assertSame($janeId, $jane->getId());

        // If Bob is queried, Jane should be returned
        $jane = $model->getEntity($bobId);
        $this->assertInstanceOf(Lead::class, $jane);
        $this->assertSame($janeId, $jane->getId());

        // Merge Jane into a third contact
        $joey = new Lead();
        $joey->setFirstname('Joey')
            ->setLastname('Smith')
            ->setEmail('joey.smith@test.com');
        $model->saveEntity($joey);
        $joeyId = $joey->getId();

        $merger->merge($joey, $jane);

        // Query for Bob which should now return Joey
        $joey = $model->getEntity($bobId);
        $this->assertInstanceOf(Lead::class, $joey);
        $this->assertSame($joeyId, $joey->getId());

        // If Joey is deleted, querying for Bob or Jane should result in null
        $model->deleteEntity($joey);
        $bob = $model->getEntity($bobId);
        $this->assertNotInstanceOf(Lead::class, $bob);
        $jane = $model->getEntity($janeId);
        $this->assertNotInstanceOf(Lead::class, $jane);
    }

    public function testMergedContactInheritsLoserStage(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);
        $this->assertInstanceOf(LeadModel::class, $model);

        /** @var ContactMerger $merger */
        $merger = self::getContainer()->get(ContactMerger::class);
        $this->assertInstanceOf(ContactMerger::class, $merger);

        $stage = new Stage();
        $stage->setName('Inherited stage');
        $this->em->persist($stage);
        $this->em->flush();

        $winner = new Lead();
        $winner->setEmail('stage-merge-winner@example.com');
        $model->saveEntity($winner);

        $loser = new Lead();
        $loser->setEmail('stage-merge-loser@example.com');
        $loser->setStage($stage);
        $model->saveEntity($loser);

        $stageId  = $stage->getId();
        $winnerId = $winner->getId();
        $loserId  = $loser->getId();

        $merger->merge($winner, $loser);
        $this->em->clear();

        $savedWinner = $this->em->find(Lead::class, $winnerId);
        $this->assertInstanceOf(Lead::class, $savedWinner);
        $savedWinnerStage = $savedWinner->getStage();
        $this->assertInstanceOf(Stage::class, $savedWinnerStage);
        $this->assertSame($stageId, $savedWinnerStage->getId());
        $this->assertNotInstanceOf(Lead::class, $this->em->find(Lead::class, $loserId));
    }

    public function testMergedContactKeepsAuditHistoryAndDoNotContact(): void
    {
        $winner = new Lead();
        $winner->setEmail('merge-winner@example.com');
        $loser = new Lead();
        $loser->setEmail('merge-loser@example.com');

        $dnc = (new DoNotContact())
            ->setLead($loser)
            ->setChannel('email')
            ->setReason(DoNotContact::UNSUBSCRIBED)
            ->setDateAdded(new \DateTime());
        $loser->addDoNotContactEntry($dnc);

        $this->em->persist($winner);
        $this->em->persist($loser);
        $this->em->flush();

        $winnerId = $winner->getId();
        $loserId  = $loser->getId();
        $dncId    = $dnc->getId();

        /** @var AuditLogModel $auditLogModel */
        $auditLogModel = self::getContainer()->get(AuditLogModel::class);
        $editDetails   = ['firstname' => ['Before', 'After']];
        $auditLogModel->writeToLog([
            'bundle'   => 'lead',
            'object'   => 'lead',
            'objectId' => $loserId,
            'action'   => 'update',
            'details'  => $editDetails,
        ]);

        /** @var ContactMerger $merger */
        $merger = self::getContainer()->get(ContactMerger::class);
        $merger->merge($winner, $loser);
        $this->assertSame($dnc, $winner->getDoNotContact()->first());
        $this->em->clear();

        $savedWinner = $this->em->find(Lead::class, $winnerId);
        $this->assertInstanceOf(Lead::class, $savedWinner);
        $this->assertNotInstanceOf(Lead::class, $this->em->find(Lead::class, $loserId));

        $auditLogs = $auditLogModel->getRepository()->getAuditLogs($savedWinner);
        $entries   = array_map(static fn (array $log): array => [$log['action'], $log['details']], $auditLogs);
        $this->assertContains(['update', $editDetails], $entries);
        $this->assertContains(['merge', ['merged_into' => $winnerId]], $entries);

        $savedDnc = $this->em->find(DoNotContact::class, $dncId);
        $this->assertInstanceOf(DoNotContact::class, $savedDnc);
        $this->assertSame($savedWinner, $savedDnc->getLead());
        $this->assertSame('email', $savedDnc->getChannel());
        $this->assertSame(DoNotContact::UNSUBSCRIBED, $savedDnc->getReason());
    }

    #[DataProvider('dncMergeCases')]
    public function testMergedContactCanClearDoNotContact(int $winnerReason, int $loserReason, string $winnerDncDate, string $loserDncDate, bool $keepWinnerDnc): void
    {
        $email  = 'merged-unsubscribe@example.com';
        $winner = (new Lead())->setEmail($email);
        $loser  = (new Lead())->setEmail($email);

        /** @var DoNotContactModel $dncModel */
        $dncModel       = self::getContainer()->get(DoNotContactModel::class);
        $winnerEmailDnc = $dncModel->createDncRecord($winner, ['email' => 10], $winnerReason)
            ->setDateAdded(new \DateTime($winnerDncDate));
        $loserEmailDnc = $dncModel->createDncRecord($loser, ['email' => 20], $loserReason)
            ->setDateAdded(new \DateTime($loserDncDate));
        $winnerSmsDnc = $dncModel->createDncRecord($winner, 'sms', $winnerReason)
            ->setDateAdded(new \DateTime($winnerDncDate));
        $loserSmsDnc = $dncModel->createDncRecord($loser, 'sms', $loserReason)
            ->setDateAdded(new \DateTime($loserDncDate));

        $this->em->persist($winner);
        $this->em->persist($loser);
        // Cover older duplicates already stored on the contacts.
        $this->em->persist((clone $winnerSmsDnc)->setDateAdded(new \DateTime('2025-12-31')));
        $this->em->persist((clone $loserSmsDnc)->setDateAdded(new \DateTime('2025-12-31')));
        $this->em->flush();
        $expectedEmailDncId = $keepWinnerDnc ? $winnerEmailDnc->getId() : $loserEmailDnc->getId();
        $expectedSmsDncId   = $keepWinnerDnc ? $winnerSmsDnc->getId() : $loserSmsDnc->getId();

        /** @var ContactMerger $merger */
        $merger = self::getContainer()->get(ContactMerger::class);
        $merger->merge($winner, $loser);
        $this->em->clear();

        $repository        = $this->em->getRepository(DoNotContact::class);
        $emailCriteria     = ['lead' => $winner->getId(), 'channel' => 'email'];
        $mergedEmailDncIds = array_map(static fn (DoNotContact $dnc): int => $dnc->getId(), $repository->findBy($emailCriteria));

        /** @var EmailModel $emailModel */
        $emailModel = self::getContainer()->get(EmailModel::class);
        $emailModel->removeDoNotContact($email);

        $this->assertCount(0, $repository->findBy($emailCriteria));
        $this->assertSame([$expectedEmailDncId], $mergedEmailDncIds);

        $smsDnc = $repository->findBy(['lead' => $winner->getId(), 'channel' => 'sms']);
        $this->assertSame(
            [$expectedSmsDncId],
            array_map(static fn (DoNotContact $dnc): int => $dnc->getId(), $smsDnc)
        );

        $savedWinner = $this->em->find(Lead::class, $winner->getId());
        $this->assertInstanceOf(Lead::class, $savedWinner);
        $this->assertTrue($dncModel->removeDncForContact($savedWinner, 'sms'));
        $this->assertSame(DoNotContact::IS_CONTACTABLE, $dncModel->isContactable($savedWinner, 'sms'));
    }

    /**
     * @return iterable<string, array{int, int, string, string, bool}>
     */
    public static function dncMergeCases(): iterable
    {
        yield 'older unsubscribe on winning contact' => [DoNotContact::UNSUBSCRIBED, DoNotContact::BOUNCED, '2026-01-01', '2026-01-02', true];
        yield 'older unsubscribe on losing contact' => [DoNotContact::MANUAL, DoNotContact::UNSUBSCRIBED, '2026-01-03', '2026-01-02', false];
        yield 'newer unsubscribe' => [DoNotContact::UNSUBSCRIBED, DoNotContact::UNSUBSCRIBED, '2026-01-01', '2026-01-02', false];
        yield 'unsubscribe at the same time' => [DoNotContact::UNSUBSCRIBED, DoNotContact::UNSUBSCRIBED, '2026-01-02', '2026-01-02', true];
        yield 'newer manual block' => [DoNotContact::MANUAL, DoNotContact::BOUNCED, '2026-01-03', '2026-01-02', true];
        yield 'newer bounce' => [DoNotContact::MANUAL, DoNotContact::BOUNCED, '2026-01-01', '2026-01-02', false];
    }

    public function testMergedContactsPointsAreAccurate(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);
        $this->assertInstanceOf(LeadModel::class, $model);

        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->assertInstanceOf(EntityManager::class, $em);

        /** @var ContactMerger $merger */
        $merger = self::getContainer()->get(ContactMerger::class);
        $this->assertInstanceOf(ContactMerger::class, $merger);

        // Startout Jane with 50 points
        $jane = new Lead();
        $jane->setFirstname('Jane')
            ->setLastname('Smith')
            ->setEmail('jane.smith@test.com')
            ->setPoints(50);

        $model->saveEntity($jane);

        $em->detach($jane);
        $jane = $model->getEntity($jane->getId());
        $this->assertInstanceOf(Lead::class, $jane);
        $this->assertEquals(50, $jane->getPoints());
        $janeId = $jane->getId();

        // Jane is currently a visitor on a different device with 3 points
        $visitor = new Lead();
        $visitor->setPoints(3);
        $model->saveEntity($visitor);
        $em->detach($visitor);
        $visitor = $model->getEntity($visitor->getId());
        $this->assertInstanceOf(Lead::class, $visitor);
        $this->assertEquals(3, $visitor->getPoints());

        // Jane submits a form or something that identifies her so the visitor should be merged into Jane giving her 53 points
        $jane = $model->getEntity($janeId);
        $this->assertInstanceOf(Lead::class, $jane);
        // Jane should start out with 50 points
        $this->assertEquals(50, $jane->getPoints());
        // Jane should come out of the merge as Jane
        $jane = $merger->merge($jane, $visitor);
        $this->assertSame($janeId, $jane->getId());
        // Jane should now have 53 points
        $this->assertEquals(53, $jane->getPoints());
        $em->detach($jane);
        $em->detach($visitor);
        // Jane should still have 53 points
        $jane = $model->getEntity($janeId);
        $this->assertInstanceOf(Lead::class, $jane);
        $this->assertEquals(53, $jane->getPoints());

        // Jane is on another device again and gets 3 points
        $visitor2 = new Lead();
        $visitor2->setPoints(3);
        $model->saveEntity($visitor2);
        $em->detach($visitor2);
        $visitor2 = $model->getEntity($visitor2->getId());
        $this->assertInstanceOf(Lead::class, $visitor2);
        $this->assertEquals(3, $visitor2->getPoints());

        // Jane again identifies herself, gets merged into the new visitor and so should now have a total of 56 points
        $jane = $model->getEntity($janeId);
        $this->assertInstanceOf(Lead::class, $jane);
        $jane = $merger->merge($jane, $visitor2);
        $this->assertSame($janeId, $jane->getId());
        $em->detach($jane);
        $em->detach($visitor2);
        $jane = $model->getEntity($jane->getId());
        $this->assertInstanceOf(Lead::class, $jane);

        $this->assertEquals(56, $jane->getPoints());
    }

    public function testMergedContactKeepsCompanyAssociations(): void
    {
        /** @var LeadModel $model */
        $model = self::getContainer()->get(LeadModel::class);
        $this->assertInstanceOf(LeadModel::class, $model);

        /** @var CompanyModel $companyModel */
        $companyModel = self::getContainer()->get(CompanyModel::class);
        $this->assertInstanceOf(CompanyModel::class, $companyModel);

        /** @var ContactMerger $merger */
        $merger = self::getContainer()->get(ContactMerger::class);
        $this->assertInstanceOf(ContactMerger::class, $merger);

        /** @var CompanyLeadRepository $companyLeadRepository */
        $companyLeadRepository = self::getContainer()->get(CompanyLeadRepository::class);
        $this->assertInstanceOf(CompanyLeadRepository::class, $companyLeadRepository);

        // Jane is a known contact associated with a primary company
        $jane = new Lead();
        $jane->setFirstname('Jane')
            ->setLastname('Smith')
            ->setEmail('jane.smith@test.com');
        $model->saveEntity($jane);

        $company = new Company();
        $company->setName('Acme Corp');
        $companyModel->saveEntity($company);
        $companyModel->addLeadToCompany($company, $jane);

        $janeCompanies = $companyLeadRepository->getCompaniesByLeadId($jane->getId());
        $this->assertCount(1, $janeCompanies);
        $this->assertEquals(1, $janeCompanies[0]['is_primary']);

        // Jane visits in a new session; the anonymous visitor wins the merge
        $visitor = new Lead();
        $model->saveEntity($visitor);

        $winner = $merger->merge($visitor, $jane);

        // The winner must keep Jane's company association including the primary flag
        $winnerCompanies = $companyLeadRepository->getCompaniesByLeadId($winner->getId());
        $this->assertCount(1, $winnerCompanies);
        $this->assertEquals($company->getId(), $winnerCompanies[0]['company_id']);
        $this->assertEquals(1, $winnerCompanies[0]['is_primary']);
    }
}
