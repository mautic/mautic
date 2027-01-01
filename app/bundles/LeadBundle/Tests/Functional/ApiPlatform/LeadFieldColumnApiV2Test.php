<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Functional\ApiPlatform;

use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\TextType;
use Mautic\CoreBundle\Doctrine\Helper\ColumnSchemaHelper;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Field\CustomFieldIndex;
use Mautic\LeadBundle\Field\Settings\BackgroundSettings;
use Mautic\LeadBundle\Model\FieldModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class LeadFieldColumnApiV2Test extends MauticMysqlTestCase
{
    protected $useCleanupRollback = false;

    protected function setUp(): void
    {
        $this->configParams[BackgroundSettings::CREATE_CUSTOM_FIELD_IN_BACKGROUND] = 'testColumnIsCreatedInTheBackground' === $this->name();

        parent::setUp();
    }

    /**
     * Drops the column that has no field. The parent class drops the columns of the fields.
     */
    protected function beforeTearDown(): void
    {
        self::getContainer()->get(ColumnSchemaHelper::class)->setName('leads')->dropColumn('shoe_size')->executeChanges();
    }

    /**
     * @param class-string $entityClass
     */
    #[DataProvider('provideObjects')]
    public function testNewFieldHasItsColumn(string $object, string $entityClass, string $apiPath, string $nameField): void
    {
        $this->sendField(Request::METHOD_POST, '/api/v2/lead_fields', ['label' => 'Shoe size', 'alias' => 'shoe_size', 'object' => $object, 'charLengthLimit' => 20, 'isIndex' => true]);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $table = $this->getTable($entityClass);
        $this->assertSame(20, $table->getColumn('shoe_size')->getLength());
        $this->assertTrue(self::getContainer()->get(CustomFieldIndex::class)->hasIndex($this->getField('shoe_size')));

        $this->client->request(Request::METHOD_POST, $apiPath, [$nameField => 'Ann', 'shoe_size' => '42']);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertSame('42', $this->connection->fetchOne('SELECT shoe_size FROM '.$table->getName().' WHERE shoe_size IS NOT NULL'));
    }

    /**
     * @return iterable<string, array{string, class-string, string, string}>
     */
    public static function provideObjects(): iterable
    {
        yield 'contact' => ['lead', Lead::class, '/api/contacts/new', 'firstname'];
        yield 'company' => ['company', Company::class, '/api/companies/new', 'companyname'];
    }

    public function testColumnChangesWithItsField(): void
    {
        $fieldId = $this->createField()->getId();

        $this->sendField(Request::METHOD_PATCH, '/api/v2/lead_fields/'.$fieldId, ['label' => 'Size', 'charLengthLimit' => 100, 'isIndex' => true]);

        $this->assertResponseIsSuccessful();
        $savedField = $this->getField('shoe_size');
        $this->assertSame('Size', $savedField->getLabel());
        $this->assertSame(100, $savedField->getCharLengthLimit());
        $this->assertSame(100, $this->getTable(Lead::class)->getColumn('shoe_size')->getLength());
        $this->assertTrue(self::getContainer()->get(CustomFieldIndex::class)->hasIndex($savedField));
    }

    public function testMissingColumnIsCreatedWithTheNextChange(): void
    {
        $fieldId = $this->createField()->getId();
        self::getContainer()->get(ColumnSchemaHelper::class)->setName('leads')->dropColumn('shoe_size')->executeChanges();

        $this->sendField(Request::METHOD_PATCH, '/api/v2/lead_fields/'.$fieldId, ['label' => 'Size', 'isIndex' => true]);

        $this->assertResponseIsSuccessful();
        $savedField = $this->getField('shoe_size');
        $this->assertSame('Size', $savedField->getLabel());
        $this->assertSame(20, $this->getTable(Lead::class)->getColumn('shoe_size')->getLength());
        $this->assertTrue(self::getContainer()->get(CustomFieldIndex::class)->hasIndex($savedField));
    }

    #[DataProvider('provideInvalidLimits')]
    public function testLimitThatNoColumnCanHaveIsRejected(?int $limit): void
    {
        $fieldId = $this->createField()->getId();

        $this->sendField(Request::METHOD_PATCH, '/api/v2/lead_fields/'.$fieldId, ['charLengthLimit' => $limit]);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame(20, $this->getField('shoe_size')->getCharLengthLimit());
        $this->assertSame(20, $this->getTable(Lead::class)->getColumn('shoe_size')->getLength());
    }

    /**
     * @return iterable<string, array{?int}>
     */
    public static function provideInvalidLimits(): iterable
    {
        yield 'no limit' => [null];
        yield 'zero' => [0];
        yield 'too long for a column' => [LeadField::MAX_VARCHAR_LENGTH + 1];
    }

    public function testLimitShorterThanASavedValueIsRejected(): void
    {
        $fieldId = $this->createField()->getId();
        $this->client->request(Request::METHOD_POST, '/api/contacts/new', ['firstname' => 'Ann', 'shoe_size' => 'forty-two']);
        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);

        $this->sendField(Request::METHOD_PATCH, '/api/v2/lead_fields/'.$fieldId, ['charLengthLimit' => 8]);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame(20, $this->getField('shoe_size')->getCharLengthLimit());
        $this->assertSame(20, $this->getTable(Lead::class)->getColumn('shoe_size')->getLength());
    }

    /**
     * @param array<string, mixed> $values
     */
    #[DataProvider('provideChangesOfTheObject')]
    public function testAnotherObjectForASavedFieldIsRejected(array $values): void
    {
        $fieldId = $this->createField()->getId();

        $this->sendField(Request::METHOD_PATCH, '/api/v2/lead_fields/'.$fieldId, $values);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertSame('lead', $this->getField('shoe_size')->getObject());
        $this->assertSame(20, $this->getTable(Lead::class)->getColumn('shoe_size')->getLength());
        $this->assertFalse($this->getTable(Company::class)->hasColumn('shoe_size'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideChangesOfTheObject(): iterable
    {
        yield 'object' => [['object' => 'company']];
        yield 'object and limit' => [['object' => 'company', 'charLengthLimit' => 5]];
    }

    public function testFieldWithoutALimitKeepsItsColumn(): void
    {
        $this->sendField(Request::METHOD_POST, '/api/v2/lead_fields', ['label' => 'Remarks', 'alias' => 'remarks', 'type' => 'textarea']);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $field = $this->getField('remarks');
        $this->assertNull($field->getCharLengthLimit());

        $this->sendField(Request::METHOD_PATCH, '/api/v2/lead_fields/'.$field->getId(), ['label' => 'Comments', 'charLengthLimit' => 64]);

        $this->assertResponseIsSuccessful();
        $this->assertInstanceOf(TextType::class, $this->getTable(Lead::class)->getColumn('remarks')->getType());
        $this->assertNull($this->getField('remarks')->getCharLengthLimit());
    }

    public function testFieldOfAnExistingColumnIsRejected(): void
    {
        self::getContainer()->get(ColumnSchemaHelper::class)->setName('leads')->addColumn(['name' => 'shoe_size'])->executeChanges();

        $this->sendField(Request::METHOD_POST, '/api/v2/lead_fields', ['label' => 'Shoe size', 'alias' => 'shoe_size']);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertNotInstanceOf(LeadField::class, $this->em->getRepository(LeadField::class)->findOneBy(['alias' => 'shoe_size']));
    }

    #[DataProvider('provideInvalidObjects')]
    public function testFieldOfAnUnknownObjectIsRejected(?string $object): void
    {
        $this->sendField(Request::METHOD_POST, '/api/v2/lead_fields', ['label' => 'Shoe size', 'alias' => 'shoe_size', 'object' => $object]);

        $this->assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        $this->assertNotInstanceOf(LeadField::class, $this->em->getRepository(LeadField::class)->findOneBy(['alias' => 'shoe_size']));
    }

    /**
     * @return iterable<string, array{?string}>
     */
    public static function provideInvalidObjects(): iterable
    {
        yield 'unknown object' => ['shoe'];
        yield 'no object' => [null];
    }

    public function testColumnIsCreatedInTheBackground(): void
    {
        $this->sendField(Request::METHOD_POST, '/api/v2/lead_fields', ['label' => 'Shoe size', 'alias' => 'shoe_size']);

        $this->assertResponseStatusCodeSame(Response::HTTP_CREATED);
        $this->assertFalse($this->getTable(Lead::class)->hasColumn('shoe_size'));
        $field = $this->getField('shoe_size');
        $this->assertTrue($field->getColumnIsNotCreated());
        $this->assertFalse($field->getIsPublished());
    }

    /**
     * @param array<string, mixed> $values
     */
    private function sendField(string $method, string $path, array $values): void
    {
        $contentType = Request::METHOD_PATCH === $method ? 'application/merge-patch+json' : 'application/json';

        $this->client->request($method, $path, [], [], ['CONTENT_TYPE' => $contentType], json_encode($values, JSON_THROW_ON_ERROR));
        $this->em->clear();
    }

    private function createField(): LeadField
    {
        $field = new LeadField();
        $field->setLabel('Shoe size');
        $field->setAlias('shoe_size');
        $field->setCharLengthLimit(20);
        self::getContainer()->get(FieldModel::class)->saveEntity($field);
        $this->em->clear();

        return $field;
    }

    private function getField(string $alias): LeadField
    {
        $field = $this->em->getRepository(LeadField::class)->findOneBy(['alias' => $alias]);
        $this->assertInstanceOf(LeadField::class, $field);

        return $field;
    }

    /**
     * @param class-string $entityClass
     */
    private function getTable(string $entityClass): Table
    {
        return $this->connection->createSchemaManager()->introspectTable($this->em->getClassMetadata($entityClass)->getTableName());
    }
}
