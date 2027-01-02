<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Tests\Functional\Form\Extension;

use Mautic\CoreBundle\Helper\IntHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\PointBundle\Entity\Point;
use Mautic\StageBundle\Entity\Stage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ColumnLimitExtensionTest extends MauticMysqlTestCase
{
    private const MAX_NAME_LENGTH = 191;

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('provideTooBigValues')]
    public function testApiRejectsAValueThatIsTooBigForItsColumn(string $path, array $values, string $field): void
    {
        $this->client->jsonRequest(Request::METHOD_POST, $path, $values);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->assertSame([$field], array_keys($this->getApiErrorDetails()));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function provideTooBigValues(): iterable
    {
        $tooLongName = str_repeat('a', self::MAX_NAME_LENGTH + 1);

        yield 'number' => ['/api/stages/new', ['name' => 'Stage', 'weight' => IntHelper::MAX_INTEGER_VALUE + 1], 'weight'];
        yield 'negative number' => ['/api/stages/new', ['name' => 'Stage', 'weight' => IntHelper::MIN_INTEGER_VALUE - 1], 'weight'];
        yield 'text' => ['/api/stages/new', ['name' => $tooLongName, 'weight' => 1], 'name'];
        yield 'text of a short column' => ['/api/categories/new', ['title' => 'Category', 'bundle' => 'page', 'color' => 'darkblue'], 'color'];
        yield 'text of a form with its own validation groups' => ['/api/forms/new', ['name' => $tooLongName, 'formType' => 'standalone', 'postAction' => 'return', 'fields' => [['label' => 'Email', 'type' => 'email']]], 'name'];
    }

    public function testBiggestValuesOfAColumnAreSaved(): void
    {
        $name = str_repeat('é', self::MAX_NAME_LENGTH);

        $this->client->jsonRequest(Request::METHOD_POST, '/api/stages/new', ['name' => $name, 'weight' => IntHelper::MAX_INTEGER_VALUE]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertInstanceOf(Stage::class, $this->em->getRepository(Stage::class)->findOneBy(['name' => $name, 'weight' => IntHelper::MAX_INTEGER_VALUE]));
    }

    #[DataProvider('provideEditMethods')]
    public function testStoredValueStaysWhenTheNewOneIsRejected(string $method): void
    {
        $stage = new Stage();
        $stage->setName('Stage');
        $stage->setWeight(5);
        $this->em->persist($stage);
        $this->em->flush();
        $this->em->clear();

        $this->client->jsonRequest($method, "/api/stages/{$stage->getId()}/edit", ['name' => 'New name', 'weight' => IntHelper::MAX_INTEGER_VALUE + 1]);

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
        $this->em->clear();
        $storedStage = $this->em->find(Stage::class, $stage->getId());
        $this->assertInstanceOf(Stage::class, $storedStage);
        $this->assertSame('Stage', $storedStage->getName());
        $this->assertSame(5, $storedStage->getWeight());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideEditMethods(): iterable
    {
        yield 'PATCH' => [Request::METHOD_PATCH];
        yield 'PUT' => [Request::METHOD_PUT];
    }

    public function testPageShowsTheErrorAtItsField(): void
    {
        $this->assertPageShowsOneError('/s/stages/new', [
            'stage[name]'   => str_repeat('a', self::MAX_NAME_LENGTH + 1),
            'stage[weight]' => '1',
        ], 'stage_name', $this->getTooLongMessage());

        $this->assertSame(0, $this->em->getRepository(Stage::class)->count([]));
    }

    /**
     * The entity of a point action limits its points too.
     */
    public function testFieldWithAnErrorGetsNoSecondOne(): void
    {
        $this->assertPageShowsOneError('/s/points/new', [
            'point[name]'  => 'Point action',
            'point[delta]' => (string) (IntHelper::MAX_INTEGER_VALUE + 1),
        ], 'point_delta', $this->getOutOfRangeMessage());

        $this->assertSame(0, $this->em->getRepository(Point::class)->count([]));
    }

    /**
     * @param array<string, string> $values
     */
    private function assertPageShowsOneError(string $path, array $values, string $fieldId, string $message): void
    {
        $page = $this->client->request(Request::METHOD_GET, $path);
        $this->assertResponseIsSuccessful();

        $page = $this->client->submit($page->selectButton('Save')->form(), $values);

        $fieldErrors = $page->filterXPath("//div[contains(@class, 'has-error')][.//*[@id='{$fieldId}']]//*[contains(@class, 'form-text')]");
        $this->assertSame([$message], $fieldErrors->each(fn ($fieldError): string => trim($fieldError->text())));
    }

    private function getTooLongMessage(): string
    {
        return $this->getTranslator()->trans(
            'This value is too long. It should have {{ limit }} character or less.|This value is too long. It should have {{ limit }} characters or less.',
            ['{{ limit }}' => self::MAX_NAME_LENGTH, '%count%' => self::MAX_NAME_LENGTH],
            'validators'
        );
    }

    private function getOutOfRangeMessage(): string
    {
        return $this->getTranslator()->trans(
            'This value should be between {{ min }} and {{ max }}.',
            ['{{ min }}' => IntHelper::MIN_INTEGER_VALUE, '{{ max }}' => IntHelper::MAX_INTEGER_VALUE],
            'validators'
        );
    }

    private function getTranslator(): TranslatorInterface
    {
        return self::getContainer()->get(TranslatorInterface::class);
    }

    /**
     * @return array<string, string[]>
     */
    private function getApiErrorDetails(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR)['errors'][0]['details'];
    }
}
