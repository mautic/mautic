<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\Functional;

use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\Persistence\Mapping\MappingException;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\CoreBundle\Tests\Functional\UserEntityTrait;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Symfony\Bridge\Doctrine\DataCollector\DoctrineDataCollector;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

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
        $this->assertStringContainsString('3 items', $crawler->filter('.pagination-wrapper')->text());
        $this->assertCount(1, $this->getContactStatements(), 'Only the contacts of the page are read.');
    }

    public function testContactsAreSortedByTheIndexOfTheSendRecords(): void
    {
        [$email, $contactOne, $contactTwo] = $this->setupData();
        $this->em->flush();

        $this->client->enableProfiler();
        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}/contact/1");

        $this->assertResponseIsSuccessful();
        $content = $crawler->html();
        $this->assertLessThan(
            strpos($content, "/s/contacts/view/{$contactOne->getId()}"),
            strpos($content, "/s/contacts/view/{$contactTwo->getId()}"),
            'The newest contact comes first.'
        );
        $this->assertStringContainsString('ORDER BY entity.lead_id DESC', implode(' ', $this->getContactStatements()));
    }

    public function testSearchCountsOnlyTheContactsItFinds(): void
    {
        [$email, $contactOne, $contactTwo] = $this->setupData();
        $this->em->flush();

        $crawler = $this->client->request(Request::METHOD_GET, "/s/emails/view/{$email->getId()}/contact/1?search=John");

        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('1 item', $crawler->filter('.pagination-wrapper')->text());
        $this->assertStringContainsString($contactOne->getName(), $crawler->text());
        $this->assertStringNotContainsString($contactTwo->getName(), $crawler->text());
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
