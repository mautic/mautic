<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Model;

use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Mautic\CategoryBundle\Model\CategoryModel;
use Mautic\ChannelBundle\Helper\ChannelListHelper;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\PathsHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Helper\EmailValidator;
use Mautic\LeadBundle\DataObject\LeadManipulator;
use Mautic\LeadBundle\Entity\CompanyLeadRepository;
use Mautic\LeadBundle\Entity\CompanyRepository;
use Mautic\LeadBundle\Entity\DoNotContactRepository;
use Mautic\LeadBundle\Entity\FrequencyRuleRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadCategoryRepository;
use Mautic\LeadBundle\Entity\LeadDeviceRepository;
use Mautic\LeadBundle\Entity\LeadEventLog;
use Mautic\LeadBundle\Entity\LeadEventLogRepository;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadListRepository;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\MergeRecordRepository;
use Mautic\LeadBundle\Entity\PointsChangeLogRepository;
use Mautic\LeadBundle\Entity\StagesChangeLogRepository;
use Mautic\LeadBundle\Entity\TagRepository;
use Mautic\LeadBundle\Entity\UtmTagRepository;
use Mautic\LeadBundle\Event\LeadEvent;
use Mautic\LeadBundle\Event\SaveBatchLeadsEvent;
use Mautic\LeadBundle\Exception\ImportFailedException;
use Mautic\LeadBundle\Field\FieldsWithUniqueIdentifier;
use Mautic\LeadBundle\LeadEvents;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\IpAddressModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\LeadBundle\Tests\Fixtures\Model\LeadModelStub;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\LeadBundle\Tracker\DeviceTracker;
use Mautic\PluginBundle\Helper\IntegrationHelper;
use Mautic\PointBundle\Entity\GroupContactScoreRepository;
use Mautic\StageBundle\Entity\Stage;
use Mautic\StageBundle\Entity\StageRepository;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Mautic\UserBundle\Security\Provider\UserProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\Event;

final class LeadModelTest extends \PHPUnit\Framework\TestCase
{
    private MockObject|RequestStack $requestStack;

    /**
     * @var MockObject&IntegrationHelper
     */
    private MockObject $integrationHelperMock;

    /**
     * @var MockObject&FieldModel
     */
    private MockObject $fieldModelMock;

    /**
     * @var MockObject&FieldsWithUniqueIdentifier
     */
    private MockObject $fieldsWithUniqueIdentifier;

    /**
     * @var MockObject&CompanyModel
     */
    private MockObject $companyModelMock;

    private ChannelListHelper $channelListHelperMock;

    /**
     * @var MockObject&CoreParametersHelper
     */
    private MockObject $coreParametersHelperMock;

    /**
     * @var MockObject&EmailValidator
     */
    private MockObject $emailValidatorMock;

    /**
     * @var MockObject&LeadRepository
     */
    private MockObject $leadRepositoryMock;

    /**
     * @var MockObject&CompanyLeadRepository
     */
    private MockObject $companyLeadRepositoryMock;

    /**
     * @var MockObject&StagesChangeLogRepository
     */
    private MockObject $stagesChangeLogRepositoryMock;

    /**
     * @var MockObject&StageRepository
     */
    private MockObject $stageRepositoryMock;

    /**
     * @var MockObject&UserHelper
     */
    private MockObject $userHelperMock;

    /**
     * @var MockObject&EventDispatcherInterface
     */
    private MockObject $dispatcherMock;

    /**
     * @var MockObject&EntityManager
     */
    private MockObject $entityManagerMock;

    private LeadModel $leadModel;

