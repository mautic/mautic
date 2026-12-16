<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Form\DataTransformer;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Entity\TagRepository;
use Mautic\LeadBundle\Form\DataTransformer\TagEntityModelTransformer;
use PHPUnit\Framework\TestCase;

final class TagEntityModelTransformerTest extends TestCase
{
    public function testReverseTransformAcceptsArrayCollection(): void
    {
        $transformer = new TagEntityModelTransformer(
            $this->createStub(EntityManagerInterface::class),
            Tag::class,
            true
        );

        $collection = new ArrayCollection([
            new Tag('first-tag'),
            new Tag('second-tag'),
        ]);

        $this->assertSame(
            ['first-tag', 'second-tag'],
            $transformer->reverseTransform($collection)
        );
    }

    public function testReverseTransformReturnsEmptyArrayForNull(): void
    {
        $transformer = new TagEntityModelTransformer(
            $this->createStub(EntityManagerInterface::class),
            Tag::class,
            true
        );

        $this->assertSame([], $transformer->reverseTransform(null));
    }

    public function testReverseTransformPreservesNumericTagNames(): void
    {
        $transformer = new TagEntityModelTransformer(
            $this->createStub(EntityManagerInterface::class),
            Tag::class,
            true
        );
        $tag = new Tag('123');

        $this->assertSame(['123'], $transformer->reverseTransform([$tag]));
        $this->assertSame(['123'], $transformer->reverseTransform(new ArrayCollection([$tag])));
    }

    public function testTransformStillAcceptsLegacyTagIds(): void
    {
        // ModifyLeadTagsType also uses this transformer; its ID lookup must survive.
        $tag        = new Tag('legacy-tag');
        $repository = $this->createMock(TagRepository::class);
        $repository->method('getTableAlias')->willReturn('t');
        $repository->expects($this->once())
            ->method('getEntities')
            ->with($this->callback(static function (array $options): bool {
                $filter = $options['filter']['force'][0];

                return 't.id' === $filter['column'] && 'in' === $filter['expr'] && ['123'] === $filter['value'];
            }))
            ->willReturn([$tag]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->once())->method('getRepository')->with(Tag::class)->willReturn($repository);
        $transformer = new TagEntityModelTransformer($em, Tag::class, true);

        $this->assertSame([$tag], $transformer->transform(['123']));
        $this->assertSame(['legacy-tag'], $transformer->reverseTransform([$tag]));
    }
}
