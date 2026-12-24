<?php

namespace Mautic\AssetBundle\Model;

use DateTime;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\ORM\PersistentCollection;
use Exception;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\AssetBundle\Entity\AssetRepository;
use Mautic\AssetBundle\Entity\Download;
use Mautic\AssetBundle\Entity\DownloadRepository;
use Mautic\AssetBundle\Event\AssetLoadEvent;
use Mautic\AssetBundle\Form\Type\AssetType;
use Mautic\CategoryBundle\Entity\CategoryRepository;
use Mautic\CoreBundle\Helper\Chart\ChartQuery;
use Mautic\CoreBundle\Helper\Chart\LineChart;
use Mautic\CoreBundle\Helper\Chart\PieChart;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\FileHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\FormModel;
use Mautic\CoreBundle\Model\GlobalSearchInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\LeadBundle\Tracker\Factory\DeviceDetectorFactory\DeviceDetectorFactoryInterface;
use Mautic\LeadBundle\Tracker\Service\DeviceCreatorService\DeviceCreatorServiceInterface;
use Mautic\LeadBundle\Tracker\Service\DeviceTrackingService\DeviceTrackingServiceInterface;
use Mautic\LeadBundle\Tracker\UntrackedTrackingId;
use Mautic\PageBundle\Helper\AggregateAnalyticsHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<Asset>
 */
final class AssetModel extends FormModel implements GlobalSearchInterface
{
    public static function getName(): string
    {
        return 'asset.asset';
    }

    /**
     * @var int
     */
    private $maxAssetSize;

    private AggregateAnalyticsHelper $aggregateAnalyticsHelper;

    private ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper;

    public function __construct(
        private readonly LeadModel $leadModel,
        private readonly RequestStack $requestStack,
        private readonly IpLookupHelper $ipLookupHelper,
        private readonly DeviceCreatorServiceInterface $deviceCreatorService,
        private readonly DeviceDetectorFactoryInterface $deviceDetectorFactory,
        private readonly DeviceTrackingServiceInterface $deviceTrackingService,
        private readonly ContactTracker $contactTracker,
        EntityManagerInterface $em,
        CorePermissions $security,
        EventDispatcherInterface $dispatcher,
        UrlGeneratorInterface $router,
        Translator $translator,
        UserHelper $userHelper,
        LoggerInterface $logger,
        CoreParametersHelper $coreParametersHelper,
        private readonly EmailRepository $emailRepository,
        private readonly AssetRepository $assetRepository,
        private readonly DownloadRepository $downloadRepository,
        private readonly CategoryRepository $categoryRepository,
    ) {
        $this->maxAssetSize           = $coreParametersHelper->get('max_size');

        parent::__construct($em, $security, $dispatcher, $router, $translator, $userHelper, $logger, $coreParametersHelper);
    }

    #[Required]
    public function autowireAssetModel(
        AggregateAnalyticsHelper $aggregateAnalyticsHelper,
        ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper,
    ): void
    {
        $this->aggregateAnalyticsHelper        = $aggregateAnalyticsHelper;
        $this->contactTrackingPreferenceHelper = $contactTrackingPreferenceHelper;
    }

    /**
     * @param Asset $entity
     */
    public function saveEntity(object $entity, bool $unlock = true): void
    {
        if (!$entity->isNew()) {
            // increase the revision
            $revision = $entity->getRevision();
            ++$revision;
            $entity->setRevision($revision);
        }

        parent::saveEntity($entity, $unlock);
    }

