<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\Controller;

use Mautic\CategoryBundle\Entity\Category;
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

    /**
     * @param array<int, array<string, string>> $items
     * @param int[]                             $expectedStatusCodes
     */
    #[DataProvider('provideItemsWithTheSameStage')]
    public function testBatchEditDropsTheValuesOfARejectedItem(array $items, array $expectedStatusCodes): void
    {
        $stage = new Stage();
        $stage->setName('Saved name');
        $stage->setWeight(5);
        $this->em->persist($stage);
        $this->em->flush();
        $this->em->clear();

        $response = $this->editBatch('stages', $stage->getId(), $items);

        $this->assertSame($expectedStatusCodes, $response['statusCodes']);
        $this->assertCount(count(array_keys($expectedStatusCodes, Response::HTTP_OK, true)), $response['stages']);
        foreach ($response['stages'] as $returnedStage) {
            $this->assertSame('Saved name', $returnedStage['name']);
            $this->assertSame('Accepted description', $returnedStage['description']);
        }

        $savedStage = $this->em->find(Stage::class, $stage->getId());
        $this->assertInstanceOf(Stage::class, $savedStage);
        $this->assertSame('Saved name', $savedStage->getName());
        $this->assertSame('Accepted description', $savedStage->getDescription());
    }

    /**
     * @return iterable<string, array{array<int, array<string, string>>, int[]}>
     */
    public static function provideItemsWithTheSameStage(): iterable
    {
        $accepted = ['description' => 'Accepted description'];
        $rejected = ['name' => 'Rejected name', 'weight' => 'no number'];

        yield 'rejected item first' => [[$rejected, $accepted], [Response::HTTP_BAD_REQUEST, Response::HTTP_OK]];
        yield 'rejected item last' => [[$accepted, $rejected], [Response::HTTP_OK, Response::HTTP_BAD_REQUEST]];
        yield 'rejected item in the middle' => [[$accepted, $rejected, $accepted], [Response::HTTP_OK, Response::HTTP_BAD_REQUEST, Response::HTTP_OK]];
    }

    public function testBatchEditSavesAValidItemAfterARejectedOneWithTheSameCategory(): void
    {
        $category = $this->createCategory('Saved title', 'saved-title');
        $this->em->flush();
        $this->em->clear();

        $response = $this->editBatch('categories', $category->getId(), [
            ['title' => ''],
            ['description' => 'Accepted description'],
        ]);

        $this->assertSame([Response::HTTP_BAD_REQUEST, Response::HTTP_OK], $response['statusCodes']);

        $savedCategory = $this->em->find(Category::class, $category->getId());
        $this->assertInstanceOf(Category::class, $savedCategory);
        $this->assertSame('Saved title', $savedCategory->getTitle());
        $this->assertSame('Accepted description', $savedCategory->getDescription());
    }

    /**
     * Sends all items for the same record in one batch and returns the decoded response.
     *
     * @param array<int, array<string, string>> $items
     *
     * @return array<string, mixed>
     */
    private function editBatch(string $path, int $id, array $items): array
    {
        $payload = array_map(static fn (array $item): array => ['id' => $id] + $item, $items);
        $this->client->request('PATCH', "/api/{$path}/batch/edit", $payload);
        self::assertResponseIsSuccessful();
        $this->em->clear();

        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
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
