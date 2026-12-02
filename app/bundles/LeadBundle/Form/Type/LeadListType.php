<?php

declare(strict_types=1);

namespace Mautic\LeadBundle\Form\Type;

use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\LocalizedTextHelper;
use Mautic\LeadBundle\Model\ListModel;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<mixed>
 */
final class LeadListType extends AbstractType
{
    public function __construct(
        private readonly ListModel $segmentModel,
        private readonly CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'choices' => function (Options $options): array {
                $preferenceCenter = $options['preference_center_only'];
                $lists            = $preferenceCenter
                    ? $this->segmentModel->getPreferenceCenterLists()
                    : ($options['global_only'] ? $this->segmentModel->getGlobalLists() : $this->segmentModel->getUserLists());
                $systemLocale     = (string) $this->coreParametersHelper->get('locale');

                $choices = [];
                foreach ($lists as $list) {
                    $name = $list['name'];
                    if ($preferenceCenter) {
                        $name = LocalizedTextHelper::resolve($list['publicNameTranslations'] ?? [], $options['public_name_locale'], $systemLocale)
                            ?? ($list['publicName'] ?: $name);
                    }
                    $choices[sprintf('%s (%s)', $name, $list['id'])] = $list['id'];
                }

                return $choices;
            },
            'global_only'            => false,
            'preference_center_only' => false,
            'public_name_locale'     => null,
            'required'               => false,
        ]);
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }

    public function getBlockPrefix(): string
    {
        return 'leadlist_choices';
    }
}