    /**
     * @var MockObject&Translator
     */
    private MockObject $translator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->requestStack             = new RequestStack([new Request()]);
        $this->integrationHelperMock            = $this->createMock(IntegrationHelper::class);
        $this->fieldModelMock                   = $this->createMock(FieldModel::class);
        $this->fieldsWithUniqueIdentifier       = $this->createMock(FieldsWithUniqueIdentifier::class);
        $this->companyModelMock                 = $this->createMock(CompanyModel::class);
        $this->channelListHelperMock            = new ChannelListHelper($this->createStub(EventDispatcherInterface::class), $this->createStub(Translator::class));
        $this->coreParametersHelperMock         = $this->createMock(CoreParametersHelper::class);
        $this->emailValidatorMock               = $this->createMock(EmailValidator::class);
        $this->leadRepositoryMock               = $this->createMock(LeadRepository::class);
        $this->companyLeadRepositoryMock        = $this->createMock(CompanyLeadRepository::class);
        $this->stagesChangeLogRepositoryMock    = $this->createMock(StagesChangeLogRepository::class);
        $this->stageRepositoryMock              = $this->createMock(StageRepository::class);
        $this->userHelperMock                   = $this->createMock(UserHelper::class);
        $this->dispatcherMock                   = $this->createMock(EventDispatcherInterface::class);
        $this->entityManagerMock                = $this->createMock(EntityManager::class);
        $this->translator                       = $this->createMock(Translator::class);
        $this->leadModel                        = new LeadModel(
            $this->requestStack,
            $this->createStub(IpLookupHelper::class),
            $this->createStub(PathsHelper::class),
            $this->integrationHelperMock,
            $this->fieldModelMock,
            $this->fieldsWithUniqueIdentifier,
            $this->createStub(ListModel::class),
            $this->createStub(FormFactory::class),
            $this->companyModelMock,
            $this->createStub(CategoryModel::class),
            $this->channelListHelperMock,
            $this->coreParametersHelperMock,
            $this->emailValidatorMock,
            $this->createStub(UserProvider::class),
            $this->createStub(ContactTracker::class),
            $this->createStub(DeviceTracker::class),
            $this->createStub(IpAddressModel::class),
            $this->entityManagerMock,
            $this->createStub(CorePermissions::class),
            $this->dispatcherMock,
            $this->createStub(UrlGeneratorInterface::class),
            $this->translator,
            $this->userHelperMock,
            $this->createStub(LoggerInterface::class),
            $this->leadRepositoryMock,
            $this->createStub(TagRepository::class), // $tagRepository
            $this->createStub(PointsChangeLogRepository::class), // $pointsChangeLogRepository
            $this->createStub(UtmTagRepository::class), // $utmTagRepository
            $this->createStub(LeadDeviceRepository::class), // $leadDeviceRepository
            $this->createStub(LeadEventLogRepository::class), // $leadEventLogRepository
            $this->createStub(FrequencyRuleRepository::class), // $frequencyRuleRepository
            $this->stagesChangeLogRepositoryMock,
            $this->createStub(LeadCategoryRepository::class), // $leadCategoryRepository
            $this->createStub(MergeRecordRepository::class), // $mergeRecordRepository
            $this->createStub(LeadListRepository::class), // $leadListRepository
            $this->createStub(GroupContactScoreRepository::class), // $groupContactScoreRepository
            $this->stageRepositoryMock,
            $this->createStub(UserRepository::class), // $userRepository
            $this->companyLeadRepositoryMock,
            $this->createStub(DoNotContactRepository::class), // $doNotContactRepository
            $this->createStub(StatRepository::class), // $statRepository
            $this->createStub(CompanyRepository::class), // $companyRepository
        );

        $this->setSecurity($this->leadModel);

