<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Model;

use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Entity\TagRepository;
use Mautic\LeadBundle\Model\TagModel;
use PHPUnit\Framework\Attributes\DataProvider;

final class TagModelFunctionalTest extends MauticMysqlTestCase
{
    #[DataProvider('campaignConditionFormats')]
    public function testMergeIntoNumericNamePreservesCampaignConditionReferences(string $format): void
    {
        $collision = new Tag('unrelated-tag');
        $this->em->persist($collision);
        $this->em->flush();
        $primary = new Tag((string) $collision->getId());
        $secondary = new Tag('merged-tag');
        $campaign = new Campaign();
        $campaign->setName('Tag merge regression');
        $this->em->persist($primary);
        $this->em->persist($secondary);
        $this->em->persist($campaign);
        $this->em->flush();
        $primaryId = $primary->getId();
        $secondaryId = $secondary->getId();
        $paddedSecondaryId = str_pad((string) $secondaryId, strlen((string) $secondaryId) + 2, '0', STR_PAD_LEFT);
        $properties = match ($format) {
            'names' => ['tags' => [$secondary->getTag()]],
            'marked names' => ['tags' => [$secondary->getTag()], 'tags_format' => TagRepository::CAMPAIGN_TAG_NAMES],
            'ids' => ['tags' => [$secondaryId], 'tags_format' => TagRepository::CAMPAIGN_TAG_IDS],
            'padded ids' => ['tags' => [$paddedSecondaryId], 'tags_format' => TagRepository::CAMPAIGN_TAG_IDS],
            'mixed ids' => ['tags' => [$secondaryId, $paddedSecondaryId], 'tags_format' => TagRepository::CAMPAIGN_TAG_IDS],
            'nested padded ids' => ['properties' => ['tags' => [$paddedSecondaryId], 'other' => 'preserved']],
            'nested mixed ids' => ['properties' => ['tags' => [$secondaryId, $paddedSecondaryId], 'other' => 'preserved']],
            'nested ids' => ['properties' => ['tags' => [$secondaryId], 'other' => 'preserved']],
            'nested names' => ['properties' => ['tags' => [$secondary->getTag()], 'tags_format' => TagRepository::CAMPAIGN_TAG_NAMES]],
            'both' => ['tags' => [$secondary->getTag()], 'properties' => ['tags' => [$secondaryId]]],
            'cleared' => ['tags' => [], 'tags_format' => TagRepository::CAMPAIGN_TAG_NAMES, 'properties' => ['tags' => [$secondaryId]]],
            default => throw new \InvalidArgumentException('Unknown tag format: '.$format),
        };
        $event = new Event();
        $event->setCampaign($campaign);
        $event->setName('Has merged tag');
        $event->setType('lead.tags');
        $event->setEventType('condition');
        $event->setProperties($properties);
        $this->em->persist($event);
        $this->em->flush();
        $eventId = $event->getId();
        $primaryName = $primary->getTag();

        self::getContainer()->get(TagModel::class)->tagMerge($primary, $secondary);
        $this->em->clear();

        $event = $this->em->find(Event::class, $eventId);
        $this->assertInstanceOf(Event::class, $event);
        $properties = $event->getProperties();
        $repository = self::getContainer()->get(TagRepository::class);
        $this->assertSame('cleared' === $format ? [] : [$primaryName], $repository->getCampaignEventTagNames($properties));
        if (isset($properties['properties']['tags']) && 'nested names' !== $format) {
            $this->assertSame([$primaryId], $properties['properties']['tags']);
        }
        if (in_array($format, ['nested ids', 'nested padded ids', 'nested mixed ids'], true)) {
            $this->assertSame('preserved', $properties['properties']['other']);
        }
        if (in_array($format, ['names', 'marked names', 'both'], true)) {
            $this->assertSame(TagRepository::CAMPAIGN_TAG_NAMES, $properties['tags_format']);
        }
        if (in_array($format, ['ids', 'padded ids', 'mixed ids'], true)) {
            $this->assertSame([$primaryId], $properties['tags']);
        }
        $this->assertNotInstanceOf(Tag::class, $this->em->find(Tag::class, $secondaryId));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function campaignConditionFormats(): iterable
    {
        foreach (['names', 'marked names', 'ids', 'nested ids', 'nested names', 'both', 'cleared', 'padded ids', 'mixed ids', 'nested padded ids', 'nested mixed ids'] as $format) {
            yield $format => [$format];
        }
    }

    public function testDeleteOrphanTags(): void
    {
        /** @var TagModel $model */
        $model = self::getContainer()->get(TagModel::class);

        $tags = [
            'tag1',
            'tag2',
            'tag3',
            'tag4',
        ];

        foreach ($tags as $tagName) {
            $tag = new Tag();
            $tag->setTag($tagName);
            $model->saveEntity($tag);
        }

        /** @var TagRepository $tagRepository */
        $tagRepository = $model->getRepository();
        $count         = $tagRepository->count([]);
        $this->assertSame(4, $count);

        $tagRepository->deleteOrphans();
        $count = $tagRepository->count([]);
        $this->assertSame(0, $count);
    }
}
