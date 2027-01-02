<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Form\Extension;

use Mautic\CoreBundle\Validator\ColumnLimitChecker;
use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Rejects the texts and numbers of a form that are too big for their database column. The database rejects them too, but
 * then the whole request ends with error 500.
 */
final class ColumnLimitExtension extends AbstractTypeExtension
{
    /**
     * The entity that the values of a form with an array as its data are saved in. A form with an entity as its data does not
     * need it.
     */
    public const ENTITY_OPTION = 'column_limits_entity';

    /**
     * Runs after the validation of Symfony, so that a field with an error gets no second one.
     */
    private const LISTENER_PRIORITY = -1;

    public function __construct(
        private readonly ColumnLimitChecker $columnLimitChecker,
    ) {
    }

    /**
     * @param array<mixed> $options
     */
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event): void {
            if ($event->getForm()->isRoot()) {
                $this->addErrors($event->getForm());
            }
        }, self::LISTENER_PRIORITY);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault(self::ENTITY_OPTION, null);
        $resolver->setAllowedTypes(self::ENTITY_OPTION, ['null', 'string']);
    }

    /**
     * @return iterable<class-string>
     */
    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    /**
     * @param FormInterface<mixed> $form
     */
    private function addErrors(FormInterface $form): void
    {
        foreach ($form as $field) {
            $this->addErrors($field);

            if (!$field->isSubmitted() || !$field->getConfig()->getMapped() || 0 !== $field->getErrors()->count()) {
                continue;
            }

            foreach ($this->getViolations($form, $field) as $violation) {
                $field->addError(new FormError((string) $violation->getMessage(), $violation->getMessageTemplate(), $violation->getParameters(), $violation->getPlural(), $violation));
            }
        }
    }

    /**
     * @param FormInterface<mixed> $form
     * @param FormInterface<mixed> $field
     */
    private function getViolations(FormInterface $form, FormInterface $field): ConstraintViolationListInterface
    {
        $data        = $form->getData();
        $entityClass = $form->getConfig()->getOption(self::ENTITY_OPTION);

        return match (true) {
            is_object($data)      => $this->columnLimitChecker->getEntityViolations($data, (string) $field->getPropertyPath()),
            null !== $entityClass => $this->columnLimitChecker->getValueViolations($entityClass, $field->getName(), $field->getData()),
            default               => new ConstraintViolationList(),
        };
    }
}
