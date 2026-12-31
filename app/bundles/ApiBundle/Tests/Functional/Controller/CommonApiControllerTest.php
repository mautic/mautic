<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Security\UserTokenSetter;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CommonApiControllerTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    public function testApiReturnsConflictErrorForLockedEmailEntitySupportingLock(): void
    {
        $email = $this->createEmail('Test Email');

        $this->lockEntityAsAdmin($email);

        $this->createAndAuthenticateApiUser('api_user', 'api@example.com');

        $this->assertInstanceOf(\DateTimeInterface::class, $email->getCheckedOut());
        $this->assertEquals('Admin User', $email->getCheckedOutByUser());

        $this->client->request('PATCH', '/api/emails/'.$email->getId().'/edit', [
            'name' => 'Updated Email',
        ]);
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_CONFLICT, $response->getStatusCode());

        $data  = json_decode($response->getContent(), true);
        $error = $data['errors'][0];

        $this->assertEquals(Response::HTTP_CONFLICT, $error['code']);

        $translator = self::getContainer()->get(TranslatorInterface::class);
        $this->assertInstanceOf(TranslatorInterface::class, $translator);

        /** @var CoreParametersHelper $coreParametersHelper */
        $coreParametersHelper = self::getContainer()->get(CoreParametersHelper::class);
        $this->assertInstanceOf(CoreParametersHelper::class, $coreParametersHelper);
        $dateFormat = $coreParametersHelper->get('date_format_dateonly');
        $timeFormat = $coreParametersHelper->get('date_format_timeonly');

        $expectedMessage = $translator->trans('mautic.api.error.entity.locked', [
            '%name%' => $email->getName(),
            '%user%' => $email->getCheckedOutByUser(),
            '%date%' => $email->getCheckedOut()->format($dateFormat),
            '%time%' => $email->getCheckedOut()->format($timeFormat),
        ]);

        $this->assertEquals($expectedMessage, $error['message']);
    }

    /**
     * @param array<string, int|string> $itemInError
     */
    #[DataProvider('provideItemsInError')]
    public function testBatchEditReturnsAnErrorUnderTheTextKeyOfItsItem(string $method, array $itemInError, int $expectedCode): void
    {
        $firstContact  = $this->createLead('First', 'Contact');
        $secondContact = $this->createLead('Second', 'Contact');
        $this->em->flush();

        $this->client->request($method, '/api/contacts/batch/edit', [
            'first'  => ['id' => $firstContact->getId(), 'lastname' => 'Changed'],
            'second' => ['id' => $secondContact->getId(), 'lastname' => 'Changed'],
            'third'  => $itemInError,
        ]);

        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['first' => Response::HTTP_OK, 'second' => Response::HTTP_OK, 'third' => $expectedCode], $response['statusCodes']);
        $this->assertSame(['third'], array_keys($response['errors']));
        $this->assertSame($expectedCode, $response['errors']['third']['code']);
        $this->assertSame($firstContact->getId(), $response['contacts']['first']['id']);
        $this->assertSame('Changed', $response['contacts']['first']['fields']['all']['lastname']);
        $this->assertSame($secondContact->getId(), $response['contacts']['second']['id']);
        $this->assertSame('Changed', $response['contacts']['second']['fields']['all']['lastname']);
    }

    /**
     * @return iterable<string, array{string, array<string, int|string>, int}>
     */
    public static function provideItemsInError(): iterable
    {
        yield 'PATCH with an unknown ID' => ['PATCH', ['id' => 99999999, 'lastname' => 'Changed'], Response::HTTP_NOT_FOUND];
        yield 'PUT without an ID' => ['PUT', ['lastname' => 'Changed'], Response::HTTP_BAD_REQUEST];
    }

    public function testBatchDeleteReturnsAnErrorUnderTheTextKeyOfItsItem(): void
    {
        $contact = $this->createLead('First', 'Contact');
        $this->em->flush();
        $contactId = $contact->getId();

        $this->client->request('DELETE', "/api/contacts/batch/delete?first[id]={$contactId}&second[lastname]=Contact");

        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(['second'], array_keys($response['errors']));
        $this->assertSame(Response::HTTP_BAD_REQUEST, $response['errors']['second']['code']);
        $this->assertSame(0, $this->em->getRepository($contact::class)->count(['id' => $contactId]));
    }

    public function testBatchDeleteReturnsNoEntityForAnItemInError(): void
    {
        $firstContact  = $this->createLead('First', 'Contact');
        $secondContact = $this->createLead('Second', 'Contact');
        $this->em->flush();
        $firstId  = $firstContact->getId();
        $secondId = $secondContact->getId();

        $this->client->request('DELETE', "/api/contacts/batch/delete?ids={$firstId},{$firstId},{$secondId}");

        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([0 => $firstId, 2 => $secondId], array_map(fn (array $contact): int => $contact['id'], $response['contacts']));
        $this->assertSame([1], array_keys($response['errors']));
        $this->assertSame(Response::HTTP_NOT_FOUND, $response['errors'][1]['code']);
    }

    public function testApiAllowsEditForLockedLeadEntityNotSupportingLock(): void
    {
        $lead = $this->createLead('FirstName', 'LastName', 'nonlock@example.com');

        $this->lockEntityAsAdmin($lead);

        $this->createAndAuthenticateApiUser('api_lead_user', 'api-lead@example.com');

        $this->client->request('PATCH', '/api/contacts/'.$lead->getId().'/edit', [
            'firstname' => 'Updated Firstname',
        ]);
        $response = $this->client->getResponse();

        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);
        $this->assertEquals('Updated Firstname', $data['contact']['fields']['core']['firstname']['normalizedValue']);
    }

    public function testBatchEditFailsForLockedEmailEntity(): void
    {
        $email = $this->createEmail('Test Email');

        $this->lockEntityAsAdmin($email);

        $this->createAndAuthenticateApiUser('api_user_batch', 'api-batch@example.com');

        $payload = [
            [
                'id'   => $email->getId(),
                'name' => 'Updated Email',
            ],
        ];

        $this->client->request(
            'PATCH',
            '/api/emails/batch/edit',
            [],
            [],
            ['CONTENT_TYPE' => 'application/json'],
            json_encode($payload)
        );

        $response = $this->client->getResponse();
        $this->assertEquals(Response::HTTP_OK, $response->getStatusCode());

        $data = json_decode($response->getContent(), true);

        $this->assertArrayHasKey('errors', $data);

        $error = $data['errors'][0];

        $this->assertEquals(Response::HTTP_CONFLICT, $error['code']);

        $translator = self::getContainer()->get(TranslatorInterface::class);
        $this->assertInstanceOf(TranslatorInterface::class, $translator);

        /** @var CoreParametersHelper $coreParametersHelper */
        $coreParametersHelper = self::getContainer()->get(CoreParametersHelper::class);
        $this->assertInstanceOf(CoreParametersHelper::class, $coreParametersHelper);
        $dateFormat = $coreParametersHelper->get('date_format_dateonly');
        $timeFormat = $coreParametersHelper->get('date_format_timeonly');

        $expectedMessage = $translator->trans('mautic.api.error.entity.locked', [
            '%name%' => $email->getName(),
            '%user%' => $email->getCheckedOutByUser(),
            '%date%' => $email->getCheckedOut()->format($dateFormat),
            '%time%' => $email->getCheckedOut()->format($timeFormat),
        ]);

        $this->assertEquals($expectedMessage, $error['message']);
    }

    private function lockEntityAsAdmin(object $entity): void
    {
        $adminUser = $this->em->getRepository(User::class)->find(1);
        $entity->setCheckedOut(new \DateTime())
            ->setCheckedOutBy($adminUser);

        $this->em->flush();
    }

    private function createAndAuthenticateApiUser(string $username, string $email): void
    {
        $role = $this->em->getRepository(Role::class)->find(1);
        $this->assertInstanceOf(Role::class, $role);

        $user = (new User())
            ->setFirstName('API')
            ->setLastName('User')
            ->setEmail($email)
            ->setUsername($username)
            ->setPassword('password')
            ->setRole($role);

        $this->em->persist($user);
        $this->em->flush();

        self::getContainer()->get(UserTokenSetter::class)->setUser($user->getId());
    }
}
