<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Form\Type;

use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Entity\TagRepository;
use Mautic\LeadBundle\Form\Type\CampaignEventLeadTagsType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class CampaignEventLeadTagsTypeTest extends TestCase
{
    /**
     * @param array<string, mixed>              $properties
     * @param list<string>                      $expectedIds
     * @param list<array<string, list<string>>> $expectedQueries
     */
    #[DataProvider('persistedSelections')]
    public function testPreSetDataResolvesOnlyTheIntendedTags(array $properties, array $expectedIds, array $expectedQueries): void
    {
        $tags = [];
        foreach ([7 => 'legacy', 123 => 'unrelated', 456 => '123', 888 => '999'] as $id => $name) {
            $tag = $this->createStub(Tag::class);
            $tag->method('getId')->willReturn($id);
            $tag->method('getTag')->willReturn($name);
            $tags[] = $tag;
        }

        $repository = $this->getMockBuilder(TagRepository::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['findBy', 'findOneBy'])
            ->getMock();
        $repository->expects($this->never())->method('findOneBy');
        $queries = [];
        $repository->expects($this->exactly(count($expectedQueries)))->method('findBy')
            ->willReturnCallback(static function (array $criteria) use ($tags, &$queries): array {
                $queries[] = $criteria;

                return array_values(array_filter($tags, static function (Tag $tag) use ($criteria): bool {
                    if (isset($criteria['id'])) {
                        return in_array((string) $tag->getId(), $criteria['id'], true);
                    }

                    return in_array($tag->getTag(), $criteria['tag'], true);
                }));
            });

        $listeners = [];
        $builder = $this->createMock(FormBuilderInterface::class);
        $builder->method('addEventListener')->willReturnCallback(static function (string $eventName, callable $listener) use (&$listeners, $builder): FormBuilderInterface {
            $listeners[$eventName] = $listener;

            return $builder;
        });
        $type = new CampaignEventLeadTagsType($this->createStub(TranslatorInterface::class), $repository);
        $type->buildForm($builder, []);
        $event = new FormEvent($this->createStub(FormInterface::class), $properties);

        $listeners[FormEvents::PRE_SET_DATA]($event);

        $this->assertSame($expectedIds, $event->getData()['tags']);
        $this->assertSame($expectedQueries, $queries);
        if (isset($properties['properties'])) {
            $this->assertSame($properties['properties'], $event->getData()['properties']);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<string>, list<array<string, list<string>>>}>
     */
    public static function persistedSelections(): iterable
    {
        yield 'unmarked empty recovers nested ID 7' => [
            ['tags' => [], 'properties' => ['tags' => ['7']]], ['7'],
            [['id' => ['7']], ['tag' => ['legacy']]],
        ];
        yield 'marked names empty remains empty' => [
            ['tags' => [], 'tags_format' => TagRepository::CAMPAIGN_TAG_NAMES, 'properties' => ['tags' => ['7']]], [], [],
        ];
        yield 'marked IDs empty remains empty' => [
            ['tags' => [], 'tags_format' => TagRepository::CAMPAIGN_TAG_IDS, 'properties' => ['tags' => ['7']]], [], [],
        ];
        yield 'unmarked numeric name selects its own tag' => [
            ['tags' => ['123']], ['456'], [['tag' => ['123']]],
        ];
        yield 'missing numeric name never selects its ID collision' => [
            ['tags' => ['7']], [], [['tag' => ['7']]],
        ];
        yield 'deleted legacy ID never selects its numeric name collision' => [
            ['properties' => ['tags' => ['999']]], [], [['id' => ['999']]],
        ];
        yield 'deleted explicit ID never selects its numeric name collision' => [
            ['tags' => ['999'], 'tags_format' => TagRepository::CAMPAIGN_TAG_IDS], [], [['id' => ['999']]],
        ];
        yield 'partial legacy deletion retains the surviving selection' => [
            ['tags' => [], 'properties' => ['tags' => ['7', '999']]], ['7'],
            [['id' => ['7', '999']], ['tag' => ['legacy']]],
        ];
        yield 'invalid legacy ID cannot be coerced into an unrelated ID' => [
            ['properties' => ['tags' => ['7invalid']]], [], [],
        ];
    }
}
