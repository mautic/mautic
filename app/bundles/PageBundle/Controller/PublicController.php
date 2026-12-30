<?php

namespace Mautic\PageBundle\Controller;

use Doctrine\DBAL\Exception as DBALException;
use Mautic\CoreBundle\Controller\AbstractFormController;
use Mautic\CoreBundle\Exception\FileNotFoundException;
use Mautic\CoreBundle\Exception\InvalidDecodedStringException;
use Mautic\CoreBundle\Helper\ClickthroughHelper;
use Mautic\CoreBundle\Helper\CookieHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\ThemeHelper;
use Mautic\CoreBundle\Helper\TrackingPixelHelper;
use Mautic\CoreBundle\Helper\UrlHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Twig\Helper\AnalyticsHelper;
use Mautic\CoreBundle\Twig\Helper\AssetsHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Helper\ContactRequestHelper;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Mautic\LeadBundle\Helper\TokenHelper;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\LeadBundle\Tracker\Service\DeviceTrackingService\DeviceTrackingServiceInterface;
use Mautic\LeadBundle\Tracker\TrackingIdentifierRevoker;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Event\PageDisplayEvent;
use Mautic\PageBundle\Event\TrackingEvent;
use Mautic\PageBundle\Event\UrlTokenReplaceEvent;
use Mautic\PageBundle\Helper\PageConfig;
use Mautic\PageBundle\Helper\TrackingHelper;
use Mautic\PageBundle\Model\PageModel;
use Mautic\PageBundle\Model\RedirectModel;
use Mautic\PageBundle\Model\Tracking404Model;
use Mautic\PageBundle\Model\VideoModel;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

final class PublicController extends AbstractFormController
{
    /**
     * What the tracking script gets back for a visitor it must not recognise again.
     */
    private const array NO_IDENTIFIERS = [
        'id'        => null,
        'sid'       => null,
        'device_id' => null,
    ];

