<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Entity;

use Mautic\CoreBundle\Test\Doctrine\RepositoryConfiguratorTrait;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Entity\TagRepository;
use PHPUnit\Framework\Attributes\DataProvider;

final class TagRepositoryTest extends \PHPUnit\Framework\TestCase
{
    use RepositoryConfiguratorTrait;

    /**
     * @param array<string, mixed> $properties
     * @param list<string>         $expected
     */
    #[DataProvider('campaignTagNames')]
    public function testCampaignTagNamesPreserveHistoricalRuntimeValues(array $properties, array $expected): void
    {
        $repository = $this->getMockBuilder(TagRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy'])
            ->getMock();
        $repository->expects($this->never())->method('findBy');

        $this->assertSame($expected, $repository->getCampaignEventTagNames($properties));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>}>
     */
    public static function campaignTagNames(): iterable
    {
        yield 'unmarked numeric names' => [['tags' => ['12', '0012', '1e2', '0', '-12']], ['12', '0012', '1e2', '0', '-12']];
        yield 'mixed names and sparse keys' => [['tags' => [3 => '12', 8 => 'ordinary']], ['12', 'ordinary']];
        yield 'marked names' => [['tags' => ['12'], 'tags_format' => TagRepository::CAMPAIGN_TAG_NAMES], ['12']];
        yield 'deeper nested marked names' => [['properties' => ['properties' => ['tags' => ['12'], 'tags_format' => TagRepository::CAMPAIGN_TAG_NAMES]]], ['12']];
        yield 'nested marked names' => [['properties' => ['tags' => ['12'], 'tags_format' => TagRepository::CAMPAIGN_TAG_NAMES]], ['12']];
        yield 'marked names clear overrides nested IDs' => [['tags' => [], 'tags_format' => TagRepository::CAMPAIGN_TAG_NAMES, 'properties' => ['tags' => ['12']]], []];
        yield 'marked IDs clear overrides nested IDs' => [['tags' => [], 'tags_format' => TagRepository::CAMPAIGN_TAG_IDS, 'properties' => ['tags' => ['12']]], []];
        yield 'top-level names override nested IDs' => [['tags' => ['historical'], 'properties' => ['tags' => ['12']]], ['historical']];
        yield 'no selection' => [[], []];
    }

    /**
     * @param array<string, mixed> $properties
     */
    #[DataProvider('campaignTagIdFormats')]
    public function testCampaignTagIdsResolveWithoutDroppingSelections(array $properties): void
    {
        $tag = $this->createStub(Tag::class);
        $tag->method('getId')->willReturn(12);
        $tag->method('getTag')->willReturn('34');
        $repository = $this->getMockBuilder(TagRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy'])
            ->getMock();
        $repository->expects($this->once())->method('findBy')->with(['id' => ['12']])->willReturn([$tag]);

        $this->assertSame(['34'], $repository->getCampaignEventTagNames($properties));
    }

    /**
     * @param array<string, mixed> $properties
     */
    #[DataProvider('campaignTagIdFormats')]
    public function testMissingCampaignTagIdsDoNotFallBackToNumericNames(array $properties): void
    {
        $repository = $this->getMockBuilder(TagRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy'])
            ->getMock();
        $repository->expects($this->once())->method('findBy')->with(['id' => ['12']])->willReturn([]);

        $this->assertSame([], $repository->getCampaignEventTagNames($properties));
    }

    public function testUnknownCampaignTagFormatRequiresReview(): void
    {
        $repository = $this->getMockBuilder(TagRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy'])
            ->getMock();
        $repository->expects($this->never())->method('findBy');

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Unknown campaign tag format');
        $repository->getCampaignEventTagNames(['tags' => ['12'], 'tags_format' => 'unknown']);
    }

    public function testPartiallyResolvedCampaignTagIdsKeepOnlyExistingTags(): void
    {
        $tag = $this->createStub(Tag::class);
        $tag->method('getId')->willReturn(12);
        $tag->method('getTag')->willReturn('resolved');
        $repository = $this->getMockBuilder(TagRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy'])
            ->getMock();
        $repository->expects($this->once())->method('findBy')->with(['id' => ['12', '13']])->willReturn([$tag]);

        $this->assertSame(['resolved'], $repository->getCampaignEventTagNames(['tags' => ['12', '13'], 'tags_format' => TagRepository::CAMPAIGN_TAG_IDS]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function campaignTagIdFormats(): iterable
    {
        yield 'explicit IDs' => [['tags' => ['12'], 'tags_format' => TagRepository::CAMPAIGN_TAG_IDS]];
        yield 'legacy nested IDs' => [['properties' => ['tags' => ['12']]]];
        yield 'unmarked empty falls back to legacy IDs' => [['tags' => [], 'properties' => ['tags' => ['12']]]];
    }

    public function testGetTagByNameOrCreateNewOneWithSomeExistingTag(): void
    {
        $fetchedEntity = new Tag('sometag');

        $mockRepository = $this->getMockBuilder(TagRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOneBy'])
            ->getMock();

        $mockRepository->expects($this->once())
            ->method('findOneBy')
            ->with(['tag' => 'sometag'])
            ->willReturn($fetchedEntity);

        $this->assertSame($fetchedEntity, $mockRepository->getTagByNameOrCreateNewOne('sometag'));
    }

    public function testGetTagByNameOrCreateNewOneWithSomeNewTag(): void
    {
        $mockRepository = $this->getMockBuilder(TagRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOneBy'])
            ->getMock();

        $mockRepository->expects($this->once())
            ->method('findOneBy')
            ->with(['tag' => 'sometag'])
            ->willReturn(null);

        $newEntity = $mockRepository->getTagByNameOrCreateNewOne('sometag');

        $this->assertSame('sometag', $newEntity->getTag());
        $this->assertNull($newEntity->getId());
    }

    public function testGetTagByNameOrCreateNewOneInputFilter(): void
    {
        $fetchedEntity = new Tag('hello" world');

        $mockRepository = $this->getMockBuilder(TagRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findOneBy'])
            ->getMock();

        $mockRepository->expects($this->once())
            ->method('findOneBy')
            ->with(['tag' => 'hello" world'])
            ->willReturn($fetchedEntity);

        $this->assertSame($fetchedEntity, $mockRepository->getTagByNameOrCreateNewOne('hello" world'));
    }

    public function testRemoveMinusFromTags(): void
    {
        $repository = $this->configureRepository(Tag::class);

        $tags = [
            'sometag1',
            '-sometag2',
            'sometag3',
            '-sometag4',
        ];

        $expected = [
            'sometag1',
            'sometag2',
            'sometag3',
            'sometag4',
        ];

        $this->assertSame($expected, $repository->removeMinusFromTags($tags));
    }
}