    /**
     * @param array<string, mixed> $systemEntry
     *
     * @throws ORMException
     * @throws Exception
     */
    public function trackDownload(Asset $asset, ?Request $request = null, int $code = 200, array $systemEntry = []): void
    {
        // Don't skew results with in-house downloads
        if ([] === $systemEntry && !$this->security->isAnonymous()) {
            return;
        }

        if (null == $request) {
            $request = $this->requestStack->getCurrentRequest();
        }

        if (!$request instanceof Request) {
            // likely this download came via a cron (no request), do not bother logging the download.
            // https://github.com/mautic/mautic/issues/13577
            return;
        }

        $download = new Download();
        $download->setDateDownload(new DateTime());
        $download->setUtmCampaign($request->attributes->all()['utm_campaign'] ?? $request->query->all()['utm_campaign'] ?? $request->request->all()['utm_campaign'] ?? null);
        $download->setUtmContent($request->attributes->all()['utm_content'] ?? $request->query->all()['utm_content'] ?? $request->request->all()['utm_content'] ?? null);
        $download->setUtmMedium($request->attributes->all()['utm_medium'] ?? $request->query->all()['utm_medium'] ?? $request->request->all()['utm_medium'] ?? null);
        $download->setUtmSource($request->attributes->all()['utm_source'] ?? $request->query->all()['utm_source'] ?? $request->request->all()['utm_source'] ?? null);
        $download->setUtmTerm($request->attributes->all()['utm_term'] ?? $request->query->all()['utm_term'] ?? $request->request->all()['utm_term'] ?? null);

        // Denied (401) or missing (404) files weren't downloaded, so they don't count as downloads
        $countsAsDownload = $code < Response::HTTP_BAD_REQUEST;

        // The asset tracks downloads and the request is trackable (includes IP, bot, privacy signal, and prefetch checks).
        // The asset goes first, since the trackability check looks up and stores the visitor's IP address.
        if (!$asset->getTrackDownloads() || !$this->ipLookupHelper->isRequestTrackable()) {
            // Still counted, but with nothing that links it to the visitor. Without an identifier it can't count as unique.
            // Bots, excluded IP addresses and prefetches aren't counted, privacy signals are.
            if ($countsAsDownload && [] === $systemEntry && $this->ipLookupHelper->isRequestCountable()) {
                $this->upDownloadCount($asset, 1, false);
            }

            return;
        }

        $ipAddress = $this->ipLookupHelper->getIpAddress();

        // Download triggered by lead
        if ([] === $systemEntry) {
            // check for any clickthrough info
            $clickthrough = $request->attributes->all()['ct'] ?? $request->query->all()['ct'] ?? $request->request->all()['ct'] ?? false;
            if (!empty($clickthrough)) {
                $clickthrough = $this->decodeArrayFromUrl($clickthrough);

                if (!empty($clickthrough['lead'])) {
                    $lead = $this->leadModel->getEntity($clickthrough['lead']);

                    if ($lead instanceof Lead && !$this->contactTrackingPreferenceHelper->allowsActivityTracking($lead)) {
                        // The download of a contact who turned tracking off isn't recorded on their profile. It is still
                        // counted, with nothing that links it to them, so it can't count as unique.
                        $this->ipLookupHelper->markVisitorAsUntracked();

                        if ($countsAsDownload && $this->ipLookupHelper->isRequestCountable()) {
                            $this->upDownloadCount($asset, 1, false);
                        }

                        return;
                    }

                    if ($lead instanceof Lead) {
                        $wasTrackedAlready                    = $this->deviceTrackingService->isTracked();
                        $deviceDetector                       = $this->deviceDetectorFactory->create($request->server->get('HTTP_USER_AGENT'));
                        $deviceDetector->parse();
                        $currentDevice                             = $this->deviceCreatorService->getCurrentFromDetector($deviceDetector, $lead);
                        $trackedDevice                             = $this->deviceTrackingService->trackCurrentDevice($currentDevice, false);
                        $trackingId                                = $this->getDownloadTrackingId($trackedDevice);
                        $trackingNewlyGenerated                    = !$wasTrackedAlready;
                        $leadClickthrough                          = true;

                        $this->contactTracker->setTrackedContact($lead);
                    }
                }
                if (!empty($clickthrough['channel'])) {
                    if (1 === count($clickthrough['channel'])) {
                        $channelId = (int) reset($clickthrough['channel']);
                        $channel   = key($clickthrough['channel']);
                    } else {
                        $channel   = $clickthrough['channel'][0];
                        $channelId = (int) $clickthrough['channel'][1];
                    }
                    $download->setSource($channel);
                    $download->setSourceId($channelId);
                } elseif (!empty($clickthrough['source'])) {
                    $download->setSource($clickthrough['source'][0]);
                    $download->setSourceId((int) $clickthrough['source'][1]);
                }

                if (!empty($clickthrough['email'])) {
                    if ($emailEntity = $this->emailRepository->getEntity($clickthrough['email'])) {
                        $download->setEmail($emailEntity);
                    }
                }
            }

            if (empty($leadClickthrough)) {
                $wasTrackedAlready         = $this->deviceTrackingService->isTracked();
                $lead                      = $this->contactTracker->getContact();
                $trackedDevice             = $this->deviceTrackingService->getTrackedDevice();
                $trackingId                = null;
                $trackingNewlyGenerated    = false;
                if (null !== $trackedDevice) {
                    $trackingId             = $trackedDevice->getTrackingId();
                    $trackingNewlyGenerated = !$wasTrackedAlready;
                }
            }

            $download->setLead($lead);
        } else {
            $trackingId = '';

            if (isset($systemEntry['lead'])) {
                $lead = $systemEntry['lead'];
                if (!$lead instanceof Lead) {
                    $leadId = is_array($lead) ? $lead['id'] : $lead;
                    $lead   = $this->em->getReference(Lead::class, $leadId);
                }

                $download->setLead($lead);
            }

            if (!empty($systemEntry['source'])) {
                $download->setSource($systemEntry['source'][0]);
                $download->setSourceId($systemEntry['source'][1]);
            }

            if (isset($systemEntry['email'])) {
                $email = $systemEntry['email'];
                if (!$email instanceof Email) {
                    $emailId = is_array($email) ? $email['id'] : $email;
                    $email   = $this->em->getReference(Email::class, $emailId);
                }

                $download->setEmail($email);
            }

            if (isset($systemEntry['tracking_id'])) {
                $trackingId             = $systemEntry['tracking_id'];
                $trackingNewlyGenerated = false;
            } elseif ($this->security->isAnonymous() && !defined('IN_MAUTIC_CONSOLE')) {
                // If the session is anonymous and not triggered via CLI, assume the lead did something to trigger the
                // system forced download such as an email
                $deviceWasTracked       = $this->deviceTrackingService->isTracked();
                $deviceDetector         = $this->deviceDetectorFactory->create($request->server->get('HTTP_USER_AGENT'));
                $deviceDetector->parse();
                $currentDevice          = $this->deviceCreatorService->getCurrentFromDetector($deviceDetector, $lead);
                $trackedDevice          = $this->deviceTrackingService->trackCurrentDevice($currentDevice, false);
                $trackingId             = $this->getDownloadTrackingId($trackedDevice);
                $trackingNewlyGenerated = !$deviceWasTracked;
            }
        }

        $isUnique = true;
        if (isset($trackedDevice) && null === $trackedDevice->getTrackingId()) {
            // The device of a contact who turned tracking off. Without an identifier the download can't count as unique.
            $isUnique = false;
        } elseif (!empty($trackingNewlyGenerated)) {
            // Cookie was just generated so this is definitely a unique download
            $isUnique = $trackingNewlyGenerated;
        } elseif (!empty($trackingId)) {
            // Determine if this is a unique download
            $isUnique = $this->downloadRepository->isUniqueDownload($asset->getId(), $trackingId);
        }

        $download->setTrackingId($trackingId);

        // Skip persisting download record when there is no tracking context
        // (e.g. programmatic/API requests without a browser session). Without an identifier it can't count as unique.
        if (null === $trackingId && [] === $systemEntry) {
            if ($countsAsDownload) {
                $this->upDownloadCount($asset, 1, false);
            }

            return;
        }

        if ([] === $systemEntry) {
            $download->setAsset($asset);

            if ($countsAsDownload) {
                $this->upDownloadCount($asset, 1, $isUnique);
            }
        }

        // check for existing IP
        $ipAddress = $this->ipLookupHelper->getIpAddress();

        $download->setCode($code);
        $download->setIpAddress($ipAddress);
        $download->setReferer($request->server->get('HTTP_REFERER'));

        // Dispatch event
        if ($this->dispatcher->hasListeners(AssetLoadEvent::class)) {
            $event = new AssetLoadEvent($download, $isUnique);
            $this->dispatcher->dispatch($event);
        }

        // Wrap in a try/catch to prevent deadlock errors on busy servers
        try {
            $this->em->persist($download);
            $this->em->flush();
        } catch (Exception $exception) {
            if (MAUTIC_ENV === 'dev') {
                throw $exception;
            }
            error_log($exception);
        }

        $this->em->detach($download);
    }