    /**
     * @throws \Exception
     * @throws FileNotFoundException
     */
    #[Route(
        path: '/{slug}',
        name: 'mautic_page_public',
        requirements: ['slug' => '^(?!(_(profiler|wdt)|css|images|js|favicon.ico|apps/bundles/|plugins/)).+'],
    )]
    public function indexAction(
        Request $request,
        ContactRequestHelper $contactRequestHelper,
        CookieHelper $cookieHelper,
        AnalyticsHelper $analyticsHelper,
        AssetsHelper $assetsHelper,
        Tracking404Model $tracking404Model,
        RouterInterface $router,
        DeviceTrackingServiceInterface $deviceTrackingService,
        PageModel $model,
        string $slug,
    ): RedirectResponse|Response {
        /** @var Page|null $entity */
        $entity = $model->getEntityBySlugs($slug);

        // Do not hit preference center pages
        if (!empty($entity) && !$entity->getIsPreferenceCenter()) {
            $userAccess = $this->security->hasEntityAccess('page:pages:viewown', 'page:pages:viewother', $entity->getCreatedBy());
            $published  = $entity->isPublished();

            // Make sure the page is published or deny access if not
            if (!$published && !$userAccess) {
                // If the page has a redirect type, handle it
                if (null != $entity->getRedirectType()) {
                    $model->hitPage($entity, $request, $entity->getRedirectType());

                    if ($entity->getRedirectUrl()) {
                        return $this->redirect($entity->getRedirectUrl(), (int) $entity->getRedirectType());
                    }

                    return $this->notFound();
                }
                $model->hitPage($entity, $request, 401);

                $this->throwAccessDenied();
            }

            $lead  = null;
            $query = null;
            if (!$userAccess) {
                // Extract the lead from the request so it can be used to determine language if applicable
                $query = $model->getHitQuery($request, $entity);
                $lead  = $contactRequestHelper->getContactFromQuery($query);
            }

            // Correct the URL if it doesn't match up
            if (!$request->attributes->get('ignore_mismatch', 0)) {
                // Make sure URLs match up
                $url        = $model->generateUrl($entity, false);
                $requestUri = $request->getRequestUri();

                // Remove query when comparing
                $query = $request->getQueryString();
                if (!empty($query)) {
                    $requestUri = str_replace("?{$query}", '', $url);
                }

                // Redirect if they don't match
                if ($requestUri != $url) {
                    $model->hitPage($entity, $request, 301, $lead, $query);

                    return $this->redirect($url, Response::HTTP_MOVED_PERMANENTLY);
                }
            }

            // Check for variants
            /** @var Page $parentVariant */
            /** @var Page[] $childrenVariants */
            [$parentVariant, $childrenVariants] = $entity->getVariants();

            // Is this a variant of another? If so, the parent URL should be used unless a user is logged in and previewing
            if ($parentVariant != $entity && !$userAccess) {
                $model->hitPage($entity, $request, 301, $lead, $query);
                $url = $model->generateUrl($parentVariant, false);

                return $this->redirect($url, Response::HTTP_MOVED_PERMANENTLY);
            }

            // First determine the A/B test to display if applicable
            if (!$userAccess) {
                // Check to see if a variant should be shown versus the parent but ignore if a user is previewing
                if (count($childrenVariants)) {
                    $variants      = [];
                    $variantWeight = 0;
                    $totalHits     = $entity->getVariantHits();

                    foreach ($childrenVariants as $id => $child) {
                        if ($child->isPublished()) {
                            $variantSettings = $child->getVariantSettings();
                            $variants[$id]   = [
                                'weight' => ($variantSettings['weight'] / 100),
                                'hits'   => $child->getVariantHits(),
                            ];
                            $variantWeight += $variantSettings['weight'];

                            // Count translations for this variant as well
                            $translations = $child->getTranslations(true);
                            /** @var Page $translation */
                            foreach ($translations as $translation) {
                                if ($translation->isPublished()) {
                                    $variants[$id]['hits'] += (int) $translation->getVariantHits();
                                }
                            }

                            $totalHits += $variants[$id]['hits'];
                        }
                    }

                    if (count($variants)) {
                        // check to see if this user has already been displayed a specific variant
                        $variantCookie = $request->cookies->get('mautic_page_'.$entity->getId());

                        if (!empty($variantCookie)) {
                            if (isset($variants[$variantCookie])) {
                                // if not the parent, show the specific variant already displayed to the visitor
                                if ((string) $variantCookie !== (string) $entity->getId()) {
                                    $entity = $childrenVariants[$variantCookie];
                                } // otherwise proceed with displaying parent
                            }
                        } else {
                            // Add parent weight
                            $variants[$entity->getId()] = [
                                'weight' => ((100 - $variantWeight) / 100),
                                'hits'   => $entity->getVariantHits(),
                            ];

                            // Count translations for the parent as well
                            $translations = $entity->getTranslations(true);
                            /** @var Page $translation */
                            foreach ($translations as $translation) {
                                if ($translation->isPublished()) {
                                    $variants[$entity->getId()]['hits'] += (int) $translation->getVariantHits();
                                }
                            }
                            $totalHits += $variants[$id]['hits'];

                            // determine variant to show
                            foreach ($variants as &$variant) {
                                $variant['weight_deficit'] = ($totalHits) ? $variant['weight'] - ($variant['hits'] / $totalHits) : $variant['weight'];
                            }

                            // Reorder according to send_weight so that campaigns which currently send one at a time alternate
                            uasort(
                                $variants,
                                function (array $a, array $b): int {
                                    if ($a['weight_deficit'] === $b['weight_deficit']) {
                                        if ($a['hits'] === $b['hits']) {
                                            return 0;
                                        }

                                        // if weight is the same - sort by least number displayed
                                        return ($a['hits'] < $b['hits']) ? -1 : 1;
                                    }

                                    // sort by the one with the greatest deficit first
                                    return ($a['weight_deficit'] > $b['weight_deficit']) ? -1 : 1;
                                }
                            );

                            // find the one with the most difference from weight
                            $useId = array_key_first($variants);

                            // set the cookie - 14 days
                            $cookieHelper->setCookie(
                                'mautic_page_'.$entity->getId(),
                                $useId,
                                3600 * 24 * 14
                            );

                            if ($useId != $entity->getId()) {
                                $entity = $childrenVariants[$useId];
                            }
                        }
                    }
                }

                // Now show the translation for the page or a/b test - only fetch a translation if a slug was not used
                /** @var Page $entity */
                if ($entity->isTranslation() && empty($entity->languageSlug)) {
                    [$translationParent, $translatedEntity] = $model->getTranslatedEntity(
                        $entity,
                        $lead,
                        $request
                    );

                    if ($translatedEntity instanceof Page && $translatedEntity !== $entity) {
                        if (!($request->attributes->all()['ntrd'] ?? $request->query->all()['ntrd'] ?? $request->request->all()['ntrd'] ?? 0)) {
                            $url = $model->generateUrl($translatedEntity, false);
                            $model->hitPage($entity, $request, 302, $lead, $query);

                            return $this->redirect($url, Response::HTTP_FOUND);
                        }
                    }
                }
            }

            // Generate contents
            $analytics = $analyticsHelper->getCode();

            $content = $entity->getCustomHtml();

            if (!empty($analytics)) {
                $content = str_replace('</head>', $analytics."\n</head>", $content);
            }
            if ($entity->getNoIndex()) {
                $content = str_replace('</head>', "<meta name=\"robots\" content=\"noindex\">\n</head>", $content);
            }

            $assetsHelper->addScript(
                $router->generate('mautic_js', [], UrlGeneratorInterface::ABSOLUTE_URL),
                'onPageDisplay_headClose',
                true,
                'mautic_js'
            );

            $event = new PageDisplayEvent((string) $content, $entity);
            if ($lead instanceof Lead) {
                // Read from what is saved for them, which changes nothing about whether they are tracked
                $event->setTimezone($lead->getTimezone());
            }
            $this->dispatcher->dispatch($event);
            $content = $event->getContent();

            $isHitTrackable = $model->hitPage($entity, $request, Response::HTTP_OK, $lead, $query);

            $response = new Response($content);
            if (!$isHitTrackable || $request->cookies->has('Blocked-Tracking')) {
                $deviceTrackingService->clearTrackingCookies();
            }

            return $response;
        }

        if (false !== $entity && $tracking404Model->isTrackable()) {
            $tracking404Model->hitPage($entity, $request);
        }

        return $this->notFound();
    }

    /**
     * @throws FileNotFoundException
     */
    #[Route(
        path: '/page/preview/{id}/{objectType}',
        name: 'mautic_page_preview',
        defaults: ['objectType' => null],
    )]
    public function previewAction(Request $request, PageConfig $pageConfig, CorePermissions $security, AnalyticsHelper $analyticsHelper, AssetsHelper $assetsHelper, ThemeHelper $themeHelper, PageModel $model, LeadModel $leadModel, int $id, ?string $objectType = null): Response
    {
        $page = $model->getEntity($id);

        if (!$page || !$page->getId()) {
            return $this->notFound();
        }

        $contactId = (int) $request->query->get('contactId');
        if ($contactId) {
            $contact = $leadModel->getEntity($contactId);
        }
        $draftEnabled = $pageConfig->isDraftEnabled();
        $analytics    = $analyticsHelper->getCode();

        $BCcontent     = $page->getContent();
        $content       = $page->getCustomHtml();
        $publicPreview = $page->isPublicPreview();

        if ('draft' === $objectType && $draftEnabled && $page->hasDraft()) {
            $content       = $page->getDraftContent();
            $publicPreview = $page->getDraft()->isPublicPreview();
        }

        if (($security->isAnonymous() && (!$page->isPublished() || !$publicPreview)) || (!$security->isAnonymous(
        ) && !$security->hasEntityAccess(
            'page:pages:viewown',
            'page:pages:viewother',
            $page->getCreatedBy()
        ))) {
            $this->throwAccessDenied();
        }

        if ($contactId && (!$security->isAdmin() || !$security->hasEntityAccess(
            'lead:leads:viewown',
            'lead:leads:viewother'
        ))) {
            // disallow displaying contact information
            $this->throwAccessDenied();
        }

        if (empty($content) && $BCcontent !== []) {
            $template = $page->getTemplate();
            // all the checks pass so display the content
            $content = $page->getContent();

            // Add the GA code to the template assets
            if (!empty($analytics)) {
                $assetsHelper->addCustomDeclaration($analytics);
            }

            $logicalName = $themeHelper->checkForTwigTemplate('@themes/'.$template.'/html/page.html.twig');

            $content = $themeHelper->renderThemeTemplate(
                $logicalName,
                [
                    'content'  => $content,
                    'page'     => $page,
                    'template' => $template,
                ]
            );
        } else {
            $content = str_replace('</head>', $analytics."\n</head>", $content);
        }

        if ($this->dispatcher->hasListeners(PageDisplayEvent::class)) {
            $event = new PageDisplayEvent($content, $page, $this->getPreferenceCenterConfig());
            if (isset($contact) && $contact instanceof Lead) {
                $event->setLead($contact);
            }
            $this->dispatcher->dispatch($event);
            $content = $event->getContent();
        }

        return new Response($content);
    }

    #[Route(
        path: '/mtracking.gif',
        name: 'mautic_page_tracker',
    )]
    public function trackingImageAction(Request $request, PageModel $model): Response
    {
        $model->hitPage(null, $request);

        return TrackingPixelHelper::getResponse($request);
    }

    #[Route(
        path: '/mtc/event',
        name: 'mautic_page_tracker_cors',
    )]
    public function trackingAction(
        Request $request,
        DeviceTrackingServiceInterface $deviceTrackingService,
        TrackingHelper $trackingHelper,
        ContactTracker $contactTracker,
        PageModel $model,
        IpLookupHelper $ipLookupHelper,
        ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper,
    ): JsonResponse {
        $notSuccessResponse = new JsonResponse(
            [
                'success' => 0,
            ]
        );
        if (!$this->security->isAnonymous()) {
            return $notSuccessResponse;
        }

        try {
            $model->hitPage(null, $request);
        } catch (InvalidDecodedStringException) {
            // do not track invalid ct
            return $notSuccessResponse;
        }

        // A visitor Mautic doesn't track isn't looked up, and gets nothing back that would let the script recognise them again
        if (!$ipLookupHelper->isRequestTrackable()) {
            return new JsonResponse(self::NO_IDENTIFIERS + ['events' => []]);
        }

        $lead = $contactTracker->getContact();
        if (null === $lead) {
            return $notSuccessResponse;
        }

        // Neither does a contact who turned tracking off, even when a link identified them. An unsaved contact stands in
        // for them, while a saved one who allows tracking is still answered when the browser held a device ID of theirs.
        $standsInForUntrackedContact = $ipLookupHelper->isVisitorUntracked() && !$lead->getId();
        if ($standsInForUntrackedContact || !$contactTrackingPreferenceHelper->allowsActivityTracking($lead)) {
            return new JsonResponse(self::NO_IDENTIFIERS + ['events' => []]);
        }

        $trackedDevice = $deviceTrackingService->getTrackedDevice();
        $trackingId    = ($trackedDevice?->getTrackingId());

        $sessionValue   = $trackingHelper->getCacheItem(true);

        $event = new TrackingEvent($lead, $request, $sessionValue);
        $this->dispatcher->dispatch($event);

        return new JsonResponse(
            [
                'success'   => 1,
                'id'        => $lead->getId(),
                'sid'       => $trackingId,
                'device_id' => $trackingId,
                'events'    => $event->getResponse()->all(),
            ]
        );
    }

    /**
     * @throws \Exception
     */
    #[Route(
        path: '/r/{redirectId}',
        name: 'mautic_url_redirect',
    )]
    #[Route(
        path: '/redirect/{redirectId}',
        name: 'mautic_page_redirect',
    )]
    public function redirectAction(
        Request $request,
        ContactRequestHelper $contactRequestHelper,
        IpLookupHelper $ipLookupHelper,
        LoggerInterface $logger,
        RedirectModel $redirectModel,
        PageModel $pageModel,
        ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper,
        string $redirectId,
    ): RedirectResponse {
        $logger->debug('Attempting to load redirect with tracking_id of: '.$redirectId);

        $redirect = $redirectModel->getRedirectById($redirectId);

        $logger->debug('Executing Redirect: '.$redirect);

        if (null === $redirect || !$redirect->isPublished(false)) {
            $logger->debug('Redirect with tracking_id of '.$redirectId.' not found');

            $url = ($redirect) ? $redirect->getUrl() : 'n/a';

            throw $this->createNotFoundException($this->translator->trans('mautic.core.url.error.404', ['%url%' => $url]));
        }

        // Ensure the URL does not have encoded ampersands
        $url = UrlHelper::decodeAmpersands($redirect->getUrl());

        // Get query string
        $query = $request->query->all();

        $ct = null;
        // Remove click-trough parameter, so it won't be duplicated later.
        if (isset($query['ct'])) {
            $ct = $query['ct'];
            unset($query['ct']);
        }

        // Tak on anything left to the URL
        if (count($query)) {
            $url = UrlHelper::appendQueryToUrl($url, http_build_query($query));
        }

        // A request isn't trackable when it came from a configured "do not track" IP or user agent, which keeps
        // simulated clicks from 3rd party services such as URL shorteners out, or carries a privacy signal.
        // With link click tracking off, every click is handled as untracked.
        // The visitor is only looked up when the click is tracked, since the lookup stores their IP address.
        // A link from an email with tracking off is only redirected, so it's checked first and nothing else runs for it.
        $clickthrough       = $this->decodeClickthrough($ct);
        $isEmailTrackable   = !$pageModel->isClickFromUntrackedEmail($clickthrough);
        $isRequestTrackable = $isEmailTrackable && $ipLookupHelper->isRequestTrackable();
        $isClickTrackable   = $isRequestTrackable && $this->coreParametersHelper->get('track_link_clicks', true);

        $isHitTrackable = false;
        if (null !== $ct && '' !== $ct) {
            if ($isClickTrackable) {
                // Search replace lead fields in the URL
                try {
                    $lead           = $contactRequestHelper->getContactFromQuery(['ct' => $ct]);
                    $isHitTrackable = $pageModel->hitPage($redirect, $request, 200, $lead);
                } catch (InvalidDecodedStringException $e) {
                    // Invalid ct value so we must unset it
                    // and process the request without it

                    $logger->warning(sprintf('Invalid clickthrough value: %s', $ct), ['exception' => $e]);

                    $request->request->remove('ct');
                    $request->query->remove('ct');
                    $lead           = $contactRequestHelper->getContactFromQuery();
                    $isHitTrackable = $pageModel->hitPage($redirect, $request, 200, $lead);
                }

                if ($lead && $contactTrackingPreferenceHelper->allowsActivityTracking($lead)) {
                    try {
                        $emailId = (int) (ClickthroughHelper::decodeArrayFromUrl($ct)['email'] ?? null);
                    } catch (InvalidDecodedStringException) {
                        $emailId = null;
                    }

                    $urlEvent = new UrlTokenReplaceEvent($url, $lead, $emailId ?: null);
                    $this->dispatcher->dispatch($urlEvent);
                    $url = $urlEvent->getContent();
                } else {
                    // A contact who turned tracking off is handled like a visitor Mautic doesn't track: none of their
                    // data goes into a URL for another site. Neither does a click nobody was looked up for, like one
                    // that comes right after an untracked one.
                    $url = TokenHelper::findLeadTokens($url, ['id' => null], true);
                }
            } else {
                // No contact data goes into a URL for another site, so contact tokens fall back to their default or to nothing
                $url = TokenHelper::findLeadTokens($url, ['id' => null], true);
            }

            // The clickthrough would let the download be recorded for the contact, so it isn't passed on from an untracked email
            if ($isEmailTrackable && str_contains($url, $this->generateUrl('mautic_asset_download'))) {
                if (str_contains($url, '?')) {
                    $url .= '&ct='.$ct;
                } else {
                    $url .= '?ct='.$ct;
                }
            }
        }

        // A click from a message is still counted, with nothing that links it to the visitor. A clickthrough
        // that doesn't decode counts as no clickthrough. So is a click that follows one Mautic didn't track,
        // which the cookie of that earlier click keeps from being looked at any further.
        $followsUntrackedClick = $isClickTrackable && $request->cookies->get('Blocked-Tracking');
        // Nothing was checked for that click yet, so what the email bot check keeps out isn't counted here either
        $followsUntrackedClickAsVisitor = $followsUntrackedClick && !$pageModel->isClickByEmailBot($clickthrough, $request);
        $isClickUntracked               = !$isClickTrackable || $followsUntrackedClickAsVisitor;
        if ($isClickUntracked && $isEmailTrackable && [] !== $clickthrough) {
            try {
                $pageModel->countUntrackedClick($redirect, $clickthrough);
            } catch (DBALException $e) {
                // A count that couldn't be written mustn't keep the visitor from the link
                $logger->error('Could not count an untracked click: '.$e->getMessage(), ['exception' => $e]);
            }
        }

        $url = UrlHelper::sanitizeAbsoluteUrl($url);

        if (!UrlHelper::isValidUrl($url)) {
            throw $this->createNotFoundException($this->translator->trans('mautic.core.url.error.404', ['%url%' => $url]));
        }

        // The cookie tells the page or asset the link leads to whether this visitor is tracked. With link click
        // tracking off the click isn't recorded, but the visitor still may be, so it follows the request and not the setting.
        $isTrackingBlocked = $isClickTrackable ? !$isHitTrackable : !$isRequestTrackable;

        $response =  $this->redirect($url);
        // After the click of a contact who turned tracking off, the cookie says so: a landing page the link leads to
        // then still adds the visit to its total. A mail scanner or a request with a privacy signal leaves 1.
        // A click that follows such a click within the life of the cookie isn't looked up again, so it keeps the value,
        // unless the email bot check takes it for one a mail scanner made.
        $followsCountedClick = $followsUntrackedClickAsVisitor && PageModel::BLOCKED_TRACKING_COUNT_VISIT === $request->cookies->get('Blocked-Tracking');
        $blockedTracking     = $isTrackingBlocked && $isClickTrackable && ($ipLookupHelper->isVisitorUntracked() || $followsCountedClick)
            ? PageModel::BLOCKED_TRACKING_COUNT_VISIT
            : (string) $isTrackingBlocked;
        $response->headers->setCookie(new Cookie('Blocked-Tracking', $blockedTracking, strtotime('now + 15 seconds')));

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeClickthrough(mixed $ct): array
    {
        if (!is_string($ct) || '' === $ct) {
            return [];
        }

        try {
            return ClickthroughHelper::decodeArrayFromUrl($ct);
        } catch (InvalidDecodedStringException) {
            return [];
        }
    }

    /**
     * Track video views.
     */
    public function hitVideoAction(Request $request, VideoModel $model): JsonResponse|Response
    {
        // Only track XMLHttpRequests, because the hit should only come from there
        if ($request->isXmlHttpRequest()) {
            try {
                $model->hitVideo($request);
            } catch (\Exception|\TypeError) {
                return new JsonResponse(['success' => false]);
            }

            return new JsonResponse(['success' => true]);
        }

        return new Response();
    }

    /**
     * Get the ID of the currently tracked Contact.
     */
    #[Route(
        path: '/mtc',
        name: 'mautic_page_tracker_getcontact',
    )]
    public function getContactIdAction(DeviceTrackingServiceInterface $trackedDeviceService, ContactTracker $contactTracker, IpLookupHelper $ipLookupHelper, ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper): JsonResponse
    {
        $data = [];
        if ($this->security->isAnonymous() && !$ipLookupHelper->isRequestTrackable()) {
            // A visitor Mautic doesn't track isn't looked up, and gets nothing back that would let the script recognise them again
            $data = self::NO_IDENTIFIERS;
        } elseif ($this->security->isAnonymous()) {
            $lead = $contactTracker->getContact();
            if ($lead && !$contactTrackingPreferenceHelper->allowsActivityTracking($lead)) {
                // Neither does a contact who turned tracking off
                return new JsonResponse(self::NO_IDENTIFIERS);
            }

            $trackedDevice = $trackedDeviceService->getTrackedDevice();
            $trackingId    = ($trackedDevice?->getTrackingId());
            $data          = [
                'id'        => ($lead) ? $lead->getId() : null,
                'sid'       => $trackingId,
                'device_id' => $trackingId,
            ];
        }

        return new JsonResponse($data);
    }

    /**
     * Called by the tracking script when a visitor withdraws tracking consent in a consent tool: Mautic expires its
     * tracking cookies and stops recognising this browser by its old device ID. The device row itself, and the page hits,
     * downloads and form submissions recorded with it before, stay.
     */
    #[Route(
        path: '/mtc/withdraw',
        name: 'mautic_page_tracker_withdraw',
        methods: ['POST']
    )]
    public function withdrawTrackingConsentAction(Request $request, TrackingIdentifierRevoker $trackingIdentifierRevoker, CookieHelper $cookieHelper): JsonResponse
    {
        if (!$this->security->isAnonymous()) {
            return new JsonResponse(['success' => 0]);
        }

        // The endpoint takes no token and doesn't check where the request comes from, on purpose: a consent tool on any
        // site that embeds the tracking script has to reach it, also with a plain POST when CORS lets no answer through.
        // All another site could do with it is make this browser anonymous to Mautic again.
        // A device is found by the device ID the browser holds, never by a contact ID, which anyone could guess.
        // The cookie and the copies the script kept on the site can differ, so the script sends its own, separated by commas,
        // and all of them are forgotten. The script holds two at most, one in the site's cookie and one in localStorage.
        // Other devices of the contact stay as they are, consent was only withdrawn in this browser.
        // Mautic makes a device ID from letters and digits only, so a value that can't be one is never looked up.
        $deviceIds = array_unique(array_filter(
            [$cookieHelper->getCookie('mautic_device_id'), ...array_slice(explode(',', (string) $request->request->get('mautic_device_id')), 0, 2)],
            static fn (mixed $deviceId): bool => is_string($deviceId) && 1 === preg_match('/^[A-Za-z0-9]{1,191}$/D', $deviceId)
        ));

        // The same steps as for a contact who turns tracking off: the devices lose their tracking ID and the cookies expire
        $trackingIdentifierRevoker->revokeTrackingIds(array_values($deviceIds));

        return new JsonResponse(['success' => 1]);
    }

    /**
     * @return array<string,bool>
     */
    private function getPreferenceCenterConfig(): array
    {
        return [
            'showContactFrequency'         => $this->coreParametersHelper->get('show_contact_frequency'),
            'showContactPauseDates'        => $this->coreParametersHelper->get('show_contact_pause_dates'),
            'showContactPreferredChannels' => $this->coreParametersHelper->get('show_contact_preferred_channels'),
            'showContactCategories'        => $this->coreParametersHelper->get('show_contact_categories'),
            'showContactSegments'          => $this->coreParametersHelper->get('show_contact_segments'),
        ];
    }
}
