<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\Validator;

use ApiPlatform\Validator\Exception\ValidationException;
use ApiPlatform\Validator\ValidatorInterface;
use Mautic\ApiBundle\Validator\PutValidator;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\CoreBundle\Tests\Functional\CreateTestEntitiesTrait;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\ProjectBundle\Entity\Project;
use Mautic\StageBundle\Entity\Stage;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class PutValidatorTest extends MauticMysqlTestCase
{
    use CreateTestEntitiesTrait;

    public function testSegmentKeepsItsAlias(): void
    {
        $segment = $this->createSegment('own-alias', []);
        $this->createSegment('other-alias', []);
        $this->em->flush();
        $path = '/api/v2/segments/'.$segment->getId();

        $this->assertSame(['alias'], $this->getPropertiesRejectedInPut($path, ['name' => 'Rejected', 'publicName' => 'Rejected', 'alias' => 'other-alias']));
        $this->assertSame([], $this->getPropertiesRejectedInPut($path, ['name' => 'Changed', 'publicName' => 'Changed', 'alias' => 'own-alias']));

        $savedSegment = $this->em->find(LeadList::class, $segment->getId());
        $this->assertSame('Changed', $savedSegment?->getName());
        $this->assertSame('own-alias', $savedSegment->getAlias());
    }

    public function testProjectKeepsItsName(): void
    {
        $project = $this->createProject('Own project');
        $this->createProject('Other project');
        $this->em->flush();
        $path = '/api/v2/projects/'.$project->getId();

        $this->assertSame(['name'], $this->getPropertiesRejectedInPut($path, ['name' => 'Other project', 'description' => 'Rejected']));
        $this->assertSame([], $this->getPropertiesRejectedInPut($path, ['name' => 'Own project', 'description' => 'Changed']));

        $savedProject = $this->em->find(Project::class, $project->getId());
        $this->assertSame('Own project', $savedProject?->getName());
        $this->assertSame('Changed', $savedProject->getDescription());
    }

    public function testStageKeepsItsWeight(): void
    {
        $stage = $this->createStage(71);
        $this->createStage(72);
        $this->em->flush();
        $path = '/api/v2/stages/'.$stage->getId();

        $this->assertSame(['weight'], $this->getPropertiesRejectedInPut($path, ['name' => 'Rejected', 'weight' => 72]));
        $this->assertSame([], $this->getPropertiesRejectedInPut($path, ['name' => 'Changed', 'weight' => 71]));

        $savedStage = $this->em->find(Stage::class, $stage->getId());
        $this->assertSame('Changed', $savedStage?->getName());
        $this->assertSame(71, $savedStage->getWeight());
    }

    public function testUserKeepsItsNameAndEmail(): void
    {
        $role = new Role();
        $role->setName('Role');
        $this->em->persist($role);
        $user = $this->createUser('own', $role);
        $this->createUser('other', $role);
        $this->em->flush();
        $path    = '/api/v2/users/'.$user->getId();
        $payload = [
            'username'      => 'own',
            'email'         => 'own@example.com',
            'firstName'     => 'Changed',
            'lastName'      => 'User',
            'plainPassword' => 'long words for a test',
            'role'          => '/api/v2/roles/'.$role->getId(),
        ];

        $this->assertSame(['username'], $this->getPropertiesRejectedInPut($path, ['username' => 'other'] + $payload));
        $this->assertSame(['email'], $this->getPropertiesRejectedInPut($path, ['email' => 'other@example.com'] + $payload));
        $this->assertSame([], $this->getPropertiesRejectedInPut($path, $payload));

        $savedUser = $this->em->find(User::class, $user->getId());
        $this->assertSame('Changed', $savedUser?->getFirstName());
        $this->assertSame('own', $savedUser->getUserIdentifier());
        $this->assertSame('own@example.com', $savedUser->getEmail());
    }

    /**
     * @param array<string, string> $alias
     */
    #[DataProvider('provideAliasesOfTheCityField')]
    public function testContactFieldKeepsItsAlias(array $alias): void
    {
        $fieldId = $this->getCityFieldId();

        $this->assertSame([], $this->getPropertiesRejectedInPut('/api/v2/lead_fields/'.$fieldId, ['label' => 'Changed', 'type' => 'text', 'object' => 'lead'] + $alias));

        $savedField = $this->em->find(LeadField::class, $fieldId);
        $this->assertSame('Changed', $savedField?->getLabel());
        $this->assertSame('city', $savedField->getAlias());
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function provideAliasesOfTheCityField(): iterable
    {
        yield 'own alias' => [['alias' => 'city']];
        yield 'no alias' => [[]];
        yield 'new alias' => [['alias' => 'town']];
    }

    public function testContactFieldRejectsTheAliasOfAnotherField(): void
    {
        $this->assertSame(['alias'], $this->getPropertiesRejectedInPut('/api/v2/lead_fields/'.$this->getCityFieldId(), ['label' => 'Rejected', 'type' => 'text', 'object' => 'lead', 'alias' => 'zipcode']));
    }

    public function testContactFieldKeepsRoomForItsValues(): void
    {
        $contact = $this->createLead('Ann');
        $contact->setCity('Amsterdam');
        $this->em->flush();

        $this->assertSame(['charLengthLimit'], $this->getPropertiesRejectedInPut('/api/v2/lead_fields/'.$this->getCityFieldId(), ['label' => 'City', 'type' => 'text', 'object' => 'lead', 'alias' => 'city', 'charLengthLimit' => 5]));
    }

    public function testUsedSegmentStaysPublished(): void
    {
        $segment = $this->createSegment('used', []);
        $this->createCampaign('Campaign')->addList($segment);
        $this->em->flush();

        $this->assertSame(['isPublished'], $this->getPropertiesRejectedInPut('/api/v2/segments/'.$segment->getId(), ['name' => 'Rejected', 'publicName' => 'Rejected', 'alias' => 'used', 'isPublished' => false]));

        $this->assertTrue($this->em->find(LeadList::class, $segment->getId())?->isPublished());
    }

    #[DataProvider('provideStorageLocations')]
    public function testAssetKeepsItsFile(string $storageLocation, ?string $path, ?string $remotePath): void
    {
        $asset = new Asset();
        $asset->setTitle('Asset');
        $asset->setAlias('asset');
        $asset->setStorageLocation($storageLocation);
        $asset->setPath($path);
        $asset->setRemotePath($remotePath);
        $this->em->persist($asset);
        $this->em->flush();

        $this->assertSame(['tempName'], $this->getPropertiesRejectedInPut('/api/v2/assets/'.$asset->getId(), ['title' => 'Rejected', 'alias' => 'asset']));

        $savedAsset = $this->em->find(Asset::class, $asset->getId());
        $this->assertSame($storageLocation, $savedAsset?->getStorageLocation());
        $this->assertSame($path, $savedAsset->getPath());
        $this->assertSame($remotePath, $savedAsset->getRemotePath());
    }

    /**
     * @return iterable<string, array{string, ?string, ?string}>
     */
    public static function provideStorageLocations(): iterable
    {
        yield 'local' => ['local', 'file.txt', null];
        yield 'remote' => ['remote', null, 'https://example.com/file.txt'];
    }

    #[DataProvider('provideRequestMethods')]
    public function testIdIsOnlyThereDuringTheValidationOfAPut(string $method, bool $hasIdInValidation): void
    {
        $storedStage = $this->createStage(71);
        $this->em->flush();
        $request = Request::create('/api/v2/stages', $method);
        $request->attributes->set('id', (string) $storedStage->getId());
        $innerValidator = new class() implements ValidatorInterface {
            public ?int $validatedId = null;

            public function validate(object $data, array $context = []): void
            {
                Assert::assertInstanceOf(Stage::class, $data);
                $this->validatedId = $data->getId();

                throw new ValidationException('Rejected');
            }
        };
        $stage = new Stage();

        try {
            (new PutValidator($innerValidator, $this->em, new RequestStack([$request])))->validate($stage);
            $this->fail('The validation must reject the stage.');
        } catch (ValidationException) {
            $this->assertSame($hasIdInValidation ? $storedStage->getId() : null, $innerValidator->validatedId);
            $this->assertNull($stage->getId());
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideRequestMethods(): iterable
    {
        yield 'PUT' => [Request::METHOD_PUT, true];
        yield 'POST' => [Request::METHOD_POST, false];
    }

    /**
     * Sends a PUT request and returns the properties that the API rejects.
     *
     * @param array<string, mixed> $payload
     *
     * @return string[]
     */
    private function getPropertiesRejectedInPut(string $path, array $payload): array
    {
        $this->em->clear();
        $this->client->catchExceptions(false);

        try {
            $this->client->request(Request::METHOD_PUT, $path, [], [], ['CONTENT_TYPE' => 'application/ld+json'], json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (ValidationException $exception) {
            $rejectedProperties = [];
            foreach ($exception->getConstraintViolationList() as $violation) {
                $rejectedProperties[] = $violation->getPropertyPath();
            }

            return $rejectedProperties;
        } finally {
            $this->em->clear();
        }

        $this->assertResponseIsSuccessful();

        return [];
    }

    private function createStage(int $weight): Stage
    {
        $stage = new Stage();
        $stage->setName('Stage');
        $stage->setWeight($weight);
        $this->em->persist($stage);

        return $stage;
    }

    private function createUser(string $username, Role $role): User
    {
        $user = new User();
        $user->setUsername($username);
        $user->setEmail($username.'@example.com');
        $user->setFirstName('First');
        $user->setLastName('User');
        $user->setPassword('no hash');
        $user->setRole($role);
        $this->em->persist($user);

        return $user;
    }

    private function getCityFieldId(): int
    {
        return (int) $this->em->getRepository(LeadField::class)->findOneBy(['alias' => 'city'])?->getId();
    }
}
