<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Model;

use Doctrine\ORM\Exception\ORMException;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\CoreBundle\ProcessSignal\ProcessSignalService;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\LeadBundle\Entity\Import;
use Mautic\LeadBundle\Entity\ImportRepository;
use Mautic\LeadBundle\Entity\LeadEventLogRepository;
use Mautic\LeadBundle\Event\ImportProcessEvent;
use Mautic\LeadBundle\Exception\ImportDelayedException;
use Mautic\LeadBundle\Exception\ImportFailedException;
use Mautic\LeadBundle\Helper\Progress;
use Mautic\LeadBundle\LeadEvents;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\ImportModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tests\StandardImportTestHelper;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class ImportModelTest extends StandardImportTestHelper
{
    public function testInitEventLog(): void
    {
        $userId   = 4;
        $userName = 'John Doe';
        $fileName = 'import.csv';
        $line     = 104;
        $model    = $this->initImportModel();
        $entity   = $this->initImportEntity();
        $entity->setCreatedBy($userId)
            ->setCreatedByUser($userName)
            ->setModifiedBy($userId)
            ->setModifiedByUser($userName)
            ->setOriginalFile($fileName);
        $log = $model->initEventLog($entity, $line);

        $this->assertSame($userId, $log->getUserId());
        $this->assertSame($userName, $log->getUserName());
        $this->assertSame('lead', $log->getBundle());
        $this->assertSame('import', $log->getObject());
        $this->assertSame(['line' => $line, 'file' => $fileName], $log->getProperties());
    }

    public function testProcess(): void
    {
        $model  = $this->initImportModel();
        $entity = $this->initImportEntity();

        $this->dispatcher->expects($this->exactly(4))
            ->method('dispatch')
            ->with(
                $this->callback(function (ImportProcessEvent $event): true {
                    // Emulate a subscriber.
                    $event->setWasMerged(false);

                    return true;
                }),
                LeadEvents::IMPORT_ON_PROCESS
            );

        $entity->start();
        $model->process($entity, new Progress());
        $entity->end();

        $this->assertEquals(100, $entity->getProgressPercentage());
        $this->assertSame(4, $entity->getInsertedCount());
        $this->assertSame(2, $entity->getIgnoredCount());
        $this->assertSame(Import::IMPORTED, $entity->getStatus());
    }

    public function testCheckParallelImportLimitWhenMore(): void
    {
        $repository = $this->getMockBuilder(ImportRepository::class)
            ->onlyMethods(['countImportsWithStatuses'])
            ->disableOriginalConstructor()
            ->getMock();

        $repository->expects($this->once())
            ->method('countImportsWithStatuses')
            ->willReturn(5);

        $model  = $this->getMockBuilder(ImportModel::class)
            ->onlyMethods(['getParallelImportLimit', 'getRepository'])
            ->disableOriginalConstructor()
            ->getMock();

        $model->expects($this->once())
            ->method('getParallelImportLimit')
            ->willReturn(4);

        ReflectionHelper::setValue($model, 'importRepository', $repository);
        $result = $model->checkParallelImportLimit();

        $this->assertFalse($result);
    }

    public function testCheckParallelImportLimitWhenEqual(): void
    {
        $model  = $this->getMockBuilder(ImportModel::class)
            ->onlyMethods(['getParallelImportLimit'])
            ->disableOriginalConstructor()
            ->getMock();

        $model->expects($this->once())
            ->method('getParallelImportLimit')
            ->willReturn(4);

        $repository = $this->getMockBuilder(ImportRepository::class)
            ->onlyMethods(['countImportsWithStatuses'])
            ->disableOriginalConstructor()
            ->getMock();

        $repository->expects($this->once())
            ->method('countImportsWithStatuses')
            ->willReturn(4);

        ReflectionHelper::setValue($model, 'importRepository', $repository);

        $result = $model->checkParallelImportLimit();

        $this->assertFalse($result);
    }

    public function testCheckParallelImportLimitWhenLess(): void
    {
        $model  = $this->getMockBuilder(ImportModel::class)
            ->onlyMethods(['getParallelImportLimit'])
            ->disableOriginalConstructor()
            ->getMock();

        $model->expects($this->once())
            ->method('getParallelImportLimit')
            ->willReturn(6);

        $repository = $this->getMockBuilder(ImportRepository::class)
            ->onlyMethods(['countImportsWithStatuses'])
            ->disableOriginalConstructor()
            ->getMock();

        $repository->expects($this->once())
            ->method('countImportsWithStatuses')
            ->willReturn(5);

        ReflectionHelper::setValue($model, 'importRepository', $repository);

        $result = $model->checkParallelImportLimit();

        $this->assertTrue($result);
    }

    public function testBeginImportWhenParallelLimitHit(): void
    {
        $model = $this->getMockBuilder(\Mautic\LeadBundle\Tests\Fixtures\Model\ImportModel::class)
            ->onlyMethods(['checkParallelImportLimit', 'setGhostImportsAsFailed', 'saveEntity', 'getParallelImportLimit'])
            ->disableOriginalConstructor()
            ->getMock();

        $model->setTranslator($this->getTranslatorMock());

        $model->method('checkParallelImportLimit')
            ->willReturn(false);

        $model->expects($this->once())
            ->method('getParallelImportLimit')
            ->willReturn(1);

        $entity = $this->initImportEntity(['canProceed']);

        $entity->method('canProceed')
            ->willReturn(true);

        try {
            $model->beginImport($entity, new Progress());
            $this->fail();
        } catch (ImportDelayedException) {
            // This is expected
        }

        $this->assertEquals(0, $entity->getProgressPercentage());
        $this->assertSame(0, $entity->getInsertedCount());
        $this->assertSame(0, $entity->getIgnoredCount());
        $this->assertSame(Import::DELAYED, $entity->getStatus());

        $model->expects($this->never())->method('saveEntity');
    }

    public function testBeginImportWhenDatabaseException(): void
    {
        $model = $this->getMockBuilder(\Mautic\LeadBundle\Tests\Fixtures\Model\ImportModel::class)
            ->onlyMethods(['checkParallelImportLimit', 'setGhostImportsAsFailed', 'saveEntity', 'logDebug', 'process'])
            ->disableOriginalConstructor()
            ->getMock();

        $model->setTranslator($this->getTranslatorMock());

        $model->expects($this->once())
            ->method('checkParallelImportLimit')
            ->willReturn(true);

        $model->expects($this->once())
            ->method('process')
            ->willThrowException(new ORMException());

        $entity = $this->initImportEntity(['canProceed']);

        $entity->method('canProceed')
            ->willReturn(true);

        try {
            $model->beginImport($entity, new Progress());
            $this->fail();
        } catch (ImportFailedException) {
            // This is expected
        }

        $this->assertEquals(0, $entity->getProgressPercentage());
        $this->assertSame(0, $entity->getInsertedCount());
        $this->assertSame(0, $entity->getIgnoredCount());
        $this->assertSame(Import::DELAYED, $entity->getStatus());

        $model->expects($this->never())->method('saveEntity');
    }

    /**
     * At least two of the three names are made in the same second.
     */
    public function testFileNamesOfTheSameSecondAreDifferent(): void
    {
        $model     = $this->initImportModel();
        $fileNames = [$model->getUniqueFileName(), $model->getUniqueFileName(), $model->getUniqueFileName()];

        $this->assertSame($fileNames, array_unique($fileNames));
    }

    public function testIsEmptyCsvRow(): void
    {
        $model    = $this->initImportModel();
        $testData = [
            [
                'row' => '',
                'res' => true,
            ],
            [
                'row' => [],
                'res' => true,
            ],
            [
                'row' => [null],
                'res' => true,
            ],
            [
                'row' => [''],
                'res' => true,
            ],
            [
                'row' => ['John'],
                'res' => false,
            ],
            [
                'row' => ['John', 'Doe'],
                'res' => false,
            ],
        ];

        foreach ($testData as $test) {
            $this->assertSame($test['res'], $model->isEmptyCsvRow($test['row']), 'Failed on row '.var_export($test['row'], true));
        }
    }

    public function testTrimArrayValues(): void
    {
        $model    = $this->initImportModel();
        $testData = [
            [
                'row' => ['John '],
                'res' => ['John'],
            ],
            [
                'row' => ['  John  ', ' Do  e '],
                'res' => ['John', 'Do  e'],
            ],
            [
                'row' => ['key' => '  John  ', 2 => ' Do  e '],
                'res' => ['key' => 'John', 2 => 'Do  e'],
            ],
        ];

        foreach ($testData as $test) {
            $this->assertSame($test['res'], $model->trimArrayValues($test['row']), 'Failed on row '.var_export($test['row'], true));
        }
    }

    public function testHasMoreValuesThanColumns(): void
    {
        $model    = $this->initImportModel();
        $columns  = 3;
        $testData = [
            [
                'row' => ['John'],
                'mod' => ['John', '', ''],
                'res' => false,
            ],
            [
                'row' => ['John', 'Doe'],
                'mod' => ['John', 'Doe', ''],
                'res' => false,
            ],
            [
                'row' => ['key' => 'John', 2 => 'Doe', 'stuff'],
                'mod' => ['key' => 'John', 2 => 'Doe', 'stuff'],
                'res' => false,
            ],
            [
                'row' => ['key' => 'John', 2 => 'Doe', 'stuff', 'this is too much'],
                'mod' => ['key' => 'John', 2 => 'Doe', 'stuff', 'this is too much'],
                'res' => true,
            ],
        ];

        foreach ($testData as $test) {
            $res = $model->hasMoreValuesThanColumns($test['row'], $columns);
            $this->assertSame($test['res'], $res, 'Failed on row '.var_export($test['row'], true));
            $this->assertSame($test['mod'], $test['row']);
        }
    }

    public function testBackgroundImportStoppedAtItsLimitIsDelayed(): void
    {
        $model = $this->initImportModel();

        $import = new Import();
        $import->setFilePath(self::$largeCsvPath)
            ->setLineCount(511)
            ->setHeaders(self::$initialList[0])
            ->setParserConfig(
                [
                    'batchlimit' => 10,
                    'delimiter'  => ',',
                    'enclosure'  => '"',
                    'escape'     => '/',
                ]
            );

        $import->start();
        $model->process($import, new Progress(), 100);

        $this->assertSame(101, $import->getLastLineImported());
        $this->assertSame(Import::DELAYED, $import->getStatus());
    }

    public function testLimit(): void
    {
        $model = $this->initImportModel();

        $import = new Import();
        $import->setFilePath(self::$largeCsvPath)
            ->setLineCount(511)
            ->setHeaders(self::$initialList[0])
            ->setParserConfig(
                [
                    'batchlimit' => 10,
                    'delimiter'  => ',',
                    'enclosure'  => '"',
                    'escape'     => '/',
                ]
            );

        $import->start();
        $progress = new Progress();
        // Each batch should have the last line imported recorded as limit + 1
        $model->process($import, $progress, 100);
        $this->assertEquals(101, $import->getLastLineImported());
        $model->process($import, $progress, 100);
        $this->assertEquals(201, $import->getLastLineImported());
        $model->process($import, $progress, 100);
        $this->assertEquals(301, $import->getLastLineImported());
        $model->process($import, $progress, 100);
        $this->assertEquals(401, $import->getLastLineImported());
        $model->process($import, $progress, 100);
        $this->assertEquals(501, $import->getLastLineImported());
        $model->process($import, $progress, 100);

        // 512 is an empty line in the CSV
        $this->assertEquals(512, $import->getLastLineImported());

        // Excluding the header but including the empty row in 512, there are 511 rows
        $this->assertSame(511, $import->getProcessedRows());

        $import->end();
    }

    public function testBrowserImportProcessesOneBatchPerCall(): void
    {
        $model = $this->initImportModel();

        $import = new Import();
        $import->setFilePath(self::$largeCsvPath)
            ->setLineCount(511)
            ->setHeaders(self::$initialList[0])
            ->setParserConfig(
                [
                    'batchlimit' => 10,
                    'delimiter'  => ',',
                    'enclosure'  => '"',
                    'escape'     => '/',
                ]
            )
            ->setStatus(Import::MANUAL);

        $progress = new Progress();

        $model->process($import, $progress);
        $this->assertSame(11, $import->getLastLineImported());

        $model->process($import, $progress);
        $this->assertSame(21, $import->getLastLineImported());
        $this->assertSame(Import::MANUAL, $import->getStatus());
    }

    public function testItLogsDBErrorIfTheEntityManagerIsClosed(): void
    {
        $this->generateSmallCSV();

        $importModel = $this->initImportModel(false);
        $import      = $this->initImportEntity();

        $this->expectException(ORMException::class);
        $this->dispatcher->expects($this->once())
            ->method('dispatch')
            ->willThrowException(new ORMException('Some DB error'));

        $import->start();
        $importModel->process($import, new Progress());
    }

    public function testWhenWarningsAvailableInProcessEventLog(): void
    {
        $model  = $this->initImportModel();
        $entity = $this->initImportEntity();

        $this->dispatcher->expects($this->exactly(4))
            ->method('dispatch')
            ->with(
                $this->callback(function (ImportProcessEvent $event): true {
                    // Emulate a subscriber.
                    $event->setWasMerged(false);
                    $event->addWarning('test warning message');

                    return true;
                }),
                LeadEvents::IMPORT_ON_PROCESS
            );

        $entity->start();
        $model->process($entity, new Progress());
        $entity->end();

        $this->assertEquals(100, $entity->getProgressPercentage());
        $this->assertSame(Import::IMPORTED, $entity->getStatus());
    }

    public function testWhenImportUnpublishedInBetweenImportProcess(): void
    {
        $translator           = $this->getTranslatorMock();
        $pathsHelper          = $this->getPathsHelperMock();
        $this->entityManager  = $this->getEntityManagerMock();
        $coreParametersHelper = $this->getCoreParametersHelperMock();

        /** @var MockObject&UserHelper $userHelper */
        $userHelper = $this->createStub(UserHelper::class);

        /** @var MockObject&LeadEventLogRepository $logRepository */
        $logRepository = $this->createStub(LeadEventLogRepository::class);

        /** @var MockObject&ImportRepository $importRepository */
        $importRepository = $this->createMock(ImportRepository::class);

        $importRepository->expects($this->exactly(3))->method('getValue')
            ->willReturnOnConsecutiveCalls(true, false, false);

        $this->entityManager
            ->method('isOpen')
            ->willReturn(true);

        /** @var MockObject&LeadModel $leadModel */
        $leadModel = $this->getMockBuilder(LeadModel::class)
            ->disableOriginalConstructor()
            ->setConstructorArgs([16 => $this->entityManager])
            ->getMock();

        $leadModel
            ->method('getEventLogRepository')
            ->willReturn($logRepository);

        /** @var MockObject&CompanyModel $companyModel */
        $companyModel = $this->getMockBuilder(CompanyModel::class)
            ->disableOriginalConstructor()
            ->setConstructorArgs([3 => $this->entityManager])
            ->getMock();

        /** @var MockObject&NotificationModel $notificationModel */
        $notificationModel = $this->getMockBuilder(NotificationModel::class)
            ->disableOriginalConstructor()
            ->setConstructorArgs([3 => $this->entityManager])
            ->getMock();

        $this->dispatcher = $this->createMock(EventDispatcherInterface::class);

        $this->dispatcher->expects($this->exactly(4))
            ->method('dispatch')
            ->with(
                $this->callback(function (ImportProcessEvent $event): true {
                    // Emulate a subscriber.
                    $event->setWasMerged(false);

                    return true;
                }),
                LeadEvents::IMPORT_ON_PROCESS,
            );

        $importModel = new ImportModel(
            $pathsHelper,
            $leadModel,
            $notificationModel,
            $coreParametersHelper,
            $companyModel,
            $this->entityManager,
            $this->createStub(CorePermissions::class),
            $this->dispatcher,
            $this->createStub(UrlGeneratorInterface::class),
            $translator,
            $userHelper,
            $this->createStub(LoggerInterface::class),
            new ProcessSignalService(),
            $importRepository,
            $logRepository,
        );

        $this->setUpBeforeClass();

        $entity = $this->initImportEntity();
        $entity->setParserConfig([
            'batchlimit' => 3,
            'delimiter'  => ',',
            'enclosure'  => '"',
            'escape'     => '/',
        ]);

        $entity->start();
        $importModel->process($entity, new Progress());
        $entity->end();

        $this->assertSame(4, $entity->getInsertedCount());
        $this->assertSame(Import::STOPPED, $entity->getStatus());
    }
}
