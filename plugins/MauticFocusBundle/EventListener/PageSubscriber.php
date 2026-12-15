<?php

namespace MauticPlugin\MauticFocusBundle\EventListener;

use Mautic\CoreBundle\DTO\TokenFormatOptions;
use Mautic\CoreBundle\Helper\BuilderTokenHelperFactory;
use Mautic\PageBundle\Event\PageBuilderEvent;
use Mautic\PageBundle\Event\PageDisplayEvent;
use MauticPlugin\MauticFocusBundle\Helper\TokenHelper;
use MauticPlugin\MauticFocusBundle\Model\FocusModel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final class PageSubscriber
{
    private string $regex = '{focus=(.*?)}';

    public function __construct(
        private readonly FocusModel $model,
        private readonly TokenHelper $tokenHelper,
        private readonly BuilderTokenHelperFactory $builderTokenHelperFactory,
    ) {
    }

    /**
     * Add forms to available page tokens.
     */
    #[AsEventListener(
        event: PageBuilderEvent::class,
    )]
    public function onPageBuild(PageBuilderEvent $event): void
    {
        if ($event->tokensRequested($this->regex)) {
            $tokenHelper = $this->builderTokenHelperFactory->getBuilderTokenHelper('focus', $this->model->getPermissionBase(), 'MauticFocusBundle', 'mautic.focus');
            $tokenFilter = $event->getTokenFilter();
            $tokens      = $tokenHelper->getFormattedTokens(
                $this->regex,
                TokenFormatOptions::simplePrefix('mautic.focus.focus_item'),
                'label' === $tokenFilter['target'] ? $tokenFilter['filter'] : '',
            );
            if ([] !== $tokens) {
                $event->addTokens($tokens);
            }
        }
    }

    #[AsEventListener(
        event: PageDisplayEvent::class,
    )]
    public function onPageDisplay(PageDisplayEvent $event): void
    {
        $event->setContent(strtr($event->getContent(), $this->tokenHelper->findFocusTokens($event->getContent())));
    }
}
