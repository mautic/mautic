<?php

namespace Mautic\EmailBundle\EventListener;

use Doctrine\Persistence\Mapping\MappingException;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Event\EmailDisplayEvent;
use Mautic\EmailBundle\Event\EmailOnBuildEvent;
use Mautic\EmailBundle\Event\EmailSendEvent;
use Mautic\EmailBundle\Helper\FromEmailHelper;
use Mautic\EmailBundle\Helper\LocalizedConfigTextHelper;
use Mautic\EmailBundle\Helper\MailHashHelper;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Helper\TokenHelper;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Entity\RedirectRepository;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\PageBundle\Entity\TrackableRepository;
use Mautic\PageBundle\Model\RedirectModel;
use Mautic\PageBundle\Model\TrackableModel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Translation\TranslatorInterface;

final class BuilderSubscriber
{
    /**
     * @var array<string, array{array{string, string}, Trackable[]|Redirect[]}>
     */
    private array $convertedContent = [];

    public function __construct(
        private readonly CoreParametersHelper $coreParametersHelper,
        private readonly EmailModel $emailModel,
        private readonly TrackableModel $pageTrackableModel,
        private readonly RedirectModel $pageRedirectModel,
        private readonly TranslatorInterface $translator,
        private readonly MailHashHelper $mailHash,
        private readonly FromEmailHelper $fromEmailHelper,
        private readonly TrackableRepository $trackableRepository,
        private readonly RedirectRepository $redirectRepository,
    ) {
    }

