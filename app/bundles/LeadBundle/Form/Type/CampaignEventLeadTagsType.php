<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Form\Type;

use Mautic\LeadBundle\Entity\Tag;
use Mautic\LeadBundle\Entity\TagRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * @extends AbstractType<mixed>
 */
final class CampaignEventLeadTagsType extends AbstractType
{
    public function __construct(
        private readonly TranslatorInterface $translator,
        private readonly TagRepository $tagRepository,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventListener(
            FormEvents::PRE_SET_DATA,
            function (FormEvent $event): void {
                $data = $event->getData();

                if (!is_array($data)) {
                    return;
                }

                $names = $this->tagRepository->getCampaignEventTagNames($data);
                $tags  = [] === $names ? [] : $this->tagRepository->findBy(['tag' => $names]);
                $data['tags'] = array_map(static fn (Tag $tag): string => (string) $tag->getId(), $tags);
                $event->setData($data);
            }
        );

        $builder->addEventListener(FormEvents::SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();
            $data['tags_format'] = TagRepository::CAMPAIGN_TAG_NAMES;
            // The top-level selection, including an intentional clear, is authoritative.
            // Retain the historical nested payload rather than deleting persisted data.
            $event->setData($data);
        });

        $builder->add(
            'tags',
            TagType::class,
            [
                'add_transformer' => true,
                'by_reference'    => false,
                'attr'            => [
                    'data-placeholder'     => $this->translator->trans('mautic.lead.tags.select_or_create'),
                    'data-no-results-text' => $this->translator->trans('mautic.lead.tags.enter_to_create'),
                    'data-allow-add'       => 'true',
                    'onchange'             => 'Mautic.createLeadTag(this)',
                ],
            ]
        );
    }

    public function getBlockPrefix(): string
    {
        return 'campaignevent_lead_tags';
    }
}
