<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\Mapping\MappingException;
use Mautic\CoreBundle\Factory\PageHelperFactoryInterface;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\CoreBundle\Tests\Functional\UserEntityTrait;
use Mautic\EmailBundle\Controller\EmailController;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\MergeRecord;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;

final class EmailContactGridTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;
    use UserEntityTrait;

    /**
     * Two tests read the statements of a request, which Symfony collects only in debug mode.
     *
     * @var array<string, mixed>
     */
    protected array $clientOptions = ['debug' => true];

    /**
     * @throws OptimisticLockException
     * @throws ORMException
     * @throws MappingException
     */
    public function testEmailContactsGridWithValidPermissions(): void
    {
        [$email, $contactOne, $contactTwo] = $this->setupData();

        // create users
        $nonAdminUser = $this->createUserWithPermission([
            'user-name'  => 'non-admin',
            'email'      => 'non-admin@mautic-test.com',
            'first-name' => 'non-admin',
            'last-name'  => 'non-admin',
            'role'       => [
                'name'        => 'perm_non_admin',
                'permissions' => [
                    'lead:leads'   => 6,
                    'email:emails' => 6,
                ],
            ],
        ]);

        $this->em->flush();
        $this->em->clear();

        $this->loginOtherUser($nonAdminUser);

        $this->client->request(Request::METHOD_GET, '/s/emails/view/'.$email->getId());
        $this->assertEquals(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $content = $this->client->getResponse()->getContent();

        $this->assertStringContainsString($contactOne->getName(), (string) $content);
        $this->assertStringContainsString($contactTwo->getName(), (string) $content);
    }

    /**
     * @throws OptimisticLockException
     * @throws MappingException
     * @throws ORMException
     */
    public function testEmailContactsGridWithIncompletePermissions(): void
    {
        /** @var Email $email */
        [$email, $contactOne, $contactTwo] = $this->setupData();

        // create users
        $nonAdminUser = $this->createUserWithPermission([
            'user-name'  => 'non-admin',
            'email'      => 'non-admin@mautic-test.com',
            'first-name' => 'non-admin',
            'last-name'  => 'non-admin',
            'role'       => [
                'name'        => 'perm_non_admin',
                'permissions' => [
                    'lead:leads'   => 2,
                    'email:emails' => 6,
                ],
            ],
        ]);

        $email->setCreatedBy($nonAdminUser);
        $this->em->persist($email);

        $this->em->flush();
        $this->em->clear();

        $this->loginOtherUser($nonAdminUser);

        $this->client->request(Request::METHOD_GET, '/s/emails/view/'.$email->getId());
        $this->assertEquals(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $content = $this->client->getResponse()->getContent();

        $this->assertStringContainsString('No Contacts Found', (string) $content, $content);
    }

    /**
     * The total has every send record of a contact, but not the ones of deleted contacts.
     */
    public function testContactsAreCountedWithoutTheContactsTable(): void
    {
        [$email, $contactOne] = $this->setupData();
        $this->createStats($email, $contactOne);
        $this->createStatOfDeletedContact($email);
        $this->em->flush();

        $this->client->enableProfiler();
        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}/contact/1");

        $this->assertResponseIsSuccessful();
        $this->assertTotal(3, $crawler);
        $this->assertCount(1, $this->getContactStatements(), 'Only the contacts of the page are read.');
    }

    /**
     * A plugin can use a table without a foreign key to the contacts. The merge records have none for the merged contact, so one of them still
     * has the ID of a deleted contact.
     */
    public function testDeletedContactsAreNotCountedWithoutAForeignKey(): void
    {
        $contact       = $this->createLead('John', '', 'john@contact.email');
        $mergedContact = $this->createLead('Alex', '', 'alex@contact.email');
        $this->em->flush();
        foreach ([$mergedContact->getId(), $mergedContact->getId() + 1000] as $mergedContactId) {
            $mergeRecord = new MergeRecord();
            $mergeRecord->setContact($contact);
            $mergeRecord->setMergedId($mergedContactId);
            $mergeRecord->setName('Merged contact');
            $mergeRecord->setDateAdded();
            $this->em->persist($mergeRecord);
        }
        $this->em->flush();

        $crawler = $this->requestContactsGrid($contact->getId(), 'contact_merge_records', 'contact_id', 'merged_id');

        $this->assertTotal(1, $crawler);
        $this->assertSame([$mergedContact->getId()], $this->getContactIds($crawler));
    }

    /**
     * A plugin can keep the contact IDs as text. The names of the merge records stand for such a column here.
     */
    public function testNewestContactComesFirstWhenContactIdsAreText(): void
    {
        $contact      = $this->createLead('John', '', 'john@contact.email');
        $olderContact = $this->createLead('Alex', '', 'alex@contact.email');
        $newerContact = $this->createLead('Ada', '', 'ada@contact.email');
        $this->em->flush();
        $contactsTable = $this->em->getClassMetadata(Lead::class)->getTableName();
        $this->connection->update($contactsTable, ['id' => 999999], ['id' => $olderContact->getId()]);
        $this->connection->update($contactsTable, ['id' => 1000000], ['id' => $newerContact->getId()]);
        foreach (['999999', '1000000'] as $contactIdAsText) {
            $mergeRecord = new MergeRecord();
            $mergeRecord->setContact($contact);
            $mergeRecord->setMergedId(0);
            $mergeRecord->setName($contactIdAsText);
            $mergeRecord->setDateAdded();
            $this->em->persist($mergeRecord);
        }
        $this->em->flush();

        $crawler = $this->requestContactsGrid($contact->getId(), 'contact_merge_records', 'contact_id', 'name');

        $this->assertTotal(2, $crawler);
        $this->assertSame([1000000, 999999], $this->getContactIds($crawler));
    }

    public function testNoContactsAreReadWhenTheCountIsZero(): void
    {
        $email = $this->createEmail('Hello');
        $this->createLead('Ada', '', 'ada@contact.email');
        $this->em->flush();

        $this->client->enableProfiler();
        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}/contact/1");

        $this->assertResponseIsSuccessful();
        $this->assertCount(1, $crawler->filter('.alert-warning h4'), 'The page says that there are no contacts.');
        $this->assertCount(0, $crawler->filter('.pagination-wrapper'));
        $this->assertSame([], $this->getContactStatements());
    }

    public function testContactsAreSortedByTheIndexOfTheSendRecords(): void
    {
        [$email, $contactOne, $contactTwo] = $this->setupData();
        $this->em->flush();

        $this->client->enableProfiler();
        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}/contact/1");

        $this->assertResponseIsSuccessful();
        $this->assertSame([$contactTwo->getId(), $contactOne->getId()], $this->getContactIds($crawler), 'The newest contact comes first.');
        $this->assertStringContainsString('ORDER BY entity.lead_id DESC', implode(' ', $this->getContactStatements()));
    }

    /**
     * A plugin can show contacts without a join table. The list then has all contacts, also the ones without the email.
     */
    public function testContactsWithoutJoinTableAreCountedAndSorted(): void
    {
        [$email, $contactOne, $contactTwo] = $this->setupData();
        $contactWithoutEmail               = $this->createLead('Ada', '', 'ada@contact.email');
        $this->em->flush();

        $crawler = $this->requestContactsGrid((int) $email->getId(), '');

        $this->assertTotal(3, $crawler);
        $this->assertSame([$contactWithoutEmail->getId(), $contactTwo->getId(), $contactOne->getId()], $this->getContactIds($crawler), 'The newest contact comes first.');
    }

    public function testSearchCountsOnlyTheContactsItFinds(): void
    {
        [$email, $contactOne, $contactTwo] = $this->setupData();
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}/contact/1?search=John");

        $this->assertResponseIsSuccessful();
        $this->assertTotal(1, $crawler);
        $this->assertStringContainsString($contactOne->getName(), $crawler->text());
        $this->assertStringNotContainsString($contactTwo->getName(), $crawler->text());
    }

    /**
     * Opens the contacts of an email, but with the join table of another controller, as a plugin could show them.
     */
    private function requestContactsGrid(int $entityId, string $joinTable, string $entityColumnName = 'id', ?string $contactColumnName = null): Crawler
    {
        self::getContainer()->get(EventDispatcherInterface::class)->addListener(KernelEvents::CONTROLLER, static function (ControllerEvent $event) use ($joinTable, $entityColumnName, $contactColumnName): void {
            $controller = is_array($event->getController()) ? $event->getController()[0] : null;
            if ($controller instanceof EmailController) {
                $pageHelperFactory = self::getContainer()->get(PageHelperFactoryInterface::class);
                $event->setController(\Closure::bind(
                    fn (Request $request, int $objectId): Response => $this->generateContactsGrid($request, $pageHelperFactory, $objectId, 1, [], 'email', $joinTable, null, $entityColumnName, null, null, $contactColumnName),
                    $controller,
                    $controller
                ));
            }
        });

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$entityId}/contact/1");

        $this->assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * Compares the total below the list, for example "3 items, 1 page in total", without its pages.
     */
    private function assertTotal(int $expectedCount, Crawler $crawler): void
    {
        $this->assertSame(
            self::getContainer()->get(TranslatorInterface::class)->trans('mautic.core.pagination.items', ['%count%' => $expectedCount]),
            strstr($crawler->filter('.pagination-wrapper small')->text(), ',', true)
        );
    }

    /**
     * @return int[] the IDs of the contacts that the page links to, in the order of the page
     */
    private function getContactIds(Crawler $crawler): array
    {
        preg_match_all('#/s/contacts/view/(\d+)#', $crawler->html(), $matches);

        return array_values(array_unique(array_map(intval(...), $matches[1])));
    }

    /**
     * @return string[] the statements of the last request that read the contacts of an email
     */
    private function getContactStatements(): array
    {
        $collector = $this->client->getProfile()->getCollector('db');
        $this->assertInstanceOf(DoctrineDataCollector::class, $collector);
        $join = 'JOIN '.$this->em->getClassMetadata(Stat::class)->getTableName().' entity ';

        return array_values(array_filter(
            array_column($collector->getQueries()['default'], 'sql'),
            fn (string $statement): bool => str_contains($statement, $join)
        ));
    }

    private function createStatOfDeletedContact(Email $email): void
    {
        $emailStat = new Stat();
        $emailStat->setEmail($email);
        $emailStat->setDateSent(new \DateTime());
        $emailStat->setEmailAddress('deleted@contact.email');

        $this->em->persist($emailStat);
    }

    /**
     * @throws ORMException
     */
    private function createStats(Email $email, Lead $contactOne): void
    {
        $emailStat = new Stat();
        $emailStat->setEmail($email);
        $emailStat->setLead($contactOne);
        $emailStat->setDateSent(new \DateTime());
        $emailStat->setEmailAddress($contactOne->getEmail());

        $this->em->persist($emailStat);
    }

    /**
     * @param array<string, mixed> $userDetails
     */
    private function createUserWithPermission(array $userDetails): User
    {
        $role = $this->createRole($userDetails['role']['name']);

        foreach ($userDetails['role']['permissions'] as $permission => $bitwise) {
            $this->createPermission($role, $permission, $bitwise);
        }

        return $this->createUser($userDetails['email'], $userDetails['user-name'], $userDetails['first-name'], $userDetails['last-name'], $role);
    }

    /**
     * @return array<mixed>
     *
     * @throws ORMException
     */
    private function setupData(): array
    {
        /** @var UserRepository $userRepository */
        $userRepository = $this->em->getRepository(User::class);
        $adminUser      = $userRepository->findOneBy(['username' => 'admin']);

        $segment = $this->createSegment('SegmentOne', []);

        $email = $this->createEmail('Hello');
        $email->setEmailType('list');
        $email->addList($segment);
        $email->setCustomHtml('<h1>Email content created by an API test</h1>{custom-token}<br>{signature}');
        $email->setIsPublished(true);

        $this->em->persist($email);

        // Create Contact
        $contactOne = $this->createLead('John', '', 'john@contact.email', $adminUser);
        $contactTwo = $this->createLead('Alex', '', 'alex@contact.email', $adminUser);

        // Create stats
        $this->createStats($email, $contactOne);
        $this->createStats($email, $contactTwo);

        return [$email, $contactOne, $contactTwo];
    }
}