        $this->companyModelMock->method('getCompanyLeadRepository')->willReturn($this->companyLeadRepositoryMock);
    }

    public function testIpLookupDoesNotAddCompanyIfConfiguredSo(): void
    {
        $this->mockGetLeadRepository();

        $entity    = new Lead();
        $ipAddress = new IpAddress('some.ip');

        $ipAddress->setIpDetails(['organization' => 'Doctors Without Borders']);

        $entity->addIpAddress($ipAddress);

        $this->coreParametersHelperMock->expects($this->exactly(2))->method('get')
            ->willReturnMap([
                ['anonymize_ip', false, false],
                ['ip_lookup_create_organization', false, false],
            ]);

        $this->setupFieldModelForIpLookupTest();
        $this->companyLeadRepositoryMock->expects($this->never())->method('getEntitiesByLead');
        $this->companyModelMock->expects($this->never())->method('getEntities');

        $this->leadModel->saveEntity($entity);

        $this->assertNull($entity->getCompany());
        $this->assertArrayNotHasKey('company', $entity->getUpdatedFields());
    }

    public function testIpLookupAddsCompanyIfDoesNotExistInEntity(): void
    {
        $this->mockGetLeadRepository();

        $companyFromIpLookup = 'Doctors Without Borders';
        $entity              = new Lead();
        $ipAddress           = new IpAddress('some.ip');

        $ipAddress->setIpDetails(['organization' => $companyFromIpLookup]);

        $entity->addIpAddress($ipAddress);

        $this->coreParametersHelperMock->expects($this->exactly(2))->method('get')
            ->willReturnMap([
                ['anonymize_ip', false, false],
                ['ip_lookup_create_organization', false, true],
            ]);

        $this->setupFieldModelForIpLookupTest();
        $this->companyLeadRepositoryMock->method('getEntitiesByLead')->willReturn([]);
        $this->companyModelMock
            ->method('fetchCompanyFields')
            ->willReturn([]);

        $this->leadModel->saveEntity($entity);

        $this->assertSame($companyFromIpLookup, $entity->getCompany());
        $this->assertSame($companyFromIpLookup, $entity->getUpdatedFields()['company']);
    }

    public function testIpLookupAddsCompanyIfExistsInEntity(): void
    {
        $this->mockGetLeadRepository();

        $companyFromIpLookup = 'Doctors Without Borders';
        $companyFromEntity   = 'Red Cross';
        $entity              = new Lead();
        $ipAddress           = new IpAddress('some.ip');

        $entity->setCompany($companyFromEntity);
        $ipAddress->setIpDetails(['organization' => $companyFromIpLookup]);

        $entity->addIpAddress($ipAddress);

        $this->coreParametersHelperMock->expects($this->once())->method('get')->with('anonymize_ip', false)->willReturn(false);
        $this->setupFieldModelForIpLookupTest();
        $this->companyLeadRepositoryMock->method('getEntitiesByLead')->willReturn([]);

        $this->leadModel->saveEntity($entity);

        $this->assertSame($companyFromEntity, $entity->getCompany());
        $this->assertArrayNotHasKey('company', $entity->getUpdatedFields());
    }

    public function testCheckForDuplicateContact(): void
    {
        $this->fieldModelMock->expects($this->once())
            ->method('getFieldList')
            ->with(false, false, ['isPublished' => true, 'object' => 'lead'])
            ->willReturn(['email' => 'Email', 'firstname' => 'First Name']);

        $this->fieldsWithUniqueIdentifier->expects($this->once())
            ->method('getFieldsWithUniqueIdentifier')
            ->willReturn(['email' => 'Email']);

        $this->fieldModelMock->expects($this->once())
            ->method('getEntities')
            ->willReturn($this->getFieldPaginatorFake());

        $mockLeadModel = $this->createMockLeadModelForDuplicateTest();

        $this->leadRepositoryMock->expects($this->once())
            ->method('getLeadsByUniqueFields')
            ->with(['email' => 'john@doe.com'], null)
            ->willReturn([]);

        // The availableLeadFields property should start empty.
        $this->assertEquals([], $mockLeadModel->getAvailableLeadFields());

        $contact = $mockLeadModel->checkForDuplicateContact(['email' => 'john@doe.com', 'firstname' => 'John']);
        $this->assertEquals(['email' => 'Email', 'firstname' => 'First Name'], $mockLeadModel->getAvailableLeadFields());
        $this->assertEquals('john@doe.com', $contact->getEmail());
        $this->assertEquals('John', $contact->getFirstname());
    }

    public function testCheckForDuplicateContactForOnlyPubliclyUpdatable(): void
    {
        $this->fieldModelMock->expects($this->once())
            ->method('getFieldList')
            ->with(false, false, ['isPublished' => true, 'object' => 'lead', 'isPubliclyUpdatable' => true])
            ->willReturn(['email' => 'Email']);

        $this->fieldsWithUniqueIdentifier->expects($this->once())
            ->method('getFieldsWithUniqueIdentifier')
            ->willReturn(['email' => 'Email']);

        $this->fieldModelMock->expects($this->once())
            ->method('getEntities')
            ->willReturn($this->getFieldPaginatorFake());

        /** @var LeadModel&MockObject $mockLeadModel */
        $mockLeadModel = $this->createMockLeadModelForDuplicateTest();

        $this->leadRepositoryMock->expects($this->once())
            ->method('getLeadsByUniqueFields')
            ->with(['email' => 'john@doe.com'], null)
            ->willReturn([]);

        // The availableLeadFields property should start empty.
        $this->assertEquals([], $mockLeadModel->getAvailableLeadFields());

        [$contact, $fields] = $mockLeadModel->checkForDuplicateContact(['email' => 'john@doe.com', 'firstname' => 'John'], true, true);
        $this->assertEquals(['email' => 'Email'], $mockLeadModel->getAvailableLeadFields());
        $this->assertEquals('john@doe.com', $contact->getEmail());
        $this->assertNull($contact->getFirstname());
        $this->assertEquals(['email' => 'john@doe.com'], $fields);
    }

    /**
     * Test that the Lead won't be set to the LeadEventLog if the Lead save fails.
     */
    public function testImportWillNotSetLeadToLeadEventLogWhenLeadSaveFails(): void
    {
        $leadEventLog  = new LeadEventLog();
        $mockLeadModel = $this->createMockLeadModelStub();
        $this->setupMockLeadModelForImport($mockLeadModel);

        $mockLeadModel->expects($this->once())->method('saveEntity')->willThrowException(new \Exception());
        $mockLeadModel->expects($this->once())->method('checkForDuplicateContact')->willReturn(new Lead());

        try {
            $mockLeadModel->import([], [], null, null, null, true, $leadEventLog);
        } catch (\Exception) {
            $this->assertNotInstanceOf(Lead::class, $leadEventLog->getLead());
        }
    }

    public function testImportThrowsExceptionWhenCreateNewIsFalseAndContactNotFound(): void
    {
        $mockLeadModel = $this->createMockLeadModelStub();
        $this->setupMockLeadModelForImport($mockLeadModel);
        ReflectionHelper::setValue($mockLeadModel, 'translator', $this->translator);

        $mockLeadModel->expects($this->never())->method('saveEntity');
        $mockLeadModel->expects($this->once())->method('checkForDuplicateContact')->willReturn(new Lead());

        $this->expectException(\Exception::class);
        $mockLeadModel->import([], [], null, null, null, true, null, null, false, false);
    }

    /**
     * Test that the Lead will be set to the LeadEventLog if the Lead save succeed.
     */
    public function testImportWillSetLeadToLeadEventLogWhenLeadSaveSucceed(): void
    {
        $leadEventLog = new LeadEventLog();
        $lead         = new Lead();

        $mockLeadModel = $this->createMockLeadModelStub();
        $this->setupMockLeadModelForImport($mockLeadModel);

        $mockLeadModel->expects($this->once())->method('checkForDuplicateContact')->willReturn($lead);

        try {
            $mockLeadModel->import([], [], null, null, null, true, $leadEventLog);
        } catch (\Exception) {
            $this->assertEquals($lead, $leadEventLog->getLead());
        }
    }

    /**
     * Test that the tags will be added to the lead from the csv file.
     */
    public function testImportWithTagsInCsvFile(): void
    {
        $mockLeadModel = $this->createMockLeadModelStub(['saveEntity', 'checkForDuplicateContact', 'modifyTags']);
        ReflectionHelper::setValue($mockLeadModel, 'leadFieldModel', $this->fieldModelMock);
        $this->setupMockLeadModelForImport($mockLeadModel);

        $mockLeadModel->expects($this->once())->method('checkForDuplicateContact')->willReturn(new Lead());
        $mockLeadModel->expects($this->once())->method('modifyTags')->willReturn(true);

        $mockLeadModel->import(['tag' => 'tags'], ['tag' => 'Test 1|Test 2|Test 3']);
    }

    /**
     * Test lead matching by ID.
     */
    public function testImportMatchLeadById(): void
    {
        $leadEventLog = new LeadEventLog();
        $lead         = new Lead();
        $lead->setId(21);

        $mockLeadModel = $this->createMockLeadModelStub(['saveEntity', 'getEntity']);
        ReflectionHelper::setValue($mockLeadModel, 'leadFieldModel', $this->fieldModelMock);
        $this->setupMockLeadModelForImport($mockLeadModel);

        $mockLeadModel->expects($this->once())->method('getEntity')->willReturn($lead);

        $merged = $mockLeadModel->import(['identifier' => 'id'], ['identifier' => '21'], null, null, null, true, $leadEventLog);
        $this->assertTrue($merged);
    }

    #[DataProvider('midnightTimeProvider')]
    public function testSharedFieldUpdateWritesMidnightHour(string $time): void
    {
        $lead = new Lead();
        $field = ['alias' => 'custom_time', 'type' => 'time', 'value' => '12:00:00'];
        $lead->setFields(['core' => ['custom_time' => $field]]);
        $this->leadModel->setFieldValues($lead, ['custom_time' => $time], false, false);
        $this->assertSame($time, $lead->getFields()['core']['custom_time']['value']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function midnightTimeProvider(): iterable
    {
        yield 'midnight hour' => ['00:30:00'];
        yield 'midnight' => ['00:00:00'];
    }

    #[DataProvider('invalidTimePlaceholderProvider')]
    public function testTimeUpdateStillIgnoresInvalidPlaceholders(string $time): void
    {
        $lead = new Lead();
        $field = ['alias' => 'custom_time', 'type' => 'time', 'value' => '12:00:00'];
        $lead->setFields(['core' => ['custom_time' => $field]]);
        $this->leadModel->setFieldValues($lead, ['custom_time' => $time], false, false);
        $this->assertSame('12:00:00', $lead->getFields()['core']['custom_time']['value']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTimePlaceholderProvider(): iterable
    {
        yield 'zero date placeholder' => ['0000-00-00'];
        yield 'zero datetime placeholder' => ['0000-00-00 00:00:00'];
        yield 'invalid midnight time' => ['00:99:99'];
    }

    #[DataProvider('transformedInvalidClockProvider')]
    public function testTransformedInvalidClockDoesNotOverwriteExistingTime(string $invalidTime): void
    {
        $lead = new Lead();
        $lead->setFields(['core' => ['custom_time' => ['alias' => 'custom_time', 'type' => 'time', 'value' => '12:00:00']]]);
        $values = \Mautic\LeadBundle\Helper\CustomFieldHelper::fieldsValuesTransformer(
            ['custom_time' => ['type' => 'time']],
            ['custom_time' => $invalidTime]
        );
        $this->leadModel->setFieldValues($lead, $values, false, false);
        $this->assertSame('12:00:00', $lead->getFields()['core']['custom_time']['value']);
    }

    #[DataProvider('transformedInvalidClockProvider')]
    public function testRequestSanitizerCannotNormalizeRolloverBeforeFieldUpdate(string $invalidTime): void
    {
        $sanitizer = new class() {
            use \Mautic\CoreBundle\Form\RequestTrait;
        };
        $values = ['custom_time' => $invalidTime];
        $sanitizer->cleanFields($values, ['alias' => 'custom_time', 'type' => 'time']);
        $lead = new Lead();
        $lead->setFields(['core' => ['custom_time' => ['alias' => 'custom_time', 'type' => 'time', 'value' => '12:00:00']]]);
        $this->leadModel->setFieldValues($lead, $values, false, false);
        $this->assertSame('12:00:00', $lead->getFields()['core']['custom_time']['value']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function transformedInvalidClockProvider(): iterable
    {
        yield 'zero datetime' => ['0000-00-00 00:00:00'];
        yield 'clock rollover' => ['24:00:00'];
        yield 'dated clock rollover' => ['2025-03-30 24:00:00'];
        yield 'spaced offset clock rollover' => ['2025-03-30 24:00:00 +00:00'];
        yield 'short offset clock rollover' => ['2025-03-30T24:00:00+02'];
        yield 'invalid local date' => ['2025-02-31 12:00:00'];
    }

    #[DataProvider('bulkTimeReplacements')]
    public function testOverwriteWithBlankCannotTurnRejectedTimeIntoAClear(mixed $value, string $expected, int $updates): void
    {
        $lead = new Lead();
        $lead->setFields(['core' => ['custom_time' => ['alias' => 'custom_time', 'type' => 'time', 'value' => '12:00:00']]]);
        $this->leadModel->setFieldValues($lead, ['custom_time' => $value], true, false);
        $this->assertSame($expected, $lead->getFields()['core']['custom_time']['value']);
    }

    #[DataProvider('bulkTimeReplacements')]
    public function testBulkTimeReplacementSkipsRejectedValuesAndReportsOnlyRealUpdates(mixed $value, string $expected, int $updates): void
    {
        $field = new LeadField();
        $field->setAlias('custom_time');
        $field->setType('time');
        $field->setObject('lead');
        $field->setIsPublished(true);
        $repository = $this->createMock(\Mautic\LeadBundle\Entity\LeadFieldRepository::class);
        $repository->method('findOneBy')->willReturn($field);
        $replace = new \Mautic\LeadBundle\Field\CustomFieldFindReplace($this->createStub(\Mautic\LeadBundle\Field\FieldList::class), $repository);
        $lead = new Lead();
        $lead->setFields(['core' => ['custom_time' => ['alias' => 'custom_time', 'type' => 'time', 'value' => '12:00:00']]]);
        $calls = 0;
        $updated = $replace->replace(
            new \Mautic\LeadBundle\Field\DTO\CustomFieldFindReplaceCriteria('lead', 'custom_time', '12:00:00', $value),
            [$lead],
            function (\Mautic\LeadBundle\Entity\CustomFieldEntityInterface $entity, array $values) use (&$calls): void {
                $this->assertInstanceOf(Lead::class, $entity);
                ++$calls;
                $this->leadModel->setFieldValues($entity, $values, true, false);
            },
        );
        $this->assertSame($updates, $calls);
        $this->assertCount($updates, $updated);
        $this->assertSame($expected, $lead->getFields()['core']['custom_time']['value']);
    }

    /** @return iterable<array{mixed, string, int}> */
    public static function bulkTimeReplacements(): iterable
    {
        yield ['24:00:00', '12:00:00', 0];
        yield ['tomorrow', '12:00:00', 0];
        yield ['tomorrow 00 days', '12:00:00', 0];
        yield [[], '12:00:00', 0];
        yield ['', '', 1];
        yield [null, '', 1];
        yield ['00:30', '00:30:00', 1];
        yield ['00:00:00', '00:00:00', 1];
        yield ['12:00', '12:00:00', 0];
    }

    public function testSetFieldValuesWithStage(): void
    {
        $lead = new Lead();
        $lead->setId(1);
        $lead->setFields(['all' => 'sth']);
        $stageMock = $this->createMock(Stage::class);
        $stageMock
            ->method('getId')
            ->willReturn(1);
        $data = ['stage' => $stageMock];

        $this->stagesChangeLogRepositoryMock->expects($this->once())
            ->method('getCurrentLeadStage')
            ->with($lead->getId())
            ->willReturn(null);

        $this->stageRepositoryMock->expects($this->once())
            ->method('findByIdOrName')
            ->with(1)
            ->willReturn($stageMock);

        $this->translator->expects($this->once())
            ->method('trans')
            ->with('mautic.stage.event.changed');

        $this->leadModel->setFieldValues($lead, $data, false, false);
    }

    public function testSetFieldValuesDoesNotReplaceZeroFromSocialCache(): void
    {
        $lead = new Lead();
        $lead->setFields([
            'core' => [
                'score' => ['alias' => 'score', 'type' => 'number', 'value' => 0],
            ],
        ]);

        $socialCache           = ['twitter' => ['profile' => ['profileHandle' => 999]]];
        $socialFeatureSettings = ['twitter' => ['leadFields' => ['profileHandle' => 'score']]];

        $this->integrationHelperMock->expects($this->once())
            ->method('getUserProfiles')
            ->willReturn([$socialCache, $socialFeatureSettings]);

        $this->leadModel->setFieldValues($lead, ['score' => 0], false, true);

        $this->assertEqualsWithDelta(0.0, $lead->getFieldValue('score'), PHP_FLOAT_EPSILON, 'A zero must not be overwritten from the social cache.');
    }

    public function testImportIsIgnoringContactWithNotFoundStage(): void
    {
        $lead = new Lead();
        $lead->setId(1);
        $data = ['stage' => 'not found'];

        $this->stagesChangeLogRepositoryMock->expects($this->once())
            ->method('getCurrentLeadStage')
            ->with($lead->getId())
            ->willReturn(null);

        $this->stageRepositoryMock->expects($this->once())
            ->method('findByIdOrName')
            ->with($data['stage'])
            ->willReturn(null);

        $this->translator->expects($this->once())
            ->method('trans')
            ->with('mautic.lead.import.stage.not.exists', ['%id%' => $data['stage']])
            ->willReturn('Stage not found');

        $this->expectException(ImportFailedException::class);

        $this->leadModel->setFieldValues($lead, $data, false, false);
    }

    public function testManipulatorIsLoggedOnlyOnce(): void
    {
        $this->mockGetLeadRepository();

        $contact     = $this->createMock(Lead::class);
        $manipulator = new LeadManipulator('lead', 'import', 333);

        $contact->expects($this->exactly(2))
            ->method('getIpAddresses')
            ->willReturn([]);

        $contact->expects($this->exactly(2))
            ->method('isNewlyCreated')
            ->willReturn(true);

        $contact->expects($this->exactly(2))
            ->method('getManipulator')
            ->willReturn($manipulator);

        $contact->expects($this->exactly(2))
            ->method('getUpdatedFields')
            ->willReturn([]);

        $contact->expects($this->once())
            ->method('addEventLog')
            ->with($this->callback(function (LeadEventLog $leadEventLog) use ($contact): true {
                $this->assertSame($contact, $leadEventLog->getLead());
                $this->assertSame('identified_contact', $leadEventLog->getAction());
                $this->assertSame('lead', $leadEventLog->getBundle());
                $this->assertSame('import', $leadEventLog->getObject());
                $this->assertSame(333, $leadEventLog->getObjectId());

                return true;
            }));

        $this->fieldModelMock->expects($this->exactly(1))
            ->method('getFieldListWithProperties')
            ->willReturn([]);

        $this->fieldModelMock->expects($this->once())
            ->method('getFieldList')
            ->willReturn([]);

        $this->leadModel->saveEntity($contact);
        $this->leadModel->saveEntity($contact);
    }

    public function testImportHtmlFields(): void
    {
        $this->mockGetLeadRepository();

        $fieldEntity = new LeadField();
        $fieldEntity->setAlias('custom_html_field');
        $fieldEntity->setLabel('Custom HTML Field');
        $fieldEntity->setType('html');
        $fieldEntity->setGroup('core');
        $fieldEntity->setObject('lead');

        $fields = ['custom_html_field' => 'custom_html_field'];
        $data   = ['custom_html_field' => '<html><head></head><body>Test</body></html>'];

        $this->userHelperMock->method('getUser')
            ->willReturn(new User());

        $this->fieldModelMock->method('getFieldList')
            ->willReturn([$fields]);

        $this->fieldModelMock->expects($this->atLeastOnce())
            ->method('getEntities')
            ->willReturn($this->getFieldPaginatorFake());

        $this->fieldModelMock->expects($this->once())
            ->method('getEntityByAlias')
            ->with('custom_html_field')
            ->willReturn($fieldEntity);

        $this->companyModelMock->expects($this->once())
            ->method('extractCompanyDataFromImport')
            ->willReturn([[], []]);

        $this->leadModel->import($fields, $data);
    }

    private function mockGetLeadRepository(): void
    {
        $this->entityManagerMock
            ->method('getRepository')
            ->willReturnMap(
                [
                    [Lead::class, $this->leadRepositoryMock],
                ]
            );
    }

    public function testModifiedCompanies(): void
    {
        $lead          = $this->getLead(1);
        $companies     = [];
        $leadCompanies = [];

        for ($i = 1; $i <= 4; ++$i) {
            $companies[] = $i;
        }

        // Imitate that companies with id 3 and 4 are already added to the lead
        for ($i = 3; $i <= 4; ++$i) {
            // Taking only company_id into consideration as only this is required in this case
            $leadCompanies[] = ['company_id' => $i];
        }

        $this->companyModelMock->expects($this->once())
            ->method('getCompanyLeadRepository')
            ->willReturn($this->companyLeadRepositoryMock);

        $this->companyLeadRepositoryMock->expects($this->once())
            ->method('getCompaniesByLeadId')
            ->with($lead->getId())
            ->willReturn($leadCompanies);

        $this->companyModelMock->expects($this->once())
            ->method('addLeadToCompany')
            ->with([$companies[0], $companies[1]], $lead);

        $this->leadModel->modifyCompanies($lead, $companies);
    }

    private function getLead(int $id): Lead
    {
        return new class($id) extends Lead {
            public function __construct(
                private readonly int $id,
            ) {
                parent::__construct();
            }

            public function getId(): int
            {
                return $this->id;
            }
        };
    }

    /**
     * @return Paginator<mixed[]>
     */
    private function getFieldPaginatorFake(): Paginator
    {
        return new class() extends Paginator {
            public function __construct()
            {
            }

            /**
             * @return \ArrayIterator<int,array{label: string, alias: string, isPublished: bool, id: int, object: string, group: string, type: string}>
             */
            public function getIterator()
            {
                return new \ArrayIterator([
                    4 => ['label' => 'Email', 'alias' => 'email', 'isPublished' => true, 'id' => 4, 'object' => 'lead', 'group' => 'basic', 'type' => 'email'],
                    5 => ['label' => 'First Name', 'alias' => 'firstname', 'isPublished' => true, 'id' => 5, 'object' => 'lead', 'group' => 'basic', 'type' => 'text'],
                ]);
            }
        };
    }

    public function testDispatchBatchEvent(): void
    {
        $leadsParams = [];
        for ($x = 0; $x < 2; ++$x) {
            $lead = new Lead();
            $lead->setEmail(sprintf('test%s@test.cz', $x));
            $leadsParams[] = ['entity' => $lead, 'isNew'=> true, 'event'=> null];
        }
        $action = 'post_batch_save';

        // Lead Model that provides access to dispatchBatchEvent
        $leadModel = new class($this->requestStack, $this->createStub(IpLookupHelper::class), $this->createStub(PathsHelper::class), $this->createStub(IntegrationHelper::class), $this->fieldModelMock, $this->fieldsWithUniqueIdentifier, $this->createStub(ListModel::class), $this->createStub(FormFactory::class), $this->companyModelMock, $this->createStub(CategoryModel::class), $this->channelListHelperMock, $this->coreParametersHelperMock, $this->emailValidatorMock, $this->createStub(UserProvider::class), $this->createStub(ContactTracker::class), $this->createStub(DeviceTracker::class), $this->createStub(IpAddressModel::class), $this->entityManagerMock, $this->createStub(CorePermissions::class), $this->dispatcherMock, $this->createStub(UrlGeneratorInterface::class), $this->translator, $this->userHelperMock, $this->createStub(LoggerInterface::class), $this->leadRepositoryMock, $this->createStub(TagRepository::class), $this->createStub(PointsChangeLogRepository::class), $this->createStub(UtmTagRepository::class), $this->createStub(LeadDeviceRepository::class), $this->createStub(LeadEventLogRepository::class), $this->createStub(FrequencyRuleRepository::class), $this->stagesChangeLogRepositoryMock, $this->createStub(LeadCategoryRepository::class), $this->createStub(MergeRecordRepository::class), $this->createStub(LeadListRepository::class), $this->createStub(GroupContactScoreRepository::class), $this->stageRepositoryMock, $this->createStub(UserRepository::class), $this->companyLeadRepositoryMock, $this->createStub(DoNotContactRepository::class), $this->createStub(StatRepository::class), $this->createStub(CompanyRepository::class)) extends LeadModel {
            /**
             * @param array<mixed> $leads
             */
            public function dispatchBatchEventForTest(string $action, array $leads): ?Event
            {
                return $this->dispatchBatchEvent($action, $leads);
            }
        };

        $leadEvent1 =  new LeadEvent($leadsParams[0]['entity'], $leadsParams[0]['isNew']);
        $leadEvent1->setEntityManager($this->entityManagerMock);

        $leadEvent2 =  new LeadEvent($leadsParams[1]['entity'], $leadsParams[1]['isNew']);
        $leadEvent2->setEntityManager($this->entityManagerMock);

        $event = new SaveBatchLeadsEvent([
            $leadEvent1,
            $leadEvent2,
        ]);

        $this->dispatcherMock->expects($this->once())
            ->method('hasListeners')
            ->with(LeadEvents::LEAD_POST_BATCH_SAVE)
            ->willReturn(true);
        $this->dispatcherMock->expects($this->once())
            ->method('dispatch')
            ->with($event, LeadEvents::LEAD_POST_BATCH_SAVE)
            ->willReturn($event);

        $leadModel->dispatchBatchEventForTest($action, $leadsParams);
    }

    private function setSecurity(LeadModel $companyModel): void
    {
        $security = $this->createMock(CorePermissions::class);
        $security->method('hasEntityAccess')
            ->willReturn(true);
        $security->method('isGranted')
            ->willReturn(true);

        $reflection = new \ReflectionClass($companyModel);
        $property   = $reflection->getProperty('security');
        $property->setValue($companyModel, $security);
    }

    /**
     * Creates and configures a mock UserHelper with a User.
     */
    private function createMockUserHelper(): UserHelper&MockObject
    {
        /** @var UserHelper&MockObject $mockUserModel */
        $mockUserModel = $this->createMock(UserHelper::class);
        $mockUserModel->method('getUser')->willReturn(new User());

        return $mockUserModel;
    }

    /**
     * Creates and configures a mock LeadModelStub with common setup.
     *
     * @param array<string> $methods
     */
    private function createMockLeadModelStub(array $methods = ['saveEntity', 'checkForDuplicateContact']): MockObject
    {
        $mockLeadModel = $this->getMockBuilder(LeadModelStub::class)
            ->disableOriginalConstructor()
            ->onlyMethods($methods)
            ->getMock();

        $mockLeadModel->setUserHelper($this->createMockUserHelper());
        $this->setSecurity($mockLeadModel);

        return $mockLeadModel;
    }

    /**
     * Creates and configures a mock CompanyModel for import tests.
     */
    private function createMockCompanyModelForImport(): MockObject
    {
        $mockCompanyModel = $this->getMockBuilder(CompanyModel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['extractCompanyDataFromImport'])
            ->getMock();

        $mockCompanyModel->expects($this->once())
            ->method('extractCompanyDataFromImport')
            ->willReturn([[], []]);

        return $mockCompanyModel;
    }

    /**
     * Sets up common properties for a mock LeadModel used in import tests.
     */
    private function setupMockLeadModelForImport(MockObject $mockLeadModel): void
    {
        $mockCompanyModel = $this->createMockCompanyModelForImport();

        ReflectionHelper::setValue($mockLeadModel, 'companyModel', $mockCompanyModel);
        ReflectionHelper::setValue($mockLeadModel, 'leadFields', [
            ['alias' => 'email', 'type' => 'email', 'defaultValue' => ''],
        ]);
    }

    /**
     * Creates a mock LeadModel for duplicate contact tests.
     */
    private function createMockLeadModelForDuplicateTest(): MockObject
    {
        $mockLeadModel = $this->getMockBuilder(LeadModel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getRepository'])
            ->getMock();

        $mockLeadModel->expects($this->once())
            ->method('getRepository')
            ->willReturn($this->leadRepositoryMock);

        ReflectionHelper::setValue($mockLeadModel, 'leadFieldModel', $this->fieldModelMock);
        ReflectionHelper::setValue($mockLeadModel, 'fieldsWithUniqueIdentifier', $this->fieldsWithUniqueIdentifier);

        return $mockLeadModel;
    }

    /**
     * Test that email validation is triggered for invalid values like 0, "0".
     */
    #[DataProvider('emailValidationDuringImportProvider')]
    public function testEmailValidationDuringImport(
        mixed $emailValue,
        bool $shouldValidate,
        bool $shouldThrowException,
    ): void {
        $this->mockGetLeadRepository();

        $emailField = new LeadField();
        $emailField->setAlias('email');
        $emailField->setLabel('Email');
        $emailField->setType('email');
        $emailField->setGroup('core');
        $emailField->setObject('lead');

        $fields = ['email' => 'email'];
        $data   = ['email' => $emailValue];

        $this->fieldsWithUniqueIdentifier->method('getFieldsWithUniqueIdentifier')
            ->willReturn(['email' => 'Email']);
        $this->fieldModelMock->method('getFieldListWithProperties')
            ->willReturn([]);

        $this->userHelperMock->method('getUser')
            ->willReturn(new User());

        $this->fieldModelMock->method('getFieldList')
            ->willReturn([]);

        $this->fieldModelMock->expects($this->atLeastOnce())
            ->method('getEntities')
            ->willReturn($this->getFieldPaginatorFake());

        $this->companyModelMock->method('extractCompanyDataFromImport')
            ->willReturn([[], []]);

        if ($shouldValidate) {
            $this->emailValidatorMock->expects($this->once())
                ->method('validate')
                ->with($emailValue, false)
                ->willThrowException(new \Exception('Invalid email address'));
        } else {
            $this->emailValidatorMock->expects($this->never())
                ->method('validate');
        }

        if ($shouldThrowException) {
            $this->expectException(\Exception::class);
            $this->expectExceptionMessage('email: Invalid email address');
        }

        $this->leadModel->import($fields, $data);
    }

    /**
     * Data provider for email validation during import test.
     *
     * @return array<string, array{emailValue: mixed, shouldValidate: bool, shouldThrowException: bool}>
     */
    public static function emailValidationDuringImportProvider(): array
    {
        return [
            'integer zero should be validated and rejected' => [
                'emailValue'           => 0,
                'shouldValidate'       => true,
                'shouldThrowException' => true,
            ],
            'boolean false filtered by getCleanedFieldData before validation' => [
                'emailValue'           => false,
                'shouldValidate'       => false,
                'shouldThrowException' => false,
            ],
            'string zero should be validated and rejected' => [
                'emailValue'           => '0',
                'shouldValidate'       => true,
                'shouldThrowException' => true,
            ],
            'empty string should skip validation' => [
                'emailValue'           => '',
                'shouldValidate'       => false,
                'shouldThrowException' => false,
            ],
            'null should skip validation' => [
                'emailValue'           => null,
                'shouldValidate'       => false,
                'shouldThrowException' => false,
            ],
        ];
    }

    /**
     * Sets up common field model mocks for IP lookup tests.
     */
    private function setupFieldModelForIpLookupTest(): void
    {
        $this->fieldModelMock->method('getFieldListWithProperties')->willReturn([]);
        $this->fieldModelMock->method('getFieldList')->willReturn([]);
    }
}
