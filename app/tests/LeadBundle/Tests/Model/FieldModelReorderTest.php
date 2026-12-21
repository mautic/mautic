<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Model;

use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Doctrine\Helper\ColumnSchemaHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\LeadBundle\Entity\LeadField;
use Mautic\LeadBundle\Entity\LeadFieldRepository;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Field\CustomFieldColumn;
use Mautic\LeadBundle\Field\LeadFieldDeleter;
use Mautic\LeadBundle\Field\LeadFieldSaver;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\ListModel;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class FieldModelReorderTest extends TestCase
{
    public function testReorderFieldsByListWithStringIds(): void
    {
        $firstField = new LeadField();
        ReflectionHelper::setEntityId($firstField, 7);

        $secondField = new LeadField();
        ReflectionHelper::setEntityId($secondField, 42);

        $unlistedField = new LeadField();
        ReflectionHelper::setEntityId($unlistedField, 99);
        $unlistedField->setOrder(5);

        $leadFieldRepository = $this->createStub(LeadFieldRepository::class);
        $leadFieldRepository->method('findBy')->willReturn([$firstField, $secondField, $unlistedField]);

        $fieldModel = new FieldModel(
            $this->createStub(ColumnSchemaHelper::class),
            $this->createStub(ListModel::class),
            $this->createStub(CustomFieldColumn::class),
            $leadFieldRepository,
            $this->createStub(LeadFieldSaver::class),
            $this->createStub(LeadFieldDeleter::class),
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(CorePermissions::class),
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            $this->createStub(Translator::class),
            $this->createStub(UserHelper::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(CoreParametersHelper::class),
            $this->createStub(LeadRepository::class),
        );

        $fieldModel->reorderFieldsByList(['42', '7'], 10);

        $this->assertSame(10, $secondField->getOrder());
        $this->assertSame(11, $firstField->getOrder());
        $this->assertSame(5, $unlistedField->getOrder());
    }
}
