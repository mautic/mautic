<?php

declare(strict_types=1);

namespace Mautic\CampaignBundle\Tests\Model;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\CampaignRepository;
use Mautic\CampaignBundle\Entity\EventRepository;
use Mautic\CampaignBundle\Entity\LeadRepository;
use Mautic\CampaignBundle\EventCollector\EventCollector;
use Mautic\CampaignBundle\Membership\MembershipBuilder;
use Mautic\CampaignBundle\Model\CampaignModel;
use Mautic\CoreBundle\Doctrine\Provider\GeneratedColumnsProviderInterface;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Test\ReflectionHelper;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\FormBundle\Entity\FormRepository;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

#[AllowMockObjectsWithoutExpectations]
final class CampaignModelTransactionalTest extends TestCase
{
    /**
     * @var \PHPUnit\Framework\MockObject\MockObject&\Mautic\CampaignBundle\Entity\CampaignRepository
     */
    private MockObject $campaignRepositoryMock;

    private MockObject $campaignModel;

    protected function setUp(): void
    {
        $this->campaignRepositoryMock = $this->createMock(CampaignRepository::class);
        $this->campaignRepositoryMock->method('setCurrentUser')
            ->willReturnSelf();

        $entityManagerMock = $this->createMock(EntityManager::class);
        $entityManagerMock->method('getConnection')
            ->willReturn($this->createStub(Connection::class));

        $userHelperMock = $this->createMock(UserHelper::class);

        $this->campaignModel = $this->getMockBuilder(CampaignModel::class)
            ->setConstructorArgs([
                $this->createStub(ListModel::class),
                $this->createStub(EventCollector::class),
                $this->createStub(MembershipBuilder::class),
                $this->createStub(ContactTracker::class),
                $this->createStub(GeneratedColumnsProviderInterface::class),
                $entityManagerMock,
                $this->createStub(CorePermissions::class),
                $this->createStub(EventDispatcherInterface::class),
                $this->createStub(UrlGeneratorInterface::class),
                $this->createStub(Translator::class),
                $userHelperMock,
                $this->createStub(LoggerInterface::class),
                $this->createStub(CoreParametersHelper::class),
                $this->campaignRepositoryMock,
                $this->createStub(EventRepository::class),
                $this->createStub(LeadRepository::class),
                $this->createStub(StatRepository::class),
                $this->createStub(FormRepository::class),
            ])
            ->onlyMethods(['saveEntity'])
            ->getMock();
    }

    /**
     * Helper function to build a campaign and the repository data for unpublish tests.
     *
     * @param int  $campaignId  The campaign ID to use
     * @param int  $version     The campaign version to use
     * @param bool $isPublished The current published state
     */
    private function createCampaignForUnpublish(
        int $campaignId = 5,
        int $version = 1,
        bool $isPublished = true,
    ): Campaign {
        $campaign   = new Campaign();
        ReflectionHelper::setEntityId($campaign, $campaignId);
        $campaign->setVersion($version);
        $campaign->setIsPublished($isPublished);

        $this->campaignRepositoryMock->expects($this->once())
            ->method('getCampaignPublishAndVersionData')
            ->with($campaignId)
            ->willReturn([
                'is_published' => $isPublished ? 1 : 0,
                'version'      => $version,
            ]);

        return $campaign;
    }

    public function testTransactionalCampaignUnPublish(): void
    {
        $campaignMock = $this->createCampaignForUnpublish();

        // Saving the entity
        $this->campaignModel->expects($this->once())
            ->method('saveEntity')
            ->with($campaignMock);

        $this->campaignModel->transactionalCampaignUnPublish($campaignMock);

        $this->assertFalse($campaignMock->getIsPublished());
        $this->assertTrue($campaignMock->isMarkedForVersionIncrement());
    }

    public function testTransactionalCampaignUnPublishWithException(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Database error');

        $campaignMock = $this->createCampaignForUnpublish();

        // Saving the entity throws an exception
        $this->campaignModel->expects($this->once())
            ->method('saveEntity')
            ->with($campaignMock)
            ->willThrowException(new \Exception('Database error'));

        $this->campaignModel->transactionalCampaignUnPublish($campaignMock);
    }
}
