<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Command\ContactScheduledExportCommand;
use Mautic\LeadBundle\Entity\ContactExportScheduler;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Model\RoleModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class ScheduledContactExportOwnershipTest extends MauticMysqlTestCase
{
    private string $exportDirectory;

    protected function setUp(): void
    {
        $this->exportDirectory                              = sys_get_temp_dir().'/mautic-contact-export-'.bin2hex(random_bytes(8));
        $this->configParams['contact_export_dir']           = $this->exportDirectory;
        $this->configParams['contact_export_in_background'] = true;
        $this->configParams['contact_export_notify_admins']  = false;
        (new Filesystem())->mkdir($this->exportDirectory);

        parent::setUp();
    }

    protected function beforeTearDown(): void
    {
        (new Filesystem())->remove($this->exportDirectory);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function queuedFilterProvider(): iterable
    {
        yield 'newly queued export' => [false];
        yield 'legacy queued export' => [true];
    }

    #[DataProvider('queuedFilterProvider')]
    public function testScheduledExportIncludesOnlyTheRequestersContacts(bool $legacy): void
    {
        $requester  = $this->createRequester();
        $otherOwner = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin']);
        $this->assertInstanceOf(User::class, $otherOwner);

        $this->createContact('requesters-contact@example.com', $requester);
        $this->createContact('other-owners-contact@example.com', $otherOwner);
        $this->createContact('unowned-contact@example.com', null);
        $this->em->flush();

        $this->loginUser($requester);
        $this->client->request(Request::METHOD_GET, '/s/contacts/batchExport?filetype=csv');
        self::assertResponseIsSuccessful();

        $export = $this->em->getRepository(ContactExportScheduler::class)->findOneBy(['user' => $requester]);
        $this->assertInstanceOf(ContactExportScheduler::class, $export);
        $exportId = $export->getId();
        $this->assertNotNull($exportId);

        if ($legacy) {
            $data                    = $export->getData();
            $data['filter']['force'] = [['column' => 'l.owner', 'expr' => 'eq']];
            $export->setData($data);
            $this->em->flush();
        }

        $this->em->clear();
        self::getContainer()->get(TokenStorageInterface::class)->setToken(null);

        $command = $this->testSymfonyCommand(ContactScheduledExportCommand::COMMAND_NAME, ['--ids' => (string) $exportId]);
        $command->assertCommandIsSuccessful();
        $this->assertStringContainsString('Contact export email(s) sent: 1', $command->getDisplay());
        $this->assertSame(0, $this->em->getRepository(ContactExportScheduler::class)->count(['id' => $exportId]));

        $archives = glob($this->exportDirectory.'/*.zip');
        $this->assertIsArray($archives);
        $this->assertCount(1, $archives);
        $archive = new \ZipArchive();
        $this->assertTrue($archive->open($archives[0]));
        $csv = $archive->getFromName('contacts_export.csv');
        $archive->close();

        $this->assertIsString($csv);
        $this->assertStringContainsString('requesters-contact@example.com', $csv);
        $this->assertStringNotContainsString('other-owners-contact@example.com', $csv);
        $this->assertStringNotContainsString('unowned-contact@example.com', $csv);
    }

    private function createRequester(): User
    {
        $role = new Role();
        $role->setName('Export own contacts');

        self::getContainer()->get(RoleModel::class)->setRolePermissions(
            $role,
            ['lead:leads' => ['viewown'], 'lead:export' => ['enable']]
        );

        $user = new User();
        $user->setFirstName('Export');
        $user->setLastName('Requester');
        $user->setUsername('export-requester');
        $user->setEmail('export-requester@example.com');
        $user->setRole($role);
        $user->setPassword('unused');

        $this->em->persist($role);
        $this->em->persist($user);

        return $user;
    }

    private function createContact(string $email, ?User $owner): void
    {
        $contact = new Lead();
        $contact->setEmail($email);
        $contact->setOwner($owner);
        $contact->setDateIdentified(new \DateTime());

        $this->em->persist($contact);
    }
}
