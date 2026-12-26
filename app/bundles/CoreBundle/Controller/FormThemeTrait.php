<?php

namespace Mautic\CoreBundle\Controller;

use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormRenderer;
use Symfony\Component\Form\FormView;
use Twig\Environment;

trait FormThemeTrait
{
    /**
     * Sets a specific theme for the form.
     *
     * @param FormInterface<mixed> $form
     */
    protected function setFormTheme(FormInterface $form, Environment $twig, array|string|null $themes = null): FormView
    {
        $formView = $form->createView();

        // Extract form theme from options if applicable
        $fieldThemes = [];

        $findThemes  = function (FormInterface $form, FormView $formView) use ($twig, &$findThemes, &$fieldThemes): void {
            /** @var Form $field */
            foreach ($form as $name => $field) {
                $fieldView = $formView[$name];
                if ($theme = $field->getConfig()->getOption('default_theme')) {
                    $fieldThemes[] = $theme;
                    $twig->getRuntime(FormRenderer::class)->setTheme($fieldView, $theme);
                }

                if ($field->count()) {
                    $findThemes($field, $fieldView);
                }
            }
        };

        $findThemes($form, $formView);

        $themes = (array) $themes;
        $themes = array_values(array_unique(array_merge($themes, $fieldThemes)));

        $twig->getRuntime(FormRenderer::class)->setTheme($formView, $themes);

        return $formView;
    }
}
