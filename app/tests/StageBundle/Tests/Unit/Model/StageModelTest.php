<?php

declare(strict_types=1);

namespace Mautic\StageBundle\Tests\Unit\Model;

use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\StageBundle\Entity\Stage;
use Mautic\StageBundle\Model\StageModel;
use PHPUnit\Framework\TestCase;

final class StageModelTest extends TestCase
{
    public function testContactCountsPreserveStageIdsAndPaginationArguments(): void
    {
        $firstStage = new Stage();
        ReflectionHelper::setEntityId($firstStage, 12);
        $secondStage = new Stage();
        ReflectionHelper::setEntityId($secondStage, 34);

        $paginator = new class([[0 => $firstStage, 'contactCount' => '2'], [0 => $secondStage, 'contactCount' => '0']]) extends \ArrayIterator {
            public function count(): int
            {
                return 25;
            }
        };

        $model = $this->getMockBuilder(StageModel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getEntities'])
            ->getMock();
        $model->expects($this->once())
            ->method('getEntities')
            ->with(['start' => 10, 'limit' => 2, 'withContactCount' => true])
            ->willReturn($paginator);

        $this->assertSame([[$firstStage, $secondStage], [12 => 2, 34 => 0], 25], $model->getEntitiesWithContactCounts(['start' => 10, 'limit' => 2]));
    }

    public function testContactCountsReturnEmptyResultsWhenThereAreNoStages(): void
    {
        $model = $this->getMockBuilder(StageModel::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['getEntities'])
            ->getMock();
        $model->expects($this->once())
            ->method('getEntities')
            ->with(['withContactCount' => true])
            ->willReturn(new \ArrayIterator());

        $this->assertSame([[], [], 0], $model->getEntitiesWithContactCounts());
    }
}
