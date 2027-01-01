<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Tests\Functional\Validator;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\StageBundle\Entity\Stage;
use Mautic\UserBundle\Entity\Role;
use Mautic\UserBundle\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class ColumnLimitValidatorTest extends MauticMysqlTestCase
{
    private const MAX_INTEGER = 2147483647;

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('provideTooBigValues')]
    public function testValueThatIsTooBigForItsColumnIsRejected(string $path, array $values): void
    {
        $this->sendValues(Request::METHOD_POST, $path, $values);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function provideTooBigValues(): iterable
    {
        yield 'number' => ['/api/v2/stages', ['name' => 'Stage', 'weight' => self::MAX_INTEGER + 1]];
        yield 'negative number' => ['/api/v2/stages', ['name' => 'Stage', 'weight' => -self::MAX_INTEGER - 2]];
        yield 'text' => ['/api/v2/stages', ['name' => str_repeat('a', 192)]];
        yield 'text of a short column' => ['/api/v2/categories', ['title' => 'Category', 'alias' => 'category', 'bundle' => 'page', 'color' => 'darkblue']];
        yield 'UUID' => ['/api/v2/stages', ['name' => 'Stage', 'uuid' => str_repeat('a', 37)]];
    }

    public function testBiggestValuesOfAColumnAreSaved(): void
    {
        $name = str_repeat('é', 191);

        $this->sendValues(Request::METHOD_POST, '/api/v2/stages', ['name' => $name, 'weight' => self::MAX_INTEGER]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertInstanceOf(Stage::class, $this->em->getRepository(Stage::class)->findOneBy(['name' => $name, 'weight' => self::MAX_INTEGER]));
    }

    #[DataProvider('provideMethods')]
    public function testStoredValueStaysWhenTheNewOneIsRejected(string $method): void
    {
        $stage = new Stage();
        $stage->setName('Stage');
        $stage->setWeight(5);
        $this->em->persist($stage);
        $this->em->flush();
        $this->em->clear();

        $this->sendValues($method, '/api/v2/stages/'.$stage->getId(), ['name' => 'New name', 'weight' => self::MAX_INTEGER + 1]);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $storedStage = $this->em->find(Stage::class, $stage->getId());
        $this->assertInstanceOf(Stage::class, $storedStage);
        $this->assertSame('Stage', $storedStage->getName());
        $this->assertSame(5, $storedStage->getWeight());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideMethods(): iterable
    {
        yield 'PATCH' => [Request::METHOD_PATCH];
        yield 'PUT' => [Request::METHOD_PUT];
    }

    /**
     * The role of the signed-in user is a Doctrine proxy when the request changes it.
     */
    public function testRoleOfTheSignedInUserIsChecked(): void
    {
        $role = $this->em->getRepository(User::class)->findOneBy(['username' => 'admin'])?->getRole();
        $this->assertInstanceOf(Role::class, $role);

        $this->sendValues(Request::METHOD_PATCH, '/api/v2/roles/'.$role->getId(), ['name' => str_repeat('a', 192)]);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function sendValues(string $method, string $path, array $values): void
    {
        $contentType = Request::METHOD_PATCH === $method ? 'application/merge-patch+json' : 'application/ld+json';

        $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => $contentType], json_encode($values, JSON_THROW_ON_ERROR));
        $this->em->clear();
    }
}
