<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Validator;

use Mautic\CoreBundle\Exception\RecordCanNotPublishException;
use Mautic\CoreBundle\Helper\ThemeHelperInterface;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Exception\MjmlThemeEmptyCustomHtmlException;
use Mautic\EmailBundle\Helper\MailHelper;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Error\Error as TwigError;

/**
 * Asserts that an email has a body Mautic can actually send once it is active.
 *
 * This consolidates the body checks in one reusable place so every activation
 * path applies the same rules: EmailModel::saveEntity() for regular saves and
 * EmailModel::togglePublishStatus() for the list-view publish toggle, which
 * persists through FormModel and never calls saveEntity().
 *
 * Draft emails are excluded by the callers: an incomplete draft must stay
 * saveable so the builder can compile the theme into customHtml later.
 */
final readonly class EmailPublishabilityValidator
{
    public function __construct(
        private ThemeHelperInterface $themeHelper,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @throws RecordCanNotPublishException when the email has no usable body
     */
    public function validate(Email $email): void
    {
        $hasHtml = '' !== trim($email->getCustomHtml() ?? '');
        $hasText = '' !== trim($email->getPlainText() ?? '');

        if ($hasHtml || $hasText) {
            return;
        }

        $template = trim((string) $email->getTemplate());
        if ('' === $template) {
            throw new RecordCanNotPublishException($this->translator->trans('mautic.email.body.required', [], 'validators'));
        }

        // An email whose HTML comes from a theme template holds no body of its
        // own. Bundled themes since Mautic 5 use MJML which GrapesJS compiles
        // into customHtml client-side, so a theme-only email is publishable
        // only when the theme renders real HTML. Uncompiled MJML cannot send.
        $logicalName = $this->themeHelper->checkForTwigTemplate('@themes/'.$template.'/html/email.html.twig');

        try {
            $renderedHtml = $this->themeHelper->renderThemeTemplate($logicalName, [
                'content'  => $email->getContent(),
                'email'    => $email,
                'template' => $template,
            ]);
        } catch (TwigError) {
            // If the theme template cannot be rendered, skip validation —
            // MailHelper::setEmail() will handle the fallback at send time.
            return;
        }

        if (MailHelper::hasMjmlRootTag($renderedHtml)) {
            throw new MjmlThemeEmptyCustomHtmlException(sprintf('The "%s" theme uses MJML which must be compiled into customHtml before saving. Please open the email in the builder to compile the template.', $template));
        }
    }
}
