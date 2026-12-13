<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Unit\Services;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\LeadBundle\Field\FieldList;
use Mautic\LeadBundle\Services\CompanyColumnsDictionary;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AllowMockObjectsWithoutExpectations]
final class CompanyColumnsDictionaryTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CoreBundle\Helper\CoreParametersHelper
     */
    private MockObject $coreParametersHelper;

    private CompanyColumnsDictionary $dictionary;

    protected function setUp(): void
    {
        parent::setUp();

        $fieldList                  = $this->createMock(FieldList::class);
        $translator                 = $this->createMock(TranslatorInterface::class);
        $this->coreParametersHelper = $this->createMock(CoreParametersHelper::class);

        $translator->expects($this->exactly(6))->method('trans')->willReturnArgument(0);

        $fieldList->expects($this->once())
            ->method('getFieldList')
            ->with(false, true, ['isPublished' => true, 'object' => 'company'])
            ->willReturn(['annual_revenue' => 'Annual Revenue']);

        $this->dictionary = new CompanyColumnsDictionary(
            $fieldList,
            $translator,
            $this->coreParametersHelper,
        );
    }

    public function testGetColumnsResolvesLabelsAndOrder(): void
    {
        $this->coreParametersHelper->expects($this->once())
            ->method('get')
            ->with('company_columns', [])
            ->willReturn([
                'companywebsite',
                'companyname',
            ]);

        $columns = $this->dictionary->getColumns();

        $this->assertSame(['companywebsite' => 'mautic.company.website', 'companyname' => 'mautic.company.name'], $columns);
    }

    public function testGetFieldsMergesCoreAndCompanyCustomFields(): void
    {
        $fields = $this->dictionary->getFields();

        $this->assertArrayHasKey('companyname', $fields);
        $this->assertArrayHasKey('leadcount', $fields);
        $this->assertArrayHasKey('annual_revenue', $fields);
        $this->assertSame('Annual Revenue', $fields['annual_revenue']);
    }
}
