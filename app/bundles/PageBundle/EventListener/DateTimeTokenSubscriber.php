<?php

namespace Mautic\PageBundle\EventListener;

use Mautic\CoreBundle\Helper\DateTime\DateTimeToken;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\PageBundle\Event\PageBuilderEvent;
use Mautic\PageBundle\Event\PageDisplayEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\Translation\TranslatorInterface;

final readonly class DateTimeTokenSubscriber
{
    public function __construct(
        private TranslatorInterface $translator,
        private DateTimeToken $dateTokenHelper,
        private CorePermissions $security,
        private ContactTracker $contactTracker,
    ) {
    }

    #[AsEventListener(
        event: PageBuilderEvent::class,
    )]
    public function onPageBuild(PageBuilderEvent $event): void
    {
        $event->addToken('{today}', $this->translator->trans('mautic.core.token.group.other').': '.$this->translator->trans('mautic.email.token.today'));
    }

    #[AsEventListener(
        event: PageDisplayEvent::class,
    )]
    public function onPageDisplay(PageDisplayEvent $event): void
    {
        $content   = $event->getContent();
        $timezone  = $event->getTimezone();
        if (null === $timezone && $this->security->isAnonymous()) {
            $contact  = $this->contactTracker->getContact();
            $timezone = $contact instanceof Lead ? $contact->getTimezone() : null;
        }

        $tokenList = $this->dateTokenHelper->getTokens($content, $timezone);
        $event->setContent(str_replace(array_keys($tokenList), $tokenList, $content));
    }
}
