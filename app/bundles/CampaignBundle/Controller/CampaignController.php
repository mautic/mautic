<?php

namespace Mautic\CampaignBundle\Controller;

use Doctrine\DBAL\Cache\CacheException;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\AssetBundle\Event\AssetExportListEvent;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\CampaignRepository;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Entity\EventRepository;
use Mautic\CampaignBundle\Entity\LeadEventLogRepository;
use Mautic\CampaignBundle\Entity\LeadRepository;
use Mautic\CampaignBundle\Entity\SummaryRepository;
use Mautic\CampaignBundle\EventCollector\EventCollector;
use Mautic\CampaignBundle\EventListener\CampaignActionJumpToEventSubscriber;
use Mautic\CampaignBundle\Form\Type\CampaignShareType;
use Mautic\CampaignBundle\Helper\CampaignSearchScopeProvider;
use Mautic\CampaignBundle\Model\CampaignModel;
use Mautic\CampaignBundle\Model\EventModel;
use Mautic\CampaignBundle\Service\CampaignShareService;
use Mautic\CampaignBundle\Service\PublishStateService;
use Mautic\CategoryBundle\Model\CategoryModel;
use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use Mautic\CoreBundle\Controller\QuickFilterSearchTrait;
use Mautic\CoreBundle\Event\EntityExportEvent;
use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Factory\PageHelperFactoryInterface;
use Mautic\CoreBundle\Form\Type\DateRangeType;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Helper\ExportHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\CoreBundle\Twig\Helper\DateHelper;
use Mautic\EmailBundle\Helper\PlainTextHelper;
use Mautic\FormBundle\Helper\FormFieldHelper;
use Mautic\LeadBundle\Controller\EntityContactsTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\SubmitButton;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class CampaignController extends AbstractStandardFormController
{
    use EntityContactsTrait;
    use QuickFilterSearchTrait;

    /**
     * @var array<string, mixed>
     */
    private array $campaignElements = [];

    /**
     * @var array<string, mixed>
     */
    private array $addedSources = [];

    /**
     * @var array<string, mixed>
     */
    private array $campaignEvents = [];

    /**
     * @var array<string, mixed>
     */
    private array $campaignSources = [];

    /**
     * @var array<string, mixed>
     */
    private array $connections = [];

    /**
     * @var array<string, mixed>
     */
    private array $deletedEvents = [];

    /**
     * @var array<string, mixed>
     */
    private array $deletedSources = [];

    /**
     * @var array<string, mixed>
     */
    private array $listFilters = [];

    /**
     * @var array<string, mixed>
     */
    private array $modifiedEvents = [];

    protected int|string|null $sessionId = null;

    /**
     * @var list<array{command: string, label: string, suffix?: string, default?: bool, translate?: bool}>|null
     */
    private ?array $indexSearchScopes = null;

    public function __construct(
        FormFactoryInterface $formFactory,
        FormFieldHelper $fieldHelper,
        private readonly EventCollector $eventCollector,
        private readonly DateHelper $dateHelper,
        ManagerRegistry $managerRegistry,
        ModelFactory $modelFactory,
        UserHelper $userHelper,
        CoreParametersHelper $coreParametersHelper,
        EventDispatcherInterface $dispatcher,
        Translator $translator,
        FlashBag $flashBag,
        private readonly LoggerInterface $logger,
        private readonly RequestStack $requestStack,
        CorePermissions $security,
        private readonly PublishStateService $publishStateService,
        private readonly CampaignModel $campaignModel,
        private readonly EventModel $eventModel,
        private readonly CategoryModel $categoryModel,
        private readonly CampaignRepository $campaignRepository,
        private readonly SummaryRepository $summaryRepository,
        private readonly LeadEventLogRepository $leadEventLogRepository,
        private readonly EventRepository $eventRepository,
        private readonly LeadRepository $campaignLeadRepository,
    ) {
        parent::__construct($formFactory, $fieldHelper, $managerRegistry, $modelFactory, $userHelper, $coreParametersHelper, $dispatcher, $translator, $flashBag, $requestStack, $security);
    }

    protected function getPermissions(): array
    {
        // set some permissions
        return (array) $this->security->isGranted(
            [
                'campaign:campaigns:viewown',
                'campaign:campaigns:viewother',
                'campaign:campaigns:create',
                'campaign:campaigns:editown',
                'campaign:campaigns:editother',
                'campaign:campaigns:cloneown',
                'campaign:campaigns:cloneother',
                'campaign:campaigns:deleteown',
                'campaign:campaigns:deleteother',
                'campaign:campaigns:publishown',
                'campaign:campaigns:publishother',
                'campaign:imports:create',
            ],
            'RETURN_ARRAY'
        );
    }

    #[Route(
        path: '/s/campaigns/{objectAction}/{objectId}',
        name: 'mautic_campaign_action',
        requirements: ['objectId' => '[a-zA-Z0-9_-]+'],
        defaults: ['objectId' => 0],
    )]
    public function executeAction(Request $request, $objectAction, $objectId = 0, $objectSubId = 0, $objectModel = ''): Response
    {
        return parent::executeAction($request, $objectAction, $objectId, $objectSubId, $objectModel);
    }

    public function batchDeleteAction(Request $request): JsonResponse|RedirectResponse
    {
        return $this->batchDeleteStandard($request);
    }

    public function cloneAction(Request $request, $objectId): JsonResponse|RedirectResponse|Response
    {
        return $this->cloneStandard($request, $objectId);
    }

    /**
     * @param array<int, mixed> $assetList
     */
    private function handleExportDownload(
        ExportHelper $exportHelper,
        string $jsonOutput,
        array $assetList,
        string $exportFileName,
    ): JsonResponse|BinaryFileResponse {
        try {
            $filePath = $exportHelper->writeToZipFile($jsonOutput, $assetList, '');
            $error    = file_exists($filePath) ? null : $filePath;
        } catch (\RuntimeException $exception) {
            $error = $exception->getMessage();
        }

        if (null !== $error) {
            $this->logger->error('Export file could not be created', ['error' => $error]);
            $this->addFlashMessage('mautic.campaign.error.export.file_not_found', ['%path%' => $error], FlashBag::LEVEL_ERROR);

            return new JsonResponse([
                'error'   => $this->translator->trans('mautic.campaign.error.export.file_not_found', ['%path%' => $error], 'flashes'),
                'flashes' => $this->getFlashContent(),
            ], Response::HTTP_BAD_REQUEST);
        }

        return $exportHelper->downloadAsZip($filePath, $exportFileName)->deleteFileAfterSend();
    }

    public function exportAction(ExportHelper $exportHelper, CampaignModel $campaignModel, int $objectId): JsonResponse|BinaryFileResponse|Response
    {
        if (!$this->security->isGranted('campaign:export:enable', 'MATCH_ONE')) {
            $this->logger->error('Access denied for campaign export', ['user' => $this->user->getId()]);

            $this->throwAccessDenied();
        }

        $campaign = $campaignModel->getEntity($objectId);

        if (!$campaign instanceof Campaign) {
            $this->logger->error('Campaign not found for export', ['objectId' => $objectId]);

            return $this->notFound();
        }

        $date           = new \DateTimeImmutable()->format(DateTimeHelper::FORMAT_DB);
        $exportFileName = $this->translator->trans('mautic.campaign.campaign_export_file.name', ['%date%' => $date]);

        $event = new EntityExportEvent(Campaign::ENTITY_NAME, $objectId);
        $event = $this->dispatcher->dispatch($event);
        $data  = $event->getEntities();

        $jsonOutput = json_encode([$data], JSON_PRETTY_PRINT);

        $assetListEvent = new AssetExportListEvent([$data]);
        $assetListEvent = $this->dispatcher->dispatch($assetListEvent);
        $assetList      = $assetListEvent->getList();

        return $this->handleExportDownload($exportHelper, $jsonOutput, $assetList, $exportFileName);
    }

    public function shareAction(Request $request, CampaignModel $campaignModel, CampaignShareService $shareService, ExportHelper $exportHelper, int $objectId): RedirectResponse|BinaryFileResponse|Response
    {
        if (!$this->security->isGranted('campaign:export:enable', 'MATCH_ONE')) {
            $this->throwAccessDenied();
        }

        $campaign = $campaignModel->getEntity($objectId);

        if (!$campaign instanceof Campaign) {
            return $this->notFound();
        }

        $form = $this->createShareForm($campaign);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            return $this->handleShareSubmission($form, $campaign, $shareService, $exportHelper, $objectId);
        }

        // Failed validation: park the uploaded images server-side so the corrected
        // re-submit doesn't lose them (browsers never repopulate file inputs).
        $stashedImages = $form->isSubmitted() ? $this->stashShareImages($form, $shareService) : [];

        return $this->delegateView([
            'viewParameters' => [
                'form'          => $form->createView(),
                'stashedImages' => $stashedImages,
                'campaignName'  => $campaign->getName(),
                'campaignId'    => $campaign->getId(),
            ],
            'contentTemplate' => '@MauticCampaign/Campaign/share_form.html.twig',
            'passthroughVars' => [
                'mauticContent' => 'campaign',
                'route'         => $this->generateUrl('mautic_campaign_action', [
                    'objectAction' => 'share',
                    'objectId'     => $objectId,
                ]),
            ],
        ]);
    }

    private function createShareForm(Campaign $campaign): FormInterface
    {
        // The works-with choices are per major series (5.0, 6.0, 7.0), so map the running
        // version to its series; e.g. 7.2.0-rc must preselect 7.0 or the choice is dropped.
        $mauticVersion = defined('MAUTIC_VERSION') ? MAUTIC_VERSION : '7.0';
        if (preg_match('/^(\d+)\./', $mauticVersion, $matches)) {
            $mauticVersion = $matches[1].'.0';
        }

        $campaignName = $campaign->getName() ?: '';
        $headline     = mb_strlen($campaignName) > 60
            ? mb_substr($campaignName, 0, 57).'...'
            : $campaignName;

        $description = new PlainTextHelper(['width' => 0])
            ->setHtml($campaign->getDescription() ?: '')
            ->getText();

        return $this->createForm(CampaignShareType::class, [
            'title'             => $campaignName,
            'headline'          => $headline,
            'description'       => $description,
            'version'           => '1.0.0',
            'worksWithVersions' => [$mauticVersion],
            'languages'         => ['en'],
        ]);
    }

    /**
     * Keeps valid image uploads (and previously stashed ones) across a failed
     * validation round-trip. Returns stash info keyed by the hidden stash field
     * name, for the template to re-emit tokens and show "kept" hints.
     *
     * @return array<string, array{token: string, name: string}>
     */
    private function stashShareImages(FormInterface $form, CampaignShareService $shareService): array
    {
        $fields = ['bannerImage' => 'bannerImageStash'];
        for ($i = 1; $i <= 8; ++$i) {
            $fields['galleryImage'.$i] = 'galleryImageStash'.$i;
        }

        $stashed = [];
        foreach ($fields as $imageField => $stashField) {
            $file = $form->get($imageField)->getData();
            if ($file instanceof UploadedFile && 0 === \count($form->get($imageField)->getErrors())) {
                $stashed[$stashField] = $shareService->stashImage($file);
                continue;
            }

            // No new upload this round — carry an earlier stash forward if one exists.
            $token = $form->get($stashField)->getData();
            $name  = $shareService->stashedImageName(\is_string($token) ? $token : null);
            if (null !== $name && \is_string($token)) {
                $stashed[$stashField] = ['token' => $token, 'name' => $name];
            }
        }

        return $stashed;
    }

    private function handleShareSubmission(FormInterface $form, Campaign $campaign, CampaignShareService $shareService, ExportHelper $exportHelper, int $objectId): RedirectResponse|BinaryFileResponse|Response
    {
        $formData = $form->getData();

        // Fill image slots from the failed-validation stash when the user didn't
        // pick the files again on the corrected submit.
        $formData['bannerImage'] ??= $shareService->restoreStashedImage($formData['bannerImageStash'] ?? null);
        for ($i = 1; $i <= 8; ++$i) {
            $formData['galleryImage'.$i] ??= $shareService->restoreStashedImage($formData['galleryImageStash'.$i] ?? null);
        }

        $event = new EntityExportEvent(Campaign::ENTITY_NAME, $objectId);
        $event = $this->dispatcher->dispatch($event);
        $data  = $event->getEntities();

        $assetListEvent = new AssetExportListEvent([$data]);
        $assetListEvent = $this->dispatcher->dispatch($assetListEvent);
        $assetList      = $assetListEvent->getList();

        $metadata = $shareService->buildShareMetadata($formData);

        /** @var SubmitButton $publishButton */
        $publishButton = $form->get('publish');

        if ($publishButton->isClicked()) {
            // The transient ZIP is fetched same-origin by the browser, then forwarded to the
            // marketplace popup via postMessage. The marketplace never sees the Mautic URL,
            // which sidesteps SSRF and firewall concerns of the previous pull-based flow.
            $archiveUrl   = $shareService->share($campaign, $data, $assetList, $metadata);
            $marketplace  = $shareService->getMarketplaceUrl();

            return $this->delegateView([
                'viewParameters' => [
                    'archiveUrl'      => $archiveUrl,
                    'marketplaceUrl'  => $marketplace,
                    'campaignName'    => $campaign->getName(),
                    'campaignId'      => $campaign->getId(),
                ],
                'contentTemplate' => '@MauticCampaign/Campaign/share_redirect.html.twig',
                'passthroughVars' => ['mauticContent' => 'campaign'],
            ]);
        }

        $date           = new \DateTimeImmutable()->format(DateTimeHelper::FORMAT_DB);
        $exportFileName = $this->translator->trans('mautic.campaign.campaign_export_file.name', ['%date%' => $date]);
        // Same archive as the publish flow, so the Download button also carries the
        // banner and gallery images attached in the form.
        $filePath       = $shareService->buildShareZip($campaign, $data, $assetList, $metadata);

        return $exportHelper->downloadAsZip($filePath, $exportFileName);
    }

    public function batchExportAction(Request $request, ExportHelper $exportHelper): JsonResponse|BinaryFileResponse|Response
    {
        // set some permissions
        $permissions = $this->security->isGranted(
            [
                'campaign:campaigns:viewown',
                'campaign:campaigns:viewother',
                'campaign:campaigns:create',
                'campaign:campaigns:editown',
                'campaign:campaigns:editother',
                'campaign:campaigns:deleteown',
                'campaign:campaigns:deleteother',
            ],
            'RETURN_ARRAY'
        );

        if (!$permissions['campaign:campaigns:viewown'] && !$permissions['campaign:campaigns:viewother']) {
            $this->throwAccessDenied();
        } elseif (!$this->security->isGranted('campaign:export:enable', 'MATCH_ONE')) {
            $this->throwAccessDenied();
        }

        $session     = $request->getSession();
        $filter      = $session->get('mautic.campaign.filter', '');
        $orderByDir  = $session->get('mautic.campaign.orderbydir', 'ASC');

        $ids            = $request->attributes->all()['ids'] ?? $request->query->all()['ids'] ?? $request->request->all()['ids'] ?? null;
        $date           = new \DateTimeImmutable()->format(DateTimeHelper::FORMAT_DB);
        $exportFileName = $this->translator->trans('mautic.campaign.campaign_export_file.name', ['%date%' => $date]);
        $objectIds      = json_decode($ids, true);

        if (empty($ids)) {
            $args = [
                'filter'           => $filter,
                'orderBy'          => 'c.id',
                'orderByDir'       => $orderByDir,
                'ignore_paginator' => true, // to get full result, not paginated
            ];

            // Query campaigns
            $campaigns = $this->campaignRepository->getEntities($args);

            // Get campaign IDs
            $objectIds = array_map(fn (Campaign $campaign): int => $campaign->getId(), $campaigns);
        }

        $allData = [];

        if (empty($objectIds)) {
            $this->addFlashMessage('mautic.campaign.error.export.no_campaigns_selected', [], FlashBag::LEVEL_WARNING);

            return new JsonResponse([
                'error'   => $this->translator->trans('mautic.campaign.error.export.no_campaigns_selected', [], 'flashes'),
                'flashes' => $this->getFlashContent(),
            ], Response::HTTP_BAD_REQUEST);
        }

        foreach ($objectIds as $objectId) {
            $event = new EntityExportEvent(Campaign::ENTITY_NAME, (int) $objectId);
            $event = $this->dispatcher->dispatch($event);
            $data  = $event->getEntities();

            if (!empty($data)) {
                $allData[] = $data;
            }
        }

        $assetListEvent = new AssetExportListEvent($allData);
        $assetListEvent = $this->dispatcher->dispatch($assetListEvent);
        $assetList      = $assetListEvent->getList();

        $jsonOutput = json_encode($allData, JSON_PRETTY_PRINT);

        return $this->handleExportDownload($exportHelper, $jsonOutput, $assetList, $exportFileName);
    }

    /**
     * @param int|null   $count
     */
    #[Route(
        path: '/s/campaigns/view/{objectId}/contact/{page}',
        name: 'mautic_campaign_contacts',
        requirements: ['page' => '\d+', 'objectId' => '[a-zA-Z0-9_-]+'],
        defaults: ['page' => 0, 'objectId' => 0],
    )]
    public function contactsAction(
        Request $request,
        PageHelperFactoryInterface $pageHelperFactory,
        int|string $objectId,
        int $page = 1,
        $count = null,
        ?\DateTimeInterface $dateFrom = null,
        ?\DateTimeInterface $dateTo = null,
    ): Response {
        $session = $request->getSession();
        $session->set('mautic.campaign.contact.page', $page);

        $permissions = [
            'campaign:campaigns:view',
            'lead:leads:viewown',
            'lead:leads:viewother',
        ];

        return $this->generateContactsGrid(
            $request,
            $pageHelperFactory,
            $objectId,
            $page,
            $permissions,
            'campaign',
            'campaign_leads',
            null,
            'campaign_id',
            ['manually_removed' => 0],
            null,
            null,
            [],
            null,
            'entity.lead_id',
            'DESC',
            $count,
            $dateFrom,
            $dateTo
        );
    }

    #[Route(
        path: '/s/campaigns/event/stats/{objectId}/{dateFromValue}/{dateToValue}',
        name: 'mautic_campaign_event_stats',
        requirements: ['objectId' => '[a-zA-Z0-9_-]+'],
        defaults: ['objectId' => 0],
    )]
    public function eventStatsAction(int $objectId, string $dateFromValue, string $dateToValue): JsonResponse
    {
        $response        = [];
        // CRITICAL: Always include deleted events in individual tabs by setting ignoreDeleted=false
        // This ensures deleted events appear in the action/decision/condition tabs
        $events          = $this->eventRepository->getCampaignEvents($objectId, false);

        $dateFrom        = null;
        $dateTo          = null;
        if ($this->coreParametersHelper->get('campaign_by_range')) {
            $dateFrom = new \DateTimeImmutable($dateFromValue);
            $dateTo   = new \DateTimeImmutable($dateToValue);
            $dateTo   = $dateTo->modify('+1 day');
        }

        $hasCampaignLeads = $this->campaignRepository->hasCampaignLeads($objectId, (int) $this->coreParametersHelper->get('campaign_event_cache_ttl'));
        $logCounts        = $this->processCampaignLogCounts($objectId, $dateFrom, $dateTo);

        $campaignLogCounts          = $logCounts['campaignLogCounts'] ?? [];
        $campaignLogCountsProcessed = $logCounts['campaignLogCountsProcessed'] ?? [];

        $this->processCampaignEvents($events, $hasCampaignLeads, $campaignLogCounts, $campaignLogCountsProcessed);
        $this->addSchedulingLabels($events);
        $sortedEvents           = $this->processCampaignEventsFromParentCondition($events);

        $sourcesList     = $this->campaignModel->getSourceLists(null, false, true);
        $campaign        = $this->campaignModel->getEntity($objectId);
        $this->prepareCampaignSourcesForEdit($objectId, $sourcesList, true);
        // Filter out deleted events for the preview (but keep them for action/decision/condition tabs)
        $previewEvents = array_filter($events, fn (array $event): bool => empty($event['deleted']));

        $response['preview']    = trim(
            $this->renderView(
                '@MauticCampaign/Campaign/_preview.html.twig',
                [
                    'campaignId'      => $objectId,
                    'campaign'        => $campaign,
                    'campaignEvents'  => $previewEvents,
                    'campaignSources' => $this->campaignSources,
                    'eventSettings'   => $this->eventCollector->getEventsArray(),
                    'canvasSettings'  => $campaign->getCanvasSettings(),
                ]
            )
        );
        $response['decisions']  = trim($this->renderView('@MauticCampaign/Campaign/_events.html.twig', ['events' => $sortedEvents['decision']]));
        $response['actions']    = trim($this->renderView('@MauticCampaign/Campaign/_events.html.twig', ['events' => $sortedEvents['action']]));
        $response['conditions'] = trim($this->renderView('@MauticCampaign/Campaign/_events.html.twig', ['events' => $sortedEvents['condition']]));

        return new JsonResponse(array_filter($response));
    }

    #[Route(
        path: '/s/campaigns/graph/{objectId}/{dateFrom}/{dateTo}',
        name: 'mautic_campaign_graph',
        requirements: ['objectId' => '[a-zA-Z0-9_-]+'],
        defaults: ['objectId' => 0],
    )]
    public function graphAction(Request $request, int $objectId, string $dateFrom, string $dateTo): Response
    {
        $dateRangeValues = ['date_from' => $dateFrom, 'date_to' => $dateTo];
        $action          = $this->generateUrl('mautic_campaign_action', ['objectAction' => 'view', 'objectId' => $objectId]);
        $dateRangeForm   = $this->formFactory->create(DateRangeType::class, $dateRangeValues, ['action' => $action]);
        $stats           = $this->campaignModel->getCampaignMetricsLineChartData(
            null,
            new \DateTime($dateRangeForm->get('date_from')->getData()),
            new \DateTime($dateRangeForm->get('date_to')->getData()),
            null,
            ['campaign_id' => $objectId]
        );

        return $this->ajaxAction(
            $request,
            [
                'contentTemplate' => '@MauticCampaign/Campaign/graph.html.twig',
                'viewParameters'  => [
                    'campiagnId'    => $objectId,
                    'stats'         => $stats,
                    'dateRangeForm' => $dateRangeForm->createView(),
                ],
            ]
        );
    }

    public function deleteAction(Request $request, $objectId): JsonResponse|RedirectResponse
    {
        return $this->deleteStandard($request, $objectId);
    }

    public function editAction(Request $request, $objectId, bool $ignorePost = false): JsonResponse|RedirectResponse|Response
    {
        return $this->editStandard($request, $objectId, $ignorePost);
    }

    #[Route(
        path: '/s/campaigns/{page}',
        name: 'mautic_campaign_index',
        requirements: ['page' => '\d+'],
        defaults: ['page' => 0],
    )]
    public function indexAction(Request $request, CampaignSearchScopeProvider $campaignSearchScopeProvider, ?int $page = null): Response
    {
        $this->indexSearchScopes = $campaignSearchScopeProvider->getScopes();

        return $this->indexStandard($request, $page);
    }

    protected function getDefaultOrderColumn(): string
    {
        return 'dateModified';
    }

    protected function getDefaultOrderDirection(): string
    {
        return 'DESC';
    }

    /**
     * Generates new form and processes post data.
     */
    public function newAction(Request $request): Response
    {
        $campaign = $this->campaignModel->getEntity();

        if (!$this->security->isGranted('campaign:campaigns:create')) {
            $this->throwAccessDenied();
        }

        // set the page we came from
        $page = $request->getSession()->get('mautic.campaign.page', 1);

        $options = $this->getEntityFormOptions();
        $action  = $this->generateUrl('mautic_campaign_action', ['objectAction' => 'new']);
        $form    = $this->campaignModel->createForm($campaign, $action, $options);

        // /Check for a submitted form and process it
        $isPost = 'POST' === $request->getMethod();
        $this->beforeFormProcessed($campaign, $form, 'new', $isPost);

        if ($isPost) {
            $valid = false;
            if (!$cancelled = $this->isFormCancelled($form)) {
                if ($valid = $this->isFormValid($form)) {
                    if ($valid = $this->beforeEntitySave($campaign, $form, 'new')) {
                        $campaign->setDateModified(new \DateTime());
                        $this->campaignModel->saveEntity($campaign);
                        $this->afterEntitySave($campaign, $form, 'new', $valid);

                        $viewParameters = ['objectId' => $campaign->getId(), 'objectAction' => 'view'];
                        $returnUrl      = $this->generateUrl('mautic_campaign_action', $viewParameters);
                        $template       = self::class.'::viewAction';
                    }
                }

                $this->afterFormProcessed($valid, $campaign, $form, 'new');
            } else {
                $viewParameters = ['page' => $page];
                $returnUrl      = $this->generateUrl($this->getIndexRoute(), $viewParameters);
                $template       = self::class.'::indexAction';
            }

            $passthrough = [
                'mauticContent' => 'cammpaign',
            ];

            if ($isInPopup = isset($form['updateSelect'])) {
                $template    = false;
                $passthrough = array_merge(
                    $passthrough,
                    $this->getUpdateSelectParams($form['updateSelect']->getData(), $campaign)
                );
            }

            if ($cancelled || ($valid && !$this->isFormApplied($form))) {
                if ($isInPopup) {
                    $passthrough['closeModal'] = true;
                }

                return $this->postActionRedirect(
                    $this->getPostActionRedirectArguments(
                        [
                            'returnUrl'       => $returnUrl,
                            'viewParameters'  => $viewParameters,
                            'contentTemplate' => $template,
                            'passthroughVars' => $passthrough,
                            'entity'          => $campaign,
                        ],
                        'new'
                    )
                );
            }
            if ($valid && $this->isFormApplied($form)) {
                return $this->editAction($request, $campaign->getId(), true);
            }
        }

        $delegateArgs = [
            'viewParameters' => [
                'permissionBase'  => $this->campaignModel->getPermissionBase(),
                'mauticContent'   => 'campaign',
                'actionRoute'     => 'mautic_campaign_action',
                'indexRoute'      => 'mautic_campaign_index',
                'tablePrefix'     => 'c',
                'modelName'       => 'campaign',
                'translationBase' => $this->getTranslationBase(),
                'tmpl'            => $request->isXmlHttpRequest() ? $request->attributes->all()['tmpl'] ?? $request->query->all()['tmpl'] ?? $request->request->all()['tmpl'] ?? 'index' : 'index',
                'entity'          => $campaign,
                'form'            => $this->getFormView($form, 'new'),
            ],
            'contentTemplate' => '@MauticCampaign/Campaign/form.html.twig',
            'passthroughVars' => [
                'mauticContent' => 'campaign',
                'route'         => $this->generateUrl(
                    'mautic_campaign_action',
                    [
                        'objectAction' => (!empty($valid) ? 'edit' : 'new'), // valid means a new form was applied
                        'objectId'     => ($campaign) ? $campaign->getId() : 0,
                    ]
                ),
                'validationError' => $this->getFormErrorForBuilder($form),
            ],
            'entity' => $campaign,
            'form'   => $form,
        ];

        return $this->delegateView(
            $this->getViewArguments($delegateArgs, 'new')
        );
    }

    public function viewAction(Request $request, $objectId): JsonResponse|Response
    {
        // For the preview/visual view, get only non deleted events.
        // but the action/decision/condition tabs can show deleted events with the proper labeling
        $result = $this->viewStandard($request, $objectId, $this->getModelName(), null, null, 'campaign');

        // If the response contains events and is a form view, make sure deleted events are marked
        if ($result instanceof Response && $this->campaignEvents) {
            // Pre-filter the campaign events for the preview tab (in case something was missed)
            $this->campaignEvents = array_filter($this->campaignEvents, fn (array $event): bool => empty($event['deleted']));

            $this->campaignElements['campaignEvents'] = $this->campaignEvents;
        }

        return $result;
    }

    /**
     * @param Campaign $campaign
     * @param Campaign $oldCampaign
     */
    protected function afterEntityClone($campaign, object $oldCampaign): array
    {
        $tempId   = 'mautic_'.sha1(uniqid((string) mt_rand(), true));
        $objectId = $oldCampaign->getId();

        // Get the events that need to be duplicated as well
        $events = $oldCampaign->getEvents()->toArray();

        $campaign->setIsPublished(false);

        // Clone the campaign's events
        /** @var Event $event */
        foreach ($events as $event) {
            $tempEventId = 'new'.$event->getId();

            $clone = clone $event;
            $clone->nullId();
            $clone->setCampaign($campaign);
            $clone->setTempId($tempEventId);

            // Just wipe out the parent as it'll be generated when the cloned entity is saved
            $clone->setParent();

            if (CampaignActionJumpToEventSubscriber::EVENT_NAME === $clone->getType()) {
                // Update properties to point to the new temp ID
                $properties                = $clone->getProperties();
                $properties['jumpToEvent'] = 'new'.$properties['jumpToEvent'];

                $clone->setProperties($properties);
            }

            $campaign->addEvent($tempEventId, $clone);
        }

        // Update canvas settings with new event ids
        $canvasSettings = $campaign->getCanvasSettings();
        if (isset($canvasSettings['nodes'])) {
            foreach ($canvasSettings['nodes'] as &$node) {
                // Only events and not lead sources
                if (is_numeric($node['id'])) {
                    $node['id'] = 'new'.$node['id'];
                }
            }
        }

        if (isset($canvasSettings['connections'])) {
            foreach ($canvasSettings['connections'] as &$c) {
                // Only events and not lead sources
                if (is_numeric($c['sourceId'])) {
                    $c['sourceId'] = 'new'.$c['sourceId'];
                }

                // Only events and not lead sources
                if (is_numeric($c['targetId'])) {
                    $c['targetId'] = 'new'.$c['targetId'];
                }
            }
        }

        // Simulate edit
        $campaign->setCanvasSettings($canvasSettings);
        $tempId = $this->getCampaignSessionId($campaign, 'clone', $tempId);

        $campaignSources = $this->campaignModel->getLeadSources($objectId);
        $this->prepareCampaignSourcesForEdit($tempId, $campaignSources);

        return [];
    }

    /**
     * @param bool|null $persistConnections
     */
    protected function afterEntitySave(object $entity, FormInterface $form, string $action, $persistConnections = null): void
    {
        if ($persistConnections) {
            // Update canvas settings with new event IDs then save
            $this->connections = $this->campaignModel->setCanvasSettings($entity, $this->connections);
        } else {
            // Just update and add to entity
            $this->connections = $this->campaignModel->setCanvasSettings($entity, $this->connections, false, $this->modifiedEvents);
        }
    }

    /**
     * @param Campaign $entity
     */
    protected function afterFormProcessed($isValid, object $entity, FormInterface $form, string $action, bool $isClone = false): void
    {
        if (!$isValid) {
            // Add the canvas settings to the entity to be able to rebuild it
            $this->afterEntitySave($entity, $form, $action, false);
        } else {
            $this->sessionId = $entity->getId();
        }
    }

    /**
     * This method is called before and after form is submitted.
     *
     * @param Campaign $entity
     */
    protected function beforeFormProcessed(object $entity, FormInterface $form, string $action, bool $isPost, $objectId = null, bool $isClone = false): void
    {
        $sessionId = $this->getCampaignSessionId($entity, $action, $objectId);

        if ($isPost) {
            // fetch data from form - use all() to get array data
            $requestData = $this->requestStack->getCurrentRequest()->request->all();
            $campaign    = $requestData['campaign'] ?? [];

            $campaignElements = $campaign['campaignElements'] ?? [];

            // First load existing events to ensure we have complete data
            if (!$isClone && $entity->getId()) {
                $this->prepareCampaignEventsForEdit($entity, $sessionId, $isClone);
            }

            // set global elements (this may override some events with form data)
            $this->setCampaignElements($campaignElements, $isClone);

            $this->campaignModel->setCanvasSettings($entity, $this->connections, false, $this->modifiedEvents);
            $this->prepareCampaignSourcesForEdit($sessionId, $this->campaignSources, true);
        } else {
            if (!$isClone) {
                // clear out existing fields in case the form was refreshed, browser closed, etc
                $this->modifiedEvents = $this->campaignSources = [];

                if ($entity->getId()) {
                    $campaignSources = $this->campaignModel->getLeadSources($entity->getId());
                    $this->prepareCampaignSourcesForEdit($sessionId, $campaignSources);
                } else {
                    $this->campaignElements['modifiedSources']  = [];
                    $this->campaignElements['campaignSources']  = [];
                }
            }

            $this->deletedEvents = [];
            $this->prepareCampaignEventsForEdit($entity, $sessionId, $isClone);

            $form->get('sessionId')->setData($sessionId);
            $this->campaignElements['canvasSettings'] = $entity->getCanvasSettings();
            $form->get('campaignElements')->setData(json_encode($this->campaignElements));
        }
    }

    /**
     * Method to take JSON string or array of campaignElements and set all global variables.
     *
     * @param string|array<string, mixed> $campaignElements
     */
    private function setCampaignElements(string|array $campaignElements, bool $isClone = false): void
    {
        // sets the global campaignElements
        if (is_string($campaignElements)) {
            $this->campaignElements = json_decode($campaignElements, true);
        } else {
            $this->campaignElements = $campaignElements;
        }

        // set added/updated events - comes from global campaignElements which was set above
        $this->setCampaignEvents();
        // set added/updated sources - comes from global campaignElements which was set above
        $this->setCampaignSources($isClone);

        $this->connections = $this->campaignElements['canvasSettings'] ?? [];
    }

    /**
     * @param Campaign $entity
     */
    protected function beforeEntitySave(object $entity, FormInterface $form, string $action, $objectId = null, bool $isClone = false): bool
    {
        if ([] === $this->campaignEvents) {
            // set the error
            $form->addError(
                new FormError(
                    $this->translator->trans('mautic.campaign.form.events.notempty', [], 'validators')
                )
            );

            return false;
        }

        if (empty($this->campaignSources['lists']) && empty($this->campaignSources['forms'])) {
            // set the error
            $form->addError(
                new FormError(
                    $this->translator->trans('mautic.campaign.form.sources.notempty', [], 'validators')
                )
            );

            return false;
        }

        if ($isClone) {
            $this->setCampaignSources($isClone);
            $this->campaignModel->setLeadSources($entity, $this->campaignElements['campaignSources'], []);
            // If this is a clone, we need to save the entity first to properly build the events, sources and canvas settings
            $this->campaignRepository->saveEntity($entity);
            // Set as new so that timestamps are still hydrated
            $entity->setNew();
            $this->sessionId = $entity->getId();
        }

        // Set lead sources
        $this->campaignModel->setLeadSources($entity, $this->addedSources, $this->deletedSources);

        // Build and set Event entities
        $this->campaignModel->setEvents($entity, $this->campaignEvents, $this->connections, $this->deletedEvents);

        if ('edit' === $action) {
            if ([] !== $this->deletedEvents) {
                $this->eventModel->deleteEvents($entity->getEvents()->toArray(), $this->deletedEvents);
            }
        }

        return true;
    }

    protected function campaignModel(): CampaignModel
    {
        return $this->campaignModel;
    }

    /**
     * @param string|int|null $objectId
     *
     * @return int|string|null
     */
    protected function getCampaignSessionId(Campaign $campaign, string $action, $objectId = null)
    {
        if (null !== $this->sessionId) {
            return $this->sessionId;
        }

        $sessionId = null;
        if ($objectId) {
            $sessionId = $objectId;
        } elseif ('new' === $action) {
            $sessionId = 'mautic_'.sha1(uniqid((string) mt_rand(), true));
            if ($this->requestStack->getCurrentRequest()->request->has('campaign')) {
                $campaign  = $this->requestStack->getCurrentRequest()->request->all()['campaign'] ?? [];
                $sessionId = $campaign['sessionId'] ?? $sessionId;
            }
        } elseif ('edit' === $action) {
            $sessionId = $campaign->getId();
        }

        $this->sessionId = $sessionId;

        return $sessionId;
    }

    protected function getTemplateBase(): string
    {
        return '@MauticCampaign/Campaign';
    }

    /**
     * @return array{0: int, 1: array<int, mixed>}
     */
    protected function getIndexItems($start, $limit, $filter, $orderBy, $orderByDir, array $args = []): array
    {
        $sourceLists = $this->campaignModel->getSourceLists();
        $categories           = $this->categoryModel->getLookupResults('campaign', '', 0);
        $categoryFilterPrefix = $this->translator->trans('mautic.core.searchcommand.category');
        $listFilters          = [
            'filters' => [
                'placeholder' => $this->translator->trans('mautic.campaign.filter.placeholder'),
                'multiple'    => true,
                'groups'      => [
                    'mautic.campaign.leadsource.form' => [
                        'options' => $sourceLists['forms'],
                        'prefix'  => 'form',
                    ],
                    'mautic.campaign.leadsource.list' => [
                        'options' => $sourceLists['lists'],
                        'prefix'  => 'list',
                    ],
                    'mautic.core.filter.categories'     => [
                        'options' => $categories,
                        'prefix'  => $categoryFilterPrefix,
                    ],
                ],
            ],
        ];

        $currentFilters          = $this->getCurrentCampaignListFilters();
        $filter['string']        = $this->stripQuickFilterTokensFromSearch((string) ($filter['string'] ?? ''), $this->getQuickFilterSearchTerms($currentFilters));
        [$joinLists, $joinForms] = $this->applyCampaignListFilters($currentFilters, $categories, $categoryFilterPrefix, $listFilters, $filter);

        // Store for customizeViewArguments
        $this->listFilters = $listFilters;

        return parent::getIndexItems(
            $start,
            $limit,
            $filter,
            $orderBy,
            $orderByDir,
            [
                'joinLists' => $joinLists,
                'joinForms' => $joinForms,
            ]
        );
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function getCurrentCampaignListFilters(): array
    {
        $session        = $this->getCurrentRequest()->getSession();
        $currentFilters = $session->get('mautic.campaign.list_filters', []);
        $updatedFilters = $this->requestStack->getCurrentRequest()->attributes->all()['filters'] ?? $this->requestStack->getCurrentRequest()->query->all()['filters'] ?? $this->requestStack->getCurrentRequest()->request->all()['filters'] ?? false;

        if (!is_array($currentFilters)) {
            $currentFilters = [];
        }

        if ($updatedFilters) {
            $currentFilters = $this->parseCampaignListFilters($updatedFilters);
        }

        $session->set('mautic.campaign.list_filters', $currentFilters);

        return $currentFilters;
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function parseCampaignListFilters(mixed $updatedFilters): array
    {
        $newFilters = [];

        if (!is_string($updatedFilters)) {
            return $newFilters;
        }

        $decodedFilters = json_decode($updatedFilters, true);

        if (!is_array($decodedFilters)) {
            return $newFilters;
        }

        foreach ($decodedFilters as $updatedFilter) {
            if (!is_string($updatedFilter) || !str_contains($updatedFilter, ':')) {
                continue;
            }

            [$clmn, $fltr]       = explode(':', $updatedFilter, 2);
            $newFilters[$clmn][] = $fltr;
        }

        return $newFilters;
    }

    /**
     * @param array<string, array<int, string>> $currentFilters
     *
     * @return string[]
     */
    private function getQuickFilterSearchTerms(array $currentFilters): array
    {
        $terms = [];
        foreach ($currentFilters as $type => $values) {
            foreach ($values as $value) {
                $terms[] = $type.':'.$value;
            }
        }

        return $terms;
    }

    /**
     * @param array<string, array<int, string>>       $currentFilters
     * @param array<int|string, array<string, mixed>> $categories
     * @param array<string, mixed>                    $listFilters
     * @param array<string, mixed>                    $filter
     *
     * @return array{0: bool, 1: bool}
     */
    private function applyCampaignListFilters(array $currentFilters, array $categories, string $categoryFilterPrefix, array &$listFilters, array &$filter): array
    {
        $joinLists = false;
        $joinForms = false;

        if ([] !== $currentFilters) {
            $listAliases = [];
            $catIds = [];
            $formIds = [];

            foreach ($currentFilters as $type => $typeFilters) {
                $type = $type === $categoryFilterPrefix ? 'category' : $type;
                $key  = match ($type) {
                    'list'     => 'mautic.campaign.leadsource.list',
                    'form'     => 'mautic.campaign.leadsource.form',
                    'category' => 'mautic.core.filter.categories',
                    default    => $type,
                };
                $listFilters['filters']['groups'][$key]['values'] = $typeFilters;

                $this->processTypeFilters($type, $typeFilters, $categories, $listAliases, $formIds, $catIds);
            }

            $joinLists = $this->appendCampaignFilter($filter, 'l.alias', $listAliases);
            $joinForms = $this->appendCampaignFilter($filter, 'f.id', $formIds);
            $this->appendCampaignFilter($filter, 'cat.id', $catIds);
        }

        return [$joinLists, $joinForms];
    }

    /**
     * @param array<string, mixed>   $filter
     * @param array<int, int|string> $values
     */
    private function appendCampaignFilter(array &$filter, string $column, array $values): bool
    {
        $hasValues = [] !== $values;

        if ($hasValues) {
            $filter['force'][] = [
                'column' => $column,
                'expr'   => 'in',
                'value'  => $values,
            ];
        }

        return $hasValues;
    }

    protected function getModelName(): string
    {
        return 'campaign';
    }

    /**
     * Set events from form data.
     */
    private function setCampaignEvents(): void
    {
        $this->modifiedEvents = (array) ($this->campaignElements['modifiedEvents'] ?? []);
        $this->deletedEvents  = (array) ($this->campaignElements['deletedEvents'] ?? []);

        // Extract IDs from deleted events and use as keys for filtering
        $deletedEventIds = array_column($this->deletedEvents, 'id');
        $deletedEventIds = [] !== $deletedEventIds ? array_fill_keys($deletedEventIds, true) : [];

        $this->campaignEvents = array_diff_key($this->modifiedEvents, $deletedEventIds);
    }

    /**
     * Set sources from form data.
     */
    private function setCampaignSources(bool $isClone = false): void
    {
        $campaignSources = $this->normalizeCampaignSources((array) ($this->campaignElements['campaignSources'] ?? []));
        $modifiedSources = $this->normalizeCampaignSources((array) ($this->campaignElements['modifiedSources'] ?? []));

        if ($campaignSources === $modifiedSources) {
            if ($isClone) {
                // Clone hasn't saved the sources yet so return the current list as added
                $this->addedSources = $this->campaignSources = $campaignSources;
            } else {
                $this->campaignSources = $campaignSources;
            }
        } else {
            // Deleted sources
            foreach ($campaignSources as $type => $sources) {
                if (isset($modifiedSources[$type])) {
                    $this->deletedSources[$type] = array_diff_key($sources, $modifiedSources[$type]);
                } else {
                    $this->deletedSources[$type] = $sources;
                }
            }

            // Added sources
            foreach ($modifiedSources as $type => $sources) {
                if (isset($campaignSources[$type])) {
                    $this->addedSources[$type] = array_diff_key($sources, $campaignSources[$type]);
                } else {
                    $this->addedSources[$type] = $sources;
                }
            }
            $this->campaignSources = $modifiedSources;
        }
    }

    /**
     * @param array<string, array<int|string, mixed>> $sources
     *
     * @return array<string, array<int, mixed>>
     */
    private function normalizeCampaignSources(array $sources): array
    {
        $normalizedSources = [];

        foreach ($sources as $type => $typeSources) {
            if (!is_array($typeSources)) {
                continue;
            }

            foreach ($typeSources as $sourceId => $label) {
                if (!ctype_digit((string) $sourceId)) {
                    continue;
                }

                $normalizedSources[$type][(int) $sourceId] = $label;
            }
        }

        return $normalizedSources;
    }

    /**
     * @throws CacheException
     */
    protected function getViewArguments(array $args, string $action): array
    {
        switch ($action) {
            case 'index':
                $args['viewParameters']['filters']     = $this->listFilters;
                $args['viewParameters']['permissions'] = array_merge(
                    $args['viewParameters']['permissions'],
                    $this->security->isGranted(
                        'campaign:imports:create',
                        'RETURN_ARRAY',
                        null,
                        true
                    )
                );
                $args['viewParameters']['enableExportPermission'] = $this->security->isAdmin() || $this->security->isGranted('campaign:export:enable', 'MATCH_ONE');
                if (null !== $this->indexSearchScopes) {
                    $args['viewParameters']['searchScopes'] = $this->indexSearchScopes;
                    $this->indexSearchScopes                = null;
                }
                break;
            case 'view':
                /** @var Campaign $entity */
                $entity   = $args['entity'];
                $objectId = $args['objectId'];
                // Init the date range filter form
                $dateRangeValues     = $this->requestStack->getCurrentRequest()->attributes->all()['daterange'] ?? $this->requestStack->getCurrentRequest()->query->all()['daterange'] ?? $this->requestStack->getCurrentRequest()->request->all()['daterange'] ?? [];
                $action              = $this->generateUrl('mautic_campaign_action', ['objectAction' => 'view', 'objectId' => $objectId]);
                $dateRangeForm       = $this->formFactory->create(DateRangeType::class, $dateRangeValues, ['action' => $action]);
                $isEmailStatsEnabled = (bool) $this->coreParametersHelper->get('campaign_email_stats_enabled', true);
                $showEmailStats      = $isEmailStatsEnabled && $entity->isEmailCampaign();

                $contactCounts = $this->campaignLeadRepository->getCampaignContactCounts([$entity->getId()]);
                $contactCount  = (int) ($contactCounts[0]['contact_count'] ?? 0);

                $args['viewParameters'] = array_merge(
                    $args['viewParameters'],
                    [
                        'campaign'         => $entity,
                        'sources'          => $this->campaignModel->getLeadSources($entity),
                        'showEmailStats'   => $showEmailStats,
                        'dateRangeForm'    => $dateRangeForm->createView(),
                        'campaignElements' => $this->campaignElements,
                        'lastPublishDate'  => $this->publishStateService->getLastPublishDate($entity),
                        'contactCount'     => $contactCount,
                    ]
                );
                break;
            case 'new':
            case 'edit':
                $session                = $this->getCurrentRequest()->getSession();
                $args['viewParameters'] = array_merge(
                    $args['viewParameters'],
                    [
                        'eventSettings'    => $this->eventCollector->getEventsArray(),
                        'campaignEvents'   => $this->campaignEvents,
                        'campaignSources'  => $this->campaignSources,
                        'deletedEvents'    => $this->deletedEvents,
                        'hasEventClone'    => $session->has('mautic.campaign.events.clone.storage'),
                        'campaignElements' => $this->campaignElements,
                    ]
                );
                break;
        }

        return $args;
    }

    /**
     * @param Campaign $entity
     *
     * @return mixed[]
     */
    protected function prepareCampaignEventsForEdit(object $entity, $objectId, bool $isClone = false): array
    {
        // load existing events into session
        $campaignEvents = [];

        /** @var Event[] $existingEvents */
        $existingEvents = $entity->getEvents()->toArray();

        foreach ($existingEvents as $existingEvent) {
            // remove deleted events from existing events
            if (!empty($existingEvent->getDeleted())) {
                continue;
            }
            $event = $existingEvent->convertToArray();
            if ($isClone) {
                $id          = $existingEvent->getTempId();
                $event['id'] = $id;
            } else {
                $id = $existingEvent->getId();
            }

            unset($event['campaign']);
            unset($event['children']);
            unset($event['parent']);
            unset($event['log']);

            $label = $this->getSchedulingLabel($event);
            if (null !== $label) {
                $event['label'] = $label;
            }

            $event['isRedirectTarget'] = $existingEvent->isRedirectTarget();

            $campaignEvents[$id] = $event;
        }

        $this->modifiedEvents                     = $this->campaignEvents                     = $campaignEvents;
        $this->campaignElements['modifiedEvents'] = $campaignEvents;
        $this->campaignElements['campaignEvents'] = $campaignEvents;

        return [];
    }

    protected function prepareCampaignSourcesForEdit($objectId, $campaignSources, bool $isPost = false): void
    {
        $this->campaignSources = [];
        if (is_array($campaignSources)) {
            foreach ($campaignSources as $type => $sources) {
                if (!empty($sources)) {
                    $sourceList                   = $this->campaignModel->getSourceLists($type, false, true);
                    $this->campaignSources[$type] = [
                        'sourceType' => $type,
                        'campaignId' => $objectId,
                        'names'      => implode(', ', array_intersect_key($sourceList, $sources)),
                    ];
                }
            }
        }

        if (!$isPost) {
            $this->campaignElements['campaignSources']  = $campaignSources;
            $this->campaignElements['modifiedSources']  = $campaignSources;
        }
    }

    /**
     * @return array{campaignLogCounts: array<int|string, array<int|string, int|string>>, campaignLogCountsProcessed: array<int|string, array<int|string, int|string>>}
     *
     * @throws CacheException
     */
    private function processCampaignLogCounts(int $id, ?\DateTimeImmutable $dateFrom, ?\DateTimeImmutable $dateTo): array
    {
        if ($this->coreParametersHelper->get('campaign_use_summary')) {
            $campaignLogCounts          = $this->summaryRepository->getCampaignLogCounts($id, $dateFrom, $dateTo);
            $campaignLogCountsProcessed = $this->getCampaignLogCountsProcessed($campaignLogCounts);
        } else {
            $cacheTTL = (int) $this->coreParametersHelper->get('campaign_event_cache_ttl');
            $campaignLogCounts          = $this->leadEventLogRepository->getCampaignLogCounts($id, false, false, false, $dateFrom, $dateTo, null, $cacheTTL);
            $campaignLogCountsProcessed = $this->leadEventLogRepository->getCampaignLogCounts($id, true, false, false, $dateFrom, $dateTo, null, $cacheTTL);
        }

        return [
            'campaignLogCounts'          => $campaignLogCounts,
            'campaignLogCountsProcessed' => $campaignLogCountsProcessed,
        ];
    }

    /**
     * @param array<int, array<int|string, int|string>>        $events
     * @param array<int|string, array<int|string, int|string>> $campaignLogCounts
     * @param array<int|string, array<int|string, int|string>> $campaignLogCountsProcessed
     */
    private function processCampaignEvents(
        array &$events,
        bool $hasCampaignLeads,
        array $campaignLogCounts,
        array $campaignLogCountsProcessed,
    ): void {
        foreach ($events as &$event) {
            $event['logCountForPending'] =
            $event['logCountProcessed']  =
            $event['percent']            =
            $event['yesPercent']         =
            $event['noPercent']          = 0;

            if (isset($campaignLogCounts[$event['id']])) {
                $loggedCount                 = array_sum($campaignLogCounts[$event['id']]);
                $logCountsProcessed          = isset($campaignLogCountsProcessed[$event['id']]) ? array_sum($campaignLogCountsProcessed[$event['id']]) : 0;
                $pending                     = $loggedCount - $logCountsProcessed;
                $event['logCountForPending'] = $pending;
                $event['logCountProcessed']  = $logCountsProcessed;
                [$totalNo, $totalYes]        = $campaignLogCounts[$event['id']];
                $total                       = $totalYes + $totalNo;

                if ($hasCampaignLeads) {
                    $event['percent']    = min(100, max(0, round(($loggedCount / $total) * 100, 1)));
                    $event['yesPercent'] = min(100, max(0, round(($totalYes / $total) * 100, 1)));
                    $event['noPercent']  = min(100, max(0, round(($totalNo / $total) * 100, 1)));
                }
            }
        }
    }

    /**
     * @param array<int, array<int|string, int|string>> $events
     *
     * @return array<string, array<int, array<int|string, int|string>>>
     */
    private function processCampaignEventsFromParentCondition(array &$events): array
    {
        $sortedEvents = [
            'decision'  => [],
            'action'    => [],
            'condition' => [],
        ];

        // rewrite stats data from parent condition if exist
        foreach ($events as &$event) {
            if (!empty($event['decisionPath'])
                && !empty($event['parent_id'])
                && isset($events[$event['parent_id']])
                && 'condition' !== $event['eventType']) {
                $parentEvent                 = $events[$event['parent_id']];
                $event['percent']            = $parentEvent['percent'];
                $event['yesPercent']         = $parentEvent['yesPercent'];
                $event['noPercent']          = $parentEvent['noPercent'];
                if ('yes' === $event['decisionPath']) {
                    $event['noPercent'] = 0;
                } else {
                    $event['yesPercent'] = 0;
                }
            }
            $sortedEvents[$event['eventType']][] = $event;
        }

        return $sortedEvents;
    }

    /**
     * @param array<int, array<string, mixed>> $events
     */
    private function addSchedulingLabels(array &$events): void
    {
        foreach ($events as &$event) {
            $label = $this->getSchedulingLabel($event);
            if (null !== $label) {
                $event['label'] = $label;
            }
        }
    }

    /**
     * @param array<string, mixed> $event
     */
    private function getSchedulingLabel(array $event): ?string
    {
        switch ($event['triggerMode'] ?? null) {
            case 'interval':
                if (!empty($event['triggerInterval']) && !empty($event['triggerIntervalUnit'])) {
                    return $this->translator->trans(
                        'mautic.campaign.connection.trigger.interval.label'.('no' == $event['decisionPath'] ? '_inaction' : ''),
                        [
                            '%number%' => $event['triggerInterval'],
                            '%unit%'   => $this->translator->trans(
                                'mautic.campaign.event.intervalunit.'.$event['triggerIntervalUnit'],
                                ['%count%' => $event['triggerInterval']]
                            ),
                        ]
                    );
                }
                break;
            case 'date':
                if (!empty($event['triggerDate'])) {
                    return $this->translator->trans(
                        'mautic.campaign.connection.trigger.date.label'.('no' == $event['decisionPath'] ? '_inaction' : ''),
                        [
                            '%full%' => $this->dateHelper->toFull($event['triggerDate']),
                            '%time%' => $this->dateHelper->toTime($event['triggerDate']),
                            '%date%' => $this->dateHelper->toShort($event['triggerDate']),
                        ]
                    );
                }
                break;
        }

        return null;
    }

    /**
     * @param array<int, array<int, string>> $campaignLogCounts
     *
     * @return array<int, array<int, string>>
     */
    private function getCampaignLogCountsProcessed(array &$campaignLogCounts): array
    {
        $campaignLogCountsProcessed = [];

        foreach ($campaignLogCounts as $eventId => $campaignLogCount) {
            $campaignLogCountsProcessed[$eventId][] = $campaignLogCount[2];
            unset($campaignLogCounts[$eventId][2]);
        }

        return $campaignLogCountsProcessed;
    }

    /**
     * @param array<int|string, mixed>                $typeFilters
     * @param array<int|string, array<string, mixed>> $categories
     * @param array<int, string>                      $listAliases
     * @param array<int>                              $formIds
     * @param array<int>                              $catIds
     */
    private function processTypeFilters(string $type, array $typeFilters, array $categories, array &$listAliases, array &$formIds, array &$catIds): void
    {
        foreach ($typeFilters as $fltr) {
            if ('list' === $type) {
                $listAliases[] = (string) $fltr;
                continue;
            }

            if ('form' === $type) {
                $formIds[] = (int) $fltr;
                continue;
            }

            if ('category' !== $type) {
                continue;
            }

            if (is_numeric($fltr)) {
                $catIds[] = (int) $fltr;
                continue;
            }

            foreach ($categories as $category) {
                if (($category['alias'] ?? null) === $fltr) {
                    $catIds[] = (int) $category['id'];
                    break;
                }
            }
        }
    }
}
