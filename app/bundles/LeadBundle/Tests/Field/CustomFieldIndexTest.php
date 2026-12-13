<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Field;

use Mautic\CoreBundle\Doctrine\Helper\IndexSchemaHelper;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Field\CustomFieldIndex;
use Mautic\LeadBundle\Field\FieldsWithUniqueIdentifier;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

final class CustomFieldIndexTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CoreBundle\Doctrine\Helper\IndexSchemaHelper
     */
    private MockObject $indexSchemaHelperMock;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\LeadBundle\Field\FieldsWithUniqueIdentifier
     */
    private MockObject $fieldsWithUniqueIdentifierMock;

    private LeadField $leadFieldMock;

    private CustomFieldIndex $customFieldIndex;

    protected function setUp(): void
    {
        $this->indexSchemaHelperMock          = $this->createMock(IndexSchemaHelper::class);
        $this->fieldsWithUniqueIdentifierMock = $this->createMock(FieldsWithUniqueIdentifier::class);
        $this->customFieldIndex               = new CustomFieldIndex($this->indexSchemaHelperMock, $this->createStub(Logger::class), $this->fieldsWithUniqueIdentifierMock);
        $this->leadFieldMock                  = new LeadField();
    }

    /**
     * Test getting unique identifier if object is lead or company.
     */
    #[DataProvider('getHasMatchingUniqueIdentifierIndexProvider')]
    public function testHasMatchingUniqueIdentifierIndex(string $object, string $field, string $fieldKey): void
    {
        $this->leadFieldMock->setObject($object);
        $this->fieldsWithUniqueIdentifierMock->expects($this->once())
            ->method('getLiveFields')
            ->with(['object' => $object])
            ->willReturn([$fieldKey => $field]);
        $this->indexSchemaHelperMock->expects($this->once())
            ->method('hasMatchingUniqueIdentifierIndex')
            ->with($this->leadFieldMock, [$fieldKey])
            ->willReturn(true);
        $this->customFieldIndex->hasMatchingUniqueIdentifierIndex($this->leadFieldMock);
    }

    /**
     * Provides data for testHasMatchingUniqueIdentifierIndex.
     *
     * @return iterable<string, string[]>
     */
    public static function getHasMatchingUniqueIdentifierIndexProvider(): iterable
    {
        yield 'Lead object'    => ['lead', 'email', 'email_key'];
        yield 'Company object' => ['company', 'company_email', 'company_email_key'];
    }
}
