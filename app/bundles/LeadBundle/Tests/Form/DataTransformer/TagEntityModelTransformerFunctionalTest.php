<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Tests\Form\DataTransformer;

use Mautic\CoreBundle\Test\MauticMysqlTestCase;
use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Form\DataTransformer\TagEntityModelTransformer;
use Mautic\LeadBundle\Form\Type\ModifyLeadTagsType;
use Symfony\Component\Form\FormFactoryInterface;

final class TagEntityModelTransformerFunctionalTest extends MauticMysqlTestCase
{
    public function testTransformStillAcceptsLegacyTagIds(): void
    {
        $tag = new Tag('legacy-tag');
        $this->em->persist($tag);
        $this->em->flush();
        $tagId = (string) $tag->getId();
        $collision = new Tag($tagId);
        $this->em->persist($collision);
        $this->em->flush();
        $this->em->clear();

        $transformer = new TagEntityModelTransformer($this->em, Tag::class, true);
        $entities = array_values($transformer->transform([$tagId]));
        $this->assertCount(1, $entities);
        $this->assertSame($tagId, (string) $entities[0]->getId());
        $this->assertSame(['legacy-tag'], $transformer->reverseTransform($entities));

        // Other form types must retain the shared transformer's ID semantics.
        $form = self::getContainer()->get(FormFactoryInterface::class)->create(ModifyLeadTagsType::class, [
            'add_tags'    => [$tagId],
            'remove_tags' => [],
        ], ['csrf_protection' => false]);
        $this->assertSame([$tagId], array_values($form->get('add_tags')->getViewData()));
        $form->submit(['add_tags' => [$tagId], 'remove_tags' => []]);
        $this->assertTrue($form->isSynchronized());
        $this->assertTrue($form->isValid());
        $this->assertSame(['legacy-tag'], $form->getData()['add_tags']);
        $this->assertArrayNotHasKey('tags_format', $form->getData());
    }
}
