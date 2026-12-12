<?php

namespace MauticPlugin\MauticFocusBundle\EventListener;

use Mautic\AssetBundle\Helper\TokenHelper as AssetTokenHelper;
use Mautic\CoreBundle\Event\EntityPostDelete;
use Mautic\CoreBundle\Event\EntityPostSave;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Model\AuditLogModel;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Helper\TokenHelper;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\PageBundle\Helper\TokenHelper as PageTokenHelper;
use Mautic\PageBundle\Model\TrackableModel;
use Mautic\ReportBundle\Event\ReportBuilderEvent;
use MauticPlugin\MauticFocusBundle\Entity\Focus;
use MauticPlugin\MauticFocusBundle\Event\FocusTokenReplacementEvent;
use MauticPlugin\MauticFocusBundle\Model\FocusModel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;

final readonly class FocusSubscriber
{
    public function __construct(
        private RouterInterface $router,
        private IpLookupHelper $ipHelper,
        private AuditLogModel $auditLogModel,
        private TrackableModel $trackableModel,
        private PageTokenHelper $pageTokenHelper,
        private AssetTokenHelper $assetTokenHelper,
        private FocusModel $focusModel,
        private RequestStack $requestStack,
    ) {
    }

    /**
     * Check and hijack the form's generate link if the ID has mf- in it.
     */
    #[AsEventListener(
        event: KernelEvents::REQUEST,
    )]
    public function onKernelRequest(RequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            // get the current event request
            $request    = $event->getRequest();
            $requestUri = $request->getRequestUri();

            $formGenerateUrl = $this->router->generate('mautic_form_generateform');

            if (str_contains($requestUri, $formGenerateUrl)) {
                $id = InputHelper::_($this->requestStack->getCurrentRequest()->attributes->all()['id'] ?? $this->requestStack->getCurrentRequest()->query->all()['id'] ?? $this->requestStack->getCurrentRequest()->request->all()['id'] ?? null);
                if (str_starts_with($id, 'mf-')) {
                    $mfId             = str_replace('mf-', '', $id);
                    $focusGenerateUrl = $this->router->generate('mautic_focus_generate', ['id' => $mfId]);

                    $event->setResponse(new RedirectResponse($focusGenerateUrl));
                }
            }
        }
    }

    /**
     * Add an entry to the audit log.
     */
    #[AsEventListener(
        event: EntityPostSave::class,
    )]
    public function onFocusPostSave(EntityPostSave $event): void
    {
        $focus = $event->getEntity();
        if (!$focus instanceof Focus) {
            return;
        }

        if ($details = $event->getChanges()) {
            $log = [
                'bundle'    => 'focus',
                'object'    => 'focus',
                'objectId'  => $focus->getId(),
                'action'    => ($event->isNew()) ? 'create' : 'update',
                'details'   => $details,
                'ipAddress' => $this->ipHelper->getIpAddressFromRequest(),
            ];
            $this->auditLogModel->writeToLog($log);
        }
    }

    /**
     * Add a delete entry to the audit log.
     */
    #[AsEventListener(
        event: EntityPostDelete::class,
    )]
    public function onFocusDelete(EntityPostDelete $event): void
    {
        $focus = $event->getEntity();
        if (!$focus instanceof Focus) {
            return;
        }

        $log = [
            'bundle'    => 'focus',
            'object'    => 'focus',
            'objectId'  => $focus->deletedId,
            'action'    => 'delete',
            'details'   => ['name' => $focus->getName()],
            'ipAddress' => $this->ipHelper->getIpAddressFromRequest(),
        ];
        $this->auditLogModel->writeToLog($log);
    }

    #[AsEventListener(
        event: ReportBuilderEvent::class,
        priority: -10
    )]
    public function onReportBuild(ReportBuilderEvent $event): void
    {
        $tables = $event->getTables();

        if (!isset($tables['audit.log']['columns']['al.bundle']['list'])) {
            return;
        }

        $tables['audit.log']['columns']['al.object']['list']['focus'] = 'focus';

        $event->addTable('audit.log', $tables['audit.log']);
    }

    #[AsEventListener(
        event: FocusTokenReplacementEvent::class,
    )]
    public function onTokenReplacement(FocusTokenReplacementEvent $event): void
    {
        /** @var Lead|null $lead */
        $lead         = $event->getLead();
        $content      = $event->getContent();
        $clickthrough = $event->getClickthrough();

        if ($content) {
            if (null === $lead) {
                // Shown before consent: plain page and asset links, no tracked links and no contact tokens
                $tokens = array_merge(
                    $this->pageTokenHelper->findPageTokens($content),
                    $this->assetTokenHelper->findAssetTokens($content),
                    $event->getTokens(),
                );
                $event->setContent(str_replace(array_keys($tokens), array_values($tokens), $content));

                return;
            }

            $tokens = array_merge(
                $this->pageTokenHelper->findPageTokens($content, $clickthrough),
                $this->assetTokenHelper->findAssetTokens($content, $clickthrough)
            );

            if ($lead && $lead->getId()) {
                $tokens = array_merge($tokens, TokenHelper::findLeadTokens($content, $lead->getProfileFields()));
            }

            [$content, $trackables] = $this->trackableModel->parseContentForTrackables(
                $content,
                $tokens,
                'focus',
                $clickthrough['focus_id']
            );

            $focus = $this->focusModel->getEntity($clickthrough['focus_id']);

            /**
             * @var string    $token
             * @var Trackable $trackable
             */
            foreach ($trackables as $token => $trackable) {
                $tokens[$token] = $this->trackableModel->generateTrackableUrl($trackable, $clickthrough, false, $focus->getUtmTags());
            }

            $tokens = array_merge($tokens, $event->getTokens());

            $content = str_replace(array_keys($tokens), array_values($tokens), $content);

            $event->setContent($content);
        }
    }
}