    #[AsEventListener(
        event: EmailOnBuildEvent::class,
    )]
    public function onEmailBuild(EmailOnBuildEvent $event): void
    {
        if ($event->abTestWinnerCriteriaRequested()) {
            // add AB Test Winner Criteria
            $openRate = [
                'group'    => 'mautic.email.stats',
                'label'    => 'mautic.email.abtest.criteria.open',
                'event'    => EmailEvents::ON_DETERMINE_OPEN_RATE_WINNER,
            ];
            $event->addAbTestWinnerCriteria('email.openrate', $openRate);

            $clickThrough = [
                'group'    => 'mautic.email.stats',
                'label'    => 'mautic.email.abtest.criteria.clickthrough',
                'event'    => EmailEvents::ON_DETERMINE_CLICKTHROUGH_RATE_WINNER,
            ];
            $event->addAbTestWinnerCriteria('email.clickthrough', $clickThrough);
        }

        $emailPrefix = $this->translator->trans('mautic.email.email').': ';
        $tokens      = [
            '{unsubscribe_text}' => $emailPrefix.$this->translator->trans('mautic.email.token.unsubscribe_text'),
            '{webview_text}'     => $emailPrefix.$this->translator->trans('mautic.email.token.webview_text'),
            '{signature}'        => $emailPrefix.$this->translator->trans('mautic.email.token.signature'),
            '{brand=name}'       => $emailPrefix.$this->translator->trans('mautic.core.token.brand_name'),
            '{subject}'          => $emailPrefix.$this->translator->trans('mautic.email.subject'),
        ];

        if ($event->tokensRequested(array_keys($tokens))) {
            $event->addTokens(
                $event->filterTokens($tokens)
            );
        }

        // these should not allow visual tokens
        $tokens = [
            '{unsubscribe_url}' => $emailPrefix.$this->translator->trans('mautic.email.token.unsubscribe_url'),
            '{dnc_url}'         => $emailPrefix.$this->translator->trans('mautic.email.token.unsubscribe_all_url'),
            '{resubscribe_url}' => $emailPrefix.$this->translator->trans('mautic.email.token.resubscribe_url'),
            '{webview_url}'     => $emailPrefix.$this->translator->trans('mautic.email.token.webview_url'),
        ];
        if ($event->tokensRequested(array_keys($tokens))) {
            $event->addTokens(
                $event->filterTokens($tokens)
            );
        }
    }

    #[AsEventListener(
        event: EmailSendEvent::class,
        priority: 10000
    )]
    #[AsEventListener(
        event: EmailDisplayEvent::class,
        priority: 10000
    )]
    public function fixEmailAccessibility(EmailSendEvent $event): void
    {
        if ($event->isDynamicContentParsing() || !$event->getEmail() instanceof Email) {
            // prevent a loop
            return;
        }

        $content = $event->getContent();
        $subject = $event->getEmail()->getSubject();

        // Add the empty <head/> tag if it's missing.
        if (empty(preg_match('#<\s*?head\b[^>]*>(.*?)</head\b[^>]*>#s', $content, $matches))) {
            $content = str_replace('<body', '<head></head><body', $content);
        }

        // Add the <title/> tag with email subject value into the <head/> tag if it's missing.
        $content = preg_replace_callback(
            "/<title>(.*?)<\/title>/is",
            fn ($matches): string => empty(trim($matches[1])) ? "<title>{$subject}</title>" : $matches[0],
            $content,
            -1,
            $fixed
        );

        if (!$fixed) {
            $content = str_replace('</head>', "<title>{$subject}</title></head>", $content);
        }

        // Add the lang attribute to the <html/> tag if it's missing.
        $locale = empty($event->getEmail()->getLanguage()) ? $this->coreParametersHelper->get('locale') : $event->getEmail()->getLanguage();
        preg_match_all("~<html.*lang\s*=\s*[\"']([^\"']+)[\"'][^>]*>~i", $content, $matches);
        if (empty($matches[1])) {
            $content = str_replace('<html', '<html lang="'.$locale.'"', $content);
        }

        $event->setContent($content);
    }

    #[AsEventListener(
        event: EmailSendEvent::class,
    )]
    #[AsEventListener(
        event: EmailDisplayEvent::class,
    )]
    public function onEmailGenerate(EmailSendEvent $event): void
    {
        $idHash = $event->getIdHash() ?? uniqid(); // Generate a bogus idHash to prevent errors for routes that may include it
        $lead   = $event->getLead();
        $email  = $event->getEmail();

        // Get email
        $toEmail = null;
        if (is_array($lead) && array_key_exists('email', $lead) && is_string($lead['email'])) {
            $toEmail = $lead['email'];
        } elseif ($lead instanceof Lead && is_string($lead->getEmail())) {
            $toEmail = $lead->getEmail();
        }

        // Get email hash
        $unsubscribeHash = 'unknown';
        if ($toEmail) {
            $unsubscribeHash = $this->mailHash->getEmailHash($toEmail);
        }

        $locale          = $email instanceof Email ? $email->getLanguage() : null;
        $unsubscribeText = LocalizedConfigTextHelper::get($this->coreParametersHelper, 'unsubscribe_text', $locale);
        if ('' === $unsubscribeText) {
            $unsubscribeText = $this->translator->trans('mautic.email.unsubscribe.text', ['%link%' => '|URL|']);
        }

        if ($this->coreParametersHelper->get('validate_unsubscribe_emails')) {
            $unsubscribeUrl = $this->emailModel->buildUrl('mautic_email_validate_email_form', ['action' => 'unsubscribe', 'secretHash' => $unsubscribeHash, 'idHash' => $idHash]);
            $resubscribeUrl = $this->emailModel->buildUrl('mautic_email_validate_email_form', ['action' => 'resubscribe', 'secretHash' => $unsubscribeHash, 'idHash' => $idHash]);
        } else {
            $unsubscribeUrl = $this->emailModel->buildUrl('mautic_email_unsubscribe', ['idHash' => $idHash, 'urlEmail' => $toEmail, 'secretHash' => $unsubscribeHash]);
            $resubscribeUrl = $this->emailModel->buildUrl('mautic_email_resubscribe', ['idHash' => $idHash, 'urlEmail' => $toEmail, 'secretHash' => $unsubscribeHash]);
        }

        // We will replace tokens in unsubscribe text too
        $unsubscribeText = TokenHelper::findLeadTokens($unsubscribeText, $lead, true);
        $unsubscribeText = str_replace('|URL|', $unsubscribeUrl, $unsubscribeText);
        $event->addToken('{unsubscribe_text}', $unsubscribeText);
        $event->addToken('{unsubscribe_url}', $unsubscribeUrl);
        $event->addToken('{dnc_url}', $this->emailModel->buildUrl('mautic_email_unsubscribe_all', ['idHash' => $idHash, 'urlEmail' => $toEmail, 'secretHash' => $unsubscribeHash]));
        $event->addToken('{resubscribe_url}', $resubscribeUrl);

        $webviewText = LocalizedConfigTextHelper::get($this->coreParametersHelper, 'webview_text', $locale);
        if ('' === $webviewText) {
            $webviewText = $this->translator->trans('mautic.email.webview.text', ['%link%' => '|URL|']);
        }
        $webviewLink = $this->emailModel->buildUrl('mautic_email_webview', ['idHash' => $idHash]);
        $webviewText = str_replace('|URL|', $webviewLink, $webviewText);
        $event->addToken('{webview_text}', $webviewText);

        // Show public email preview if the lead is not known to prevent 404
        if (empty($lead['id']) && $email instanceof Email) {
            $event->addToken('{webview_url}', $this->emailModel->buildUrl('mautic_email_preview', ['objectId' => $email->getId()]));
        } else {
            $event->addToken('{webview_url}', $webviewLink);
        }

        $signatureText = LocalizedConfigTextHelper::get($this->coreParametersHelper, 'default_signature_text', $locale);

        // In owner-mailer mode, use the owner's signature for display/send generation.
        if ($email instanceof Email && $email->getUseOwnerAsMailer() && is_array($lead)) {
            $this->fromEmailHelper->getFromAddressConsideringOwner($this->fromEmailHelper->getFrom($email), $lead, $email);
            if ($this->fromEmailHelper->hasSignature()) {
                $signatureText = $this->fromEmailHelper->getSignature();
            } else {
                $signatureText = '';
            }
        } else {
            $fromName      = $this->coreParametersHelper->get('mailer_from_name') ?? '';
            $signatureText = str_replace('|FROM_NAME|', $fromName, nl2br($signatureText));
        }

        $event->addToken('{signature}', $signatureText);

        $event->addToken('{subject}', $event->getSubject());
        $event->addToken('{brand=name}', (string) $this->coreParametersHelper->get('brand_name'));
    }

    #[AsEventListener(
        event: EmailSendEvent::class,
        priority: -9999
    )]
    #[AsEventListener(
        event: EmailDisplayEvent::class,
        priority: -9999
    )]
    public function convertUrlsToTokens(EmailSendEvent $event): void
    {
        if ($event->isInternalSend()) {
            return;
        }

        $email                = $event->getEmail();
        $trackingOff          = $email instanceof Email && !$email->allowsTracking();
        $disableTrackableUrls = $trackingOff || $this->coreParametersHelper->get('disable_trackable_urls');
        // A shortened link goes through the shortener service, so an email with tracking off keeps its direct links
        $shortenEnabled       = !$trackingOff && $this->coreParametersHelper->get('shortener_email_enable', false);

        $emailId        = $email instanceof Email ? $email->getId() : null;
        $utmTags        = $email instanceof Email ? $email->getUtmTags() : [];

        $clickthrough = $event->generateClickthrough();
        $trackables   = $this->parseContentForUrls($event, $emailId, !$disableTrackableUrls);

        foreach ($trackables as $token => $trackable) {
            if ($disableTrackableUrls) {
                $url = ($trackable instanceof Trackable)
                    ?
                    $trackable->getRedirect()->getUrl()
                    :
                    $trackable->getUrl();
            } else {
                $url = ($trackable instanceof Trackable)
                    ?
                    $this->pageTrackableModel->generateTrackableUrl($trackable, $clickthrough)
                    :
                    $this->pageRedirectModel->generateRedirectUrl($trackable, $clickthrough);
            }

            if ($trackingOff) {
                // No contact data goes into a link for another site, so contact tokens fall back to their default or to nothing
                $url = TokenHelper::findLeadTokens($url, ['id' => null], true);
            }

            if ($utmTags !== []) {
                $url = $this->pageRedirectModel->applyUtmTags($url, $utmTags);
            }

            if ($shortenEnabled) {
                $url = $this->pageRedirectModel->shortenUrl($url);
            }

            $event->addToken($token, $url);
        }

        if ($trackingOff) {
            // A link that is kept out of click tracking is a link for another site too, so it follows the same rule
            $event->setContent($this->removeContactDataFromLinks($event->getContent()));

            $plainText = (string) $event->getPlainText();
            if ('' !== $plainText) {
                $event->setPlainText($this->removeContactDataFromTextLinks($plainText));
            }
        }
    }

    /**
     * Gives the contact tokens that are still in a link their default, or nothing.
     */
    private function removeContactDataFromLinks(string $content): string
    {
        return preg_replace_callback(
            '/(<a\b[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2/is',
            static fn (array $link): string => $link[1].$link[2].TokenHelper::findLeadTokens($link[3], ['id' => null], true).$link[2],
            $content
        ) ?? $content;
    }

    /**
     * Does the same for the plain text version, where a link is the address itself.
     */
    private function removeContactDataFromTextLinks(string $text): string
    {
        return preg_replace_callback(
            '/\bhttps?:\/\/(?:\{[^{}]*\}|[^\s\[\]<>"\'{}])+/i',
            static fn (array $link): string => TokenHelper::findLeadTokens($link[0], ['id' => null], true),
            $text
        ) ?? $text;
    }

    /**
     * Parses the content for URLs and replaces them for trackables.
     *
     * @return Trackable[]|Redirect[]
     *
     * @throws MappingException
     */
    private function parseContentForUrls(EmailSendEvent $event, ?int $emailId, bool $persistTrackables): array
    {
        // The same content parsed with and without saving the entities must not share a cache entry
        $cacheKey = $event->getContentHash().'-'.$emailId.'-'.($persistTrackables ? 'saved' : 'unsaved');

        // Prevent parsing the exact same content over and over
        if (!isset($this->convertedContent[$cacheKey])) {
            $contents = [$event->getContent(), $event->getPlainText()];
            $channel  = ($emailId) ? 'email' : null;
            // Links that aren't tracked leave no trackable or redirect rows behind
            [$content, $trackables] = $persistTrackables
                ? $this->pageTrackableModel->parseContentForTrackables($contents, $event->getTokens(), $channel, $emailId)
                : $this->pageTrackableModel->parseContentForTrackablesWithoutSaving($contents, $event->getTokens(), $channel, $emailId);
            $this->convertedContent[$cacheKey] = [$content, $trackables];

            foreach ($trackables as $trackable) {
                if ($trackable instanceof Trackable) {
                    $this->trackableRepository->detachEntity($trackable);
                    $this->redirectRepository->detachEntity($trackable->getRedirect());
                    $this->trackableRepository->detachEntities($trackable->getRedirect()->getTrackableList()->toArray());
                } else {
                    $this->redirectRepository->detachEntity($trackable);
                    $this->trackableRepository->detachEntities($trackable->getTrackableList()->toArray());
                }
            }
        }

        [$content, $trackables] = $this->convertedContent[$cacheKey];
        [$html, $text]          = $content;

        if ($html) {
            $event->setContent($html);
        }
        if ($text) {
            $event->setPlainText($text);
        }

        return $trackables;
    }
}