    /**
     * Increase the download count.
     */
    public function upDownloadCount(Asset|int $asset, int $increaseBy = 1, bool $unique = false): void
    {
        if (!$this->aggregateAnalyticsHelper->isEnabled()) {
            return;
        }

        $id = ($asset instanceof Asset) ? $asset->getId() : $asset;

        $this->assetRepository->upDownloadCount($id, $increaseBy, $unique);
    }

    public function getRepository(): AssetRepository
    {
        return $this->assetRepository;
    }

    public function getPermissionBase(): string
    {
        return 'asset:assets';
    }

    public function getNameGetter(): string
    {
        return 'getTitle';
    }

    /**
     * @param Asset|array<string, mixed> $entity
     */
    public function createForm(object|array $entity, $action = null, array $options = []): FormInterface
    {
        if (!$entity instanceof Asset) {
            throw new MethodNotAllowedHttpException(['Asset']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $this->formFactory->create(AssetType::class, $entity, $options);
    }

    /**
     * Get a specific entity or generate a new one if id is empty.
     */
    public function getEntity($id = null): ?Asset
    {
        if (null === $id) {
            $entity = new Asset();
            // A new asset starts from the global setting, and keeps its own value after that
            $entity->setTrackDownloads((bool) $this->coreParametersHelper->get('track_asset_downloads', true));

            return $entity;
        }

        return parent::getEntity($id);
    }

    /**
     * Get list of entities for autopopulate fields.
     */
    public function getLookupResults(string $type, string $filter = '', int $limit = 10): array
    {
        $results = [];
        switch ($type) {
            case 'asset':
                $viewOther = $this->security->isGranted('asset:assets:viewother');
                $request   = $this->requestStack->getCurrentRequest();
                $this->assetRepository->setCurrentUser($this->userHelper->getUser());
                // During the form submit & edit, make sure that the data is checked against available assets
                if ('mautic_segment_action' === ($request->attributes->all()['_route'] ?? $request->query->all()['_route'] ?? $request->request->all()['_route'] ?? null)
                    && (Request::METHOD_POST === $request->getMethod() || 'edit' === ($request->attributes->all()['objectAction'] ?? $request->query->all()['objectAction'] ?? $request->request->all()['objectAction'] ?? null))
                ) {
                    $limit = 0;
                }
                $results = $this->assetRepository->getAssetList($filter, $limit, 0, $viewOther);
                break;
            case 'category':
                $results = $this->categoryRepository->getCategoryList('asset', $filter, $limit, 0);
                break;
        }

        return $results;
    }

    /**
     * Generate url for an asset.
     *
     * @param array<string, mixed> $clickthrough
     */
    public function generateUrl(Asset $entity, bool $absolute = true, array $clickthrough = [], ?string $stream = null): string
    {
        $routeParams = ['slug' => $entity->getSlug()];
        if (null !== $stream) {
            $routeParams['stream'] = $stream;
        }

        $referenceType = ($absolute) ? UrlGeneratorInterface::ABSOLUTE_URL : UrlGeneratorInterface::ABSOLUTE_PATH;
        $url           = $this->router->generate('mautic_asset_download', $routeParams, $referenceType);

        if ([] === $clickthrough) {
            return $url;
        }

        $ct        = $this->encodeArrayForUrl($clickthrough);
        $separator = (null !== parse_url($url, PHP_URL_QUERY)) ? '&' : '?';

        return $url.$separator.'ct='.$ct;
    }

    /**
     * Determine the max upload size based on PHP restrictions and config.
     *
     * @param string     $unit          If '', determine the best unit based on the number
     * @param bool|false $humanReadable Return as a human readable filesize
     *
     * @return float
     */
    public function getMaxUploadSize(string $unit = 'M', bool $humanReadable = false)
    {
        $maxAssetSize  = $this->maxAssetSize;
        $maxAssetSize  = (-1 == $maxAssetSize || 0 === $maxAssetSize) ? PHP_INT_MAX : FileHelper::convertMegabytesToBytes($maxAssetSize);
        $maxPostSize   = Asset::getIniValue('post_max_size');
        $maxUploadSize = Asset::getIniValue('upload_max_filesize');
        $memoryLimit   = Asset::getIniValue('memory_limit');
        $maxAllowed    = min(array_filter([$maxAssetSize, $maxPostSize, $maxUploadSize, $memoryLimit]));

        if ($humanReadable) {
            $number = Asset::convertBytesToHumanReadable($maxAllowed);
        } else {
            [$number, $unit] = Asset::convertBytesToUnit($maxAllowed, $unit);
        }

        return $number;
    }

    /**
     * @param Collection<Asset>|Asset[] $assets
     */
    public function getTotalFilesize(Collection|array $assets): int|string
    {
        $firstAsset = is_array($assets) ? reset($assets) : false;
        if ($assets instanceof PersistentCollection || is_object($firstAsset)) {
            $assetIds = [];
            foreach ($assets as $asset) {
                $assetIds[] = $asset->getId();
            }
            $assets = $assetIds;
        }

        if (!is_array($assets)) {
            $assets = [$assets];
        }

        if ([] === $assets) {
            return 0;
        }

        $size = $this->assetRepository->getAssetSize($assets);

        if ($size) {
            return Asset::convertBytesToHumanReadable($size);
        }

        return $size;
    }

    /**
     * Get line chart data of downloads.
     *
     * @param string|null $unit       {@link php.net/manual/en/function.date.php#refsect1-function.date-parameters}
     * @param string      $dateFormat
     */
    public function getDownloadsLineChartData($unit, DateTime $dateFrom, DateTime $dateTo, $dateFormat = null, array $filter = [], bool $canViewOthers = true): array
    {
        $chart = new LineChart($unit, $dateFrom, $dateTo, $dateFormat);
        $query = new ChartQuery($this->em->getConnection(), $dateFrom, $dateTo);
        $q     = $query->prepareTimeDataQuery('asset_downloads', 'date_download', $filter);

        if (!$canViewOthers) {
            $q->join('t', MAUTIC_TABLE_PREFIX.'assets', 'a', 'a.id = t.asset_id')
                ->andWhere('a.created_by = :userId')
                ->setParameter('userId', $this->userHelper->getUser()->getId());
        }

        $data = $query->loadAndBuildTimeData($q);

        $chart->setDataset($this->translator->trans('mautic.asset.downloadcount'), $data);

        return $chart->render();
    }

    /**
     * Get pie chart data of unique vs repetitive downloads.
     * Repetitive in this case mean if a lead downloaded any of the assets more than once.
     *
     * @param DateTime $dateFrom
     * @param DateTime $dateTo
     * @param mixed[]   $filters
     */
    public function getUniqueVsRepetitivePieChartData($dateFrom, $dateTo, array $filters = [], bool $canViewOthers = true): array
    {
        $chart   = new PieChart();
        $query   = new ChartQuery($this->em->getConnection(), $dateFrom, $dateTo);
        $allQ    = $query->getCountQuery('asset_downloads', 'id', 'date_download', $filters);
        $uniqueBaseQ = $this->em->getConnection()->createQueryBuilder();
        $uniqueBaseQ->select('t.lead_id')
            ->from(MAUTIC_TABLE_PREFIX.'asset_downloads', 't')
            ->having('COUNT(*) = 1')
            ->groupBy('t.lead_id');

        $query->applyFilters($uniqueBaseQ, $filters);
        $query->applyDateFilters($uniqueBaseQ, 'date_download');

        if (!$canViewOthers) {
            $allQ->join('t', MAUTIC_TABLE_PREFIX.'assets', 'a', 'a.id = t.asset_id')
                ->andWhere('a.created_by = :userId')
                ->setParameter('userId', $this->userHelper->getUser()->getId());

            $uniqueBaseQ->join('t', MAUTIC_TABLE_PREFIX.'assets', 'a', 'a.id = t.asset_id')
                ->andWhere('a.created_by = :userId')
                ->setParameter('userId', $this->userHelper->getUser()->getId());
        }

        $uniqueQ = $this->em->getConnection()->createQueryBuilder();
        $uniqueQ->select('COUNT(tt.lead_id) AS count')
            ->from('('.$uniqueBaseQ->getSQL().')', 'tt')
            ->setParameters($uniqueBaseQ->getParameters());

        $all    = $query->fetchCount($allQ);
        $unique = $query->fetchCount($uniqueQ);

        $repetitive = $all - $unique;
        $chart->setDataset($this->translator->trans('mautic.asset.unique'), $unique);
        $chart->setDataset($this->translator->trans('mautic.asset.repetitive'), $repetitive);

        return $chart->render();
    }

    /**
     * Get a list of popular (by downloads) assets.
     */
    public function getPopularAssets(int $limit = 10, ?DateTime $dateFrom = null, ?DateTime $dateTo = null, array $filters = [], bool $canViewOthers = true): array
    {
        $q = $this->em->getConnection()->createQueryBuilder();
        $q->select('COUNT(DISTINCT t.id) AS download_count, a.id, a.title')
            ->from(MAUTIC_TABLE_PREFIX.'asset_downloads', 't')
            ->join('t', MAUTIC_TABLE_PREFIX.'assets', 'a', 'a.id = t.asset_id')
            ->orderBy('download_count', 'DESC')
            ->groupBy('a.id')
            ->setMaxResults($limit);

        if (!$canViewOthers) {
            $q->andWhere('a.created_by = :userId')
                ->setParameter('userId', $this->userHelper->getUser()->getId());
        }

        $chartQuery = new ChartQuery($this->em->getConnection(), $dateFrom ?? new DateTime('-30 days'), $dateTo ?? new DateTime());
        $chartQuery->applyFilters($q, $filters);
        $chartQuery->applyDateFilters($q, 'date_download');

        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * Get a list of assets in a date range.
     *
     * @param array<string, mixed> $options
     */
    public function getAssetList(int $limit = 10, ?DateTime $dateFrom = null, ?DateTime $dateTo = null, array $filters = [], array $options = []): array
    {
        $q = $this->em->getConnection()->createQueryBuilder();
        $q->select('t.id, t.title as name, t.date_added, t.date_modified')
            ->from(MAUTIC_TABLE_PREFIX.'assets', 't')
            ->setMaxResults($limit);

        if (empty($options['canViewOthers'])) {
            $q->andWhere('t.created_by = :userId')
                ->setParameter('userId', $this->userHelper->getUser()->getId());
        }

        $chartQuery = new ChartQuery($this->em->getConnection(), $dateFrom, $dateTo);
        $chartQuery->applyFilters($q, $filters);
        $chartQuery->applyDateFilters($q, 'date_added');

        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * {@inheritDoc}
     *
     * Asset-specific override for legacy public asset URLs.
     *
     * Backward compatibility rules:
     * - Supports `{id}:{alias}` without validating the alias value
     * - Allows `{id}:` and `{id}:<any>` only for assets that already have a
     *   non-null alias, for BC
     *
     * @note The alias portion of the slug is no longer used for matching or validation.
     */
    public function getEntityBySlugs(string $slug): ?Asset
    {
        if (!str_contains($slug, ':')) {
            return null;
        }

        [$id] = array_pad(explode(':', $slug, 2), 1, null);

        if (empty($id) || !ctype_digit($id)) {
            return null;
        }

        $entity = $this->getEntity((int) $id);
        if ($entity instanceof Asset && null !== $entity->getAlias()) {
            return $entity;
        }

        return null;
    }

    /**
     * The device of a contact who turned tracking off has no tracking ID, so the download gets a value that leads to no device
     * but stays the same for the contact, which keeps counts of unique downloads right.
     */
    private function getDownloadTrackingId(LeadDevice $device): string
    {
        return $device->getTrackingId() ?? UntrackedTrackingId::forContact($device->getLead(), (string) $this->coreParametersHelper->get('secret_key'));
    }
}
