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

/**
 * Rejects the texts and numbers of a form that are too big for their database column. The database rejects them too, but
 * then the whole request ends with error 500.
 */
final class ColumnLimitExtension extends AbstractTypeExtension
{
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
        $data = $form->getData();
        foreach ($form as $field) {
            $this->addErrors($field);

            if (!is_object($data) || !$field->isSubmitted() || !$field->getConfig()->getMapped() || 0 !== $field->getErrors()->count()) {
                continue;
            }

            foreach ($this->columnLimitChecker->getViolations($data, (string) $field->getPropertyPath()) as $violation) {
                $field->addError(new FormError((string) $violation->getMessage(), $violation->getMessageTemplate(), $violation->getParameters(), $violation->getPlural(), $violation));
            }
        }
    }
}
