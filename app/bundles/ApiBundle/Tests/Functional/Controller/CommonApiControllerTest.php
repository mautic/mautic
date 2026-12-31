<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\Controller;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\StageBundle\Entity\Stage;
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

    #[DataProvider('provideEditMethods')]
    public function testBatchEditRejectsAnItemWithoutAnIdAndKeepsTheOthersInPlace(string $method): void
    {
        $firstStage  = $this->createStage('First', 1);
        $secondStage = $this->createStage('Second', 2);

        $this->client->request($method, '/api/stages/batch/edit', [
            ['name' => 'Without ID', 'weight' => 3, 'description' => 'For no stage'],
            ['id' => $firstStage->getId(), 'name' => 'First', 'weight' => 1, 'description' => 'For the first stage'],
            ['id' => $secondStage->getId(), 'name' => 'Second', 'weight' => 2, 'description' => 'For the second stage'],
        ]);

        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([Response::HTTP_BAD_REQUEST, Response::HTTP_OK, Response::HTTP_OK], $response['statusCodes']);
        $this->assertSame('mautic.api.call.id_missing', $response['errors'][0]['message']);
        $this->assertSame($firstStage->getId(), $response['stages'][1]['id']);
        $this->assertSame($secondStage->getId(), $response['stages'][2]['id']);
        $this->assertSame(['First' => 'For the first stage', 'Second' => 'For the second stage'], $this->getStageDescriptions());
    }

    /**
     * @return iterable<string, string[]>
     */
    public static function provideEditMethods(): iterable
    {
        yield 'PATCH' => ['PATCH'];
        yield 'PUT' => ['PUT'];
    }

    public function testBatchEditSavesTheOthersWhenAnIdDoesNotExist(): void
    {
        $firstStage  = $this->createStage('First', 1);
        $secondStage = $this->createStage('Second', 2);

        $this->client->request('PATCH', '/api/stages/batch/edit', [
            ['id' => $firstStage->getId(), 'description' => 'For the first stage'],
            ['id' => $secondStage->getId() + 1, 'description' => 'For no stage'],
            ['id' => $secondStage->getId(), 'description' => 'For the second stage'],
        ]);

        self::assertResponseIsSuccessful();
        $response = json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame([Response::HTTP_OK, Response::HTTP_NOT_FOUND, Response::HTTP_OK], $response['statusCodes']);
        $this->assertSame(['First' => 'For the first stage', 'Second' => 'For the second stage'], $this->getStageDescriptions());
    }

    public function testBatchDeleteRemovesTheOthersWhenAnIdDoesNotExist(): void
    {
        $firstStage  = $this->createStage('First', 1);
        $secondStage = $this->createStage('Second', 2);
        $this->createStage('Third', 3);

        $this->client->request('DELETE', "/api/stages/batch/delete?ids={$firstStage->getId()},99999999,{$secondStage->getId()}");

        self::assertResponseIsSuccessful();
        $this->assertSame(['Third' => null], $this->getStageDescriptions());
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

    private function createStage(string $name, int $weight): Stage
    {
        $stage = new Stage();
        $stage->setName($name);
        $stage->setWeight($weight);
        $this->em->persist($stage);
        $this->em->flush();

        return $stage;
    }

    /**
     * Returns the saved description of every stage, with the stage's name as the key.
     *
     * @return array<string, string|null>
     */
    private function getStageDescriptions(): array
    {
        $this->em->clear();
        $descriptions = [];
        foreach ($this->em->getRepository(Stage::class)->findBy([], ['name' => 'ASC']) as $stage) {
            $descriptions[$stage->getName()] = $stage->getDescription();
        }

        return $descriptions;
    }
}
