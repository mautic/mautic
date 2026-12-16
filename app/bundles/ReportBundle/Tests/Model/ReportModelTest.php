<?php

declare(strict_types=1);

namespace Mautic\ReportBundle\Tests\Model;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\ChannelBundle\Helper\ChannelListHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\ReportBundle\Entity\ReportRepository;
use Mautic\ReportBundle\Event\ReportBuilderEvent;
use Mautic\ReportBundle\Helper\ReportHelper;
use Mautic\ReportBundle\Model\CsvExporter;
use Mautic\ReportBundle\Model\ExcelExporter;
use Mautic\ReportBundle\Model\ReportModel;
use Mautic\ReportBundle\Tests\Fixtures;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

#[AllowMockObjectsWithoutExpectations]
final class ReportModelTest extends TestCase
{
    private ReportModel $reportModel;

    protected function setUp(): void
    {
        $fieldModelMock = $this->createMock(FieldModel::class);
        $fieldModelMock->method('getPublishedFieldArrays')->willReturn([]);

        $mockDispatcher = $this->createMock(EventDispatcher::class);
        $mockDispatcher->method('dispatch')
            ->willReturnCallback(
                function (ReportBuilderEvent $event): ReportBuilderEvent {
                    $reportBuilderData = Fixtures::getReportBuilderEventData();
                    $event->addTable('assets', $reportBuilderData['all']['tables']['assets']);

                    return $event;
                }
            );

        $translatorMock = $this->createMock(Translator::class);
        // Make the translator return whatever string is passed to it instead of null
        $translatorMock->method('trans')->willReturnArgument(0);

        $this->reportModel = new ReportModel(
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(Environment::class),
            new ChannelListHelper($this->createStub(EventDispatcherInterface::class), $this->createStub(Translator::class)),
            $fieldModelMock,
            new ReportHelper($this->createStub(EventDispatcherInterface::class)),
            $this->createStub(CsvExporter::class),
            $this->createStub(ExcelExporter::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CorePermissions::class),
            $mockDispatcher,
            $this->createStub(UrlGeneratorInterface::class),
            $translatorMock,
            $this->createStub(UserHelper::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(RequestStack::class),
            $this->createStub(ReportRepository::class), // $reportRepository
        );

        // Do this to build the initial set of data from the subscribers that get used in all other contexts
        $this->reportModel->buildAvailableReports('all');

        parent::setUp();
    }

    public function testGetColumnListWithContext(): void
    {
        $properContextFormat = 'assets';
        $actual              = $this->reportModel->getColumnList($properContextFormat);
        $expected            = Fixtures::getGoodColumnList();

        $this->assertEquals($expected->choices, $actual->choices);
        $this->assertEquals($expected->definitions, $actual->definitions);
    }

    public function testFormulaColumnOrderUsesFormulaExpression(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['read_ratio' => 'Read ratio'];
        $allowedColumns->definitions = [
            'read_ratio' => [
                'formula' => "IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), '0.0')",
                'suffix'  => '%',
            ],
        ];

        $result = $this->invokeGetOrderBySanitized(['read_ratio DESC'], $allowedColumns);

        $this->assertTrue($result['hasOrderBy']);
        $this->assertArrayHasKey('orderBy', $result, 'Existing keys are: ' . implode(', ', array_keys($result)));
        $this->assertSame(
            ["(IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), '0.0')) + 0 DESC"],
            $result['orderBy']
        );
    }

    public function testInvalidOrderColumnIsRemoved(): void
    {
        $allowedColumns              = new \stdClass();
        $allowedColumns->choices     = ['read_ratio' => 'Read ratio'];
        $allowedColumns->definitions = [
            'read_ratio' => [
                'formula' => "IFNULL(ROUND((e.read_count/e.sent_count)*100, 1), '0.0')",
                'suffix'  => '%',
            ],
        ];

        $result = $this->invokeGetOrderBySanitized(['CONCAT(read_ratio, "%") ASC'], $allowedColumns);

        $this->assertFalse($result['hasOrderBy']);
        $this->assertArrayHasKey('orderBy', $result, 'Existing keys are: ' . implode(', ', array_keys($result)));
        $this->assertSame([''], $result['orderBy']);
    }

    public function testEmptyOrderColumnIsRemoved(): void
    {
        $allowedColumns          = new \stdClass();
        $allowedColumns->choices = ['read_ratio' => 'Read ratio'];

        $result = $this->invokeGetOrderBySanitized(['   '], $allowedColumns);

        $this->assertFalse($result['hasOrderBy']);
        $this->assertArrayHasKey('orderBy', $result, 'Existing keys are: ' . implode(', ', array_keys($result)));
        $this->assertSame([''], $result['orderBy']);
    }

    /**
     * @param array<int, string> $orderBys
     *
     * @return array{orderBy: array<int, string>, hasOrderBy: bool}
     */
    private function invokeGetOrderBySanitized(array $orderBys, \stdClass $allowedColumns): array
    {
        $method = new \ReflectionMethod($this->reportModel, 'getOrderBySanitized');

        $result = $method->invoke($this->reportModel, $orderBys, $allowedColumns);
        $this->assertIsArray($result);

        return $result;
    }
}
