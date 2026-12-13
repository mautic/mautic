<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Field;

use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadFieldRepository;
use Mautic\LeadBundle\Exception\NoListenerException;
use Mautic\LeadBundle\Field\Dispatcher\FieldDeleteDispatcher;
use Mautic\LeadBundle\Field\LeadFieldDeleter;
use Mautic\LeadBundle\Field\Settings\BackgroundSettings;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

#[AllowMockObjectsWithoutExpectations]
final class LeadFieldDeleterTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\LeadBundle\Entity\LeadFieldRepository
     */
    private MockObject $leadFieldRepositoryMock;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\LeadBundle\Field\Dispatcher\FieldDeleteDispatcher
     */
    private MockObject $fieldDeleteDispatcherMock;

    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\LeadBundle\Field\Settings\BackgroundSettings
     */
    private MockObject $backgroundSettingsMock;

    private LeadFieldDeleter $leadFieldDeleter;

    protected function setUp(): void
    {
        $this->leadFieldRepositoryMock   = $this->createMock(LeadFieldRepository::class);
        $this->fieldDeleteDispatcherMock = $this->createMock(FieldDeleteDispatcher::class);
        $this->backgroundSettingsMock    = $this->createMock(BackgroundSettings::class);
        $this->leadFieldDeleter          = new LeadFieldDeleter(
            $this->leadFieldRepositoryMock,
            $this->fieldDeleteDispatcherMock,
            $this->createStub(UserHelper::class),
            $this->backgroundSettingsMock,
        );
    }

    public function testDeleteLeadFieldEntityNoBackground(): void
    {
        $leadField = new LeadField();
        $this->backgroundSettingsMock
            ->expects($this->once())
            ->method('shouldProcessColumnChangeInBackground')
            ->willReturn(true);
        $this->leadFieldRepositoryMock
            ->expects($this->never())
            ->method('deleteEntity');
        $this->leadFieldDeleter->deleteLeadFieldEntity($leadField);
    }

    public function testDeleteLeadFieldEntityInBackground(): void
    {
        $leadField = new LeadField();
        $this->backgroundSettingsMock
            ->expects($this->once())
            ->method('shouldProcessColumnChangeInBackground')
            ->willReturn(true);
        $this->leadFieldRepositoryMock
            ->expects($this->once())
            ->method('deleteEntity')
            ->with($leadField);
        $this->fieldDeleteDispatcherMock
            ->expects($this->once())
            ->method('dispatchPostDeleteEvent')
            ->with($leadField)
            ->willThrowException(new NoListenerException());
        $this->leadFieldDeleter->deleteLeadFieldEntity($leadField, true);
    }
}
