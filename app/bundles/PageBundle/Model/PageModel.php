<?php

namespace Mautic\PageBundle\Model;

use Doctrine\DBAL\Exception as DBALException;
use Doctrine\ORM\EntityManagerInterface;
use GuzzleHttp\Psr7\Query;
use Mautic\CoreBundle\Doctrine\Query\QueryBuilder;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\CoreBundle\Entity\VariantEntityInterface;
use Mautic\CoreBundle\Helper\Chart\ChartQuery;
use Mautic\CoreBundle\Helper\Chart\LineChart;
use Mautic\CoreBundle\Helper\Chart\PieChart;
use Mautic\CoreBundle\Helper\CookieHelper;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\AbTest\VariantConverterService;
use Mautic\CoreBundle\Model\BuilderModelTrait;
use Mautic\CoreBundle\Model\FormModel;
use Mautic\CoreBundle\Model\GlobalSearchInterface;
use Mautic\CoreBundle\Model\TranslationModelTrait;
use Mautic\CoreBundle\Model\VariantModelTrait;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\EmailBundle\Entity\Stat;
use Mautic\EmailBundle\Entity\StatRepository;
use Mautic\EmailBundle\Helper\BotRatioHelper;
use Mautic\LeadBundle\DataObject\LeadManipulator;
use Mautic\LeadBundle\Entity\Company;
use Mautic\LeadBundle\Entity\CompanyLeadRepository;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadRepository;
use Mautic\LeadBundle\Entity\UtmTag;
use Mautic\LeadBundle\Entity\UtmTagRepository;
use Mautic\LeadBundle\Helper\ContactRequestHelper;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Mautic\LeadBundle\Helper\IdentifyCompanyHelper;
use Mautic\LeadBundle\Model\CompanyModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\LeadBundle\Tracker\DeviceTracker;
use Mautic\MessengerBundle\Message\PageHitNotification;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\HitRepository;
use Mautic\PageBundle\Entity\Page;
use Mautic\PageBundle\Entity\PageRepository;
use Mautic\PageBundle\Entity\Redirect;
use Mautic\PageBundle\Entity\RedirectRepository;
use Mautic\PageBundle\Entity\TrackableRepository;
use Mautic\PageBundle\Event\PageBuilderEvent;
use Mautic\PageBundle\Event\PageHitEvent;
use Mautic\PageBundle\Form\Type\PageType;
use Mautic\PageBundle\Helper\AggregateAnalyticsHelper;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @extends FormModel<Page>
 */
final class PageModel extends FormModel implements GlobalSearchInterface
{
    use TranslationModelTrait;
    use VariantModelTrait;
    use BuilderModelTrait;

    /**
     * The value of the Blocked-Tracking cookie after the click of a contact who turned tracking off: the page the
     * link leads to may still add the visit to its total. Every other blocked click leaves 1 in it. The value
     * itself says nothing about the visitor.
     */
    public const string BLOCKED_TRACKING_COUNT_VISIT = '2';

    public static function getName(): string
    {
        return 'page.page';
    }

    /**
     * We have to limit length of some fields
     * to store them in the database.
     */
    private const int MAX_FIELD_LENGTH = 191;

    /**
     * An encoding to use to calculate
     * length of a field.
     */
    private const string STRING_ENCODING = 'UTF-8';

    private ?bool $catInUrl = null;

    private readonly DateTimeHelper $dateTimeHelper;

    public function __construct(
        private readonly CookieHelper $cookieHelper,
        private readonly IpLookupHelper $ipLookupHelper,
        private readonly LeadModel $leadModel,
        private readonly MessageBusInterface $messageBus,
        private readonly CompanyModel $companyModel,
        private readonly IdentifyCompanyHelper $identifyCompanyHelper,
        private readonly DeviceTracker $deviceTracker,
        private readonly ContactTracker $contactTracker,
        CoreParametersHelper $coreParametersHelper,
        private readonly ContactRequestHelper $contactRequestHelper,
        private readonly VariantConverterService $variantConverterService,
        EntityManagerInterface $em,
        CorePermissions $security,
        EventDispatcherInterface $dispatcher,
        UrlGeneratorInterface $router,
        Translator $translator,
        UserHelper $userHelper,
        LoggerInterface $mauticLogger,
        private readonly StatRepository $statRepository,
        private readonly BotRatioHelper $botRatioHelper,
        private readonly ValidatorInterface $validator,
        private readonly PageRepository $pageRepository,
        private readonly HitRepository $hitRepository,
        private readonly EmailRepository $emailRepository,
        private readonly UtmTagRepository $utmTagRepository,
        private readonly RedirectRepository $redirectRepository,
        private readonly TrackableRepository $trackableRepository,
        private readonly LeadRepository $leadRepository,
        private readonly CompanyLeadRepository $companyLeadRepository,
        private readonly AggregateAnalyticsHelper $aggregateAnalyticsHelper,
        private readonly ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper,
    ) {
        $this->dateTimeHelper = new DateTimeHelper();

        parent::__construct($em, $security, $dispatcher, $router, $translator, $userHelper, $mauticLogger, $coreParametersHelper);
    }

    public function setCatInUrl(bool $catInUrl): void
    {
        $this->catInUrl = $catInUrl;
    }

    public function getRepository(): PageRepository
    {
        $this->pageRepository->setCurrentUser($this->userHelper->getUser());

        return $this->pageRepository;
    }

    public function getPermissionBase(): string
    {
        return 'page:pages';
    }

    public function getNameGetter(): string
    {
        return 'getTitle';
    }

    /**
     * @param Page $entity
     */
    public function saveEntity(object $entity, bool $unlock = true): void
    {
        $pageIds = $entity->getRelatedEntityIds();

        if (empty($this->inConversion)) {
            $alias = $entity->getAlias();
            if (empty($alias)) {
                $alias = $entity->getTitle();
            }
            $alias = $this->cleanAlias($alias, '', 0, '-', ['_']);

            // make sure alias is not already taken
            $repo      = $this->getRepository();
            $testAlias = $alias;
            $count     = $repo->checkPageUniqueAlias($testAlias, $pageIds);
            $aliasTag  = 1;

            while ($count) {
                $testAlias = $alias.$aliasTag;
                $count     = $repo->checkPageUniqueAlias($testAlias, $pageIds);
                ++$aliasTag;
            }
            if ($testAlias !== $alias) {
                $alias = $testAlias;
            }
            $entity->setAlias($alias);
        }

        // Set the author for new pages
        $isNew = $entity->isNew();
        if (!$isNew) {
            // increase the revision
            $revision = $entity->getRevision();
            ++$revision;
            $entity->setRevision($revision);
        }

        // Reset a/b test if applicable
        $variantStartDate = new \DateTime();
        $resetVariants    = $this->preVariantSaveEntity($entity, ['setVariantHits'], $variantStartDate);

        parent::saveEntity($entity, $unlock);

        $this->postVariantSaveEntity($entity, $resetVariants, $pageIds, $variantStartDate);
        $this->postTranslationEntitySave($entity);
    }

    /**
     * @param Page $entity
     */
    public function deleteEntity(object $entity): void
    {
        if ($entity->isVariant() && $entity->getIsPublished()) {
            $this->resetVariants($entity);
        }

        parent::deleteEntity($entity);
    }

    /**
     * @param Page|array<string, mixed> $entity
     */
    public function createForm(object|array $entity, $action = null, array $options = []): FormInterface
    {
        if (!$entity instanceof Page) {
            throw new MethodNotAllowedHttpException(['Page']);
        }

        $formClass = PageType::class;

        if (!empty($options['formName'])) {
            $formClass = $options['formName'];
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $this->formFactory->create($formClass, $entity, $options);
    }

    public function getEntity($id = null): ?Page
    {
        if (null === $id) {
            $entity = new Page();
            $entity->setSessionId('new_'.hash('sha1', uniqid((string) mt_rand())));
        } else {
            $entity = parent::getEntity($id);
            if ($entity instanceof Page) {
                $entity->setSessionId((string) $entity->getId());
            }
        }

        return $entity;
    }

    /**
     * Get list of entities for autopopulate fields.
     */
    public function getLookupResults(string $type, string $filter = '', int $limit = 10): array
    {
        $results = [];
        if ('page' === $type) {
            $viewOther = $this->security->isGranted('page:pages:viewother');
            $repo      = $this->getRepository();
            $repo->setCurrentUser($this->userHelper->getUser());
            $results = $repo->getPageList($filter, $limit, 0, $viewOther);
        }

        return $results;
    }

    /**
     * Generate URL for a page.
     *
     * @param Page  $entity
     *
     * @return string
     */
    public function generateUrl(object $entity, bool $absolute = true, array $clickthrough = [])
    {
        // If this is a variant, then get the parent's URL
        $parent = $entity->getVariantParent();
        if (null != $parent) {
            $entity = $parent;
        }

        $slug = $this->generateSlug($entity);

        return $this->buildUrl('mautic_page_public', ['slug' => $slug], $absolute, $clickthrough);
    }

    /**
     * Generates slug string.
     *
     * @param Page $entity
     */
    public function generateSlug(object $entity): string
    {
        $pageSlug = $entity->getAlias();

        // should the url include the category
        if ($this->catInUrl) {
            $category = $entity->getCategory();
            $catSlug  = (!empty($category))
                ? $category->getAlias()
                :
                $this->translator->trans('mautic.core.url.uncategorized');
        }

        $parent = $entity->getTranslationParent();
        $slugs  = [];
        if ($parent) {
            // multiple languages so tack on the language
            $slugs[] = $entity->getLanguage();
        }

        if (!empty($catSlug)) {
            // Insert category slug
            $slugs[] = $catSlug;
            $slugs[] = $pageSlug;
        } else {
            // Insert just the page slug
            $slugs[] = $pageSlug;
        }

        return implode('/', $slugs);
    }

    /**
     * @return array|mixed
     */
    private function generateClickThrough(Hit $hit)
    {
        $query = $hit->getQuery();

        // Check for any clickthrough info
        $clickthrough = [];
        if (!empty($query['ct'])) {
            $clickthrough = $query['ct'];
            if (!is_array($clickthrough)) {
                $clickthrough = $this->decodeArrayFromUrl($clickthrough);
            }
        }

        return $clickthrough;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function identifyCompanyOfContact(array $query, ?Lead $lead): void
    {
        if ($lead instanceof Lead && !$lead->getId()) {
            // A contact that is not saved, such as the one of a browser that turned tracking off, can't be put into a
            // company, and its request creates or changes none
            return;
        }

        [$company, $leadAdded, $companyEntity] = $this->identifyCompanyHelper->identifyLeadsCompany($query, $lead);
        $companyChangeLog                      = null;
        if ($leadAdded) {
            $companyChangeLog = $lead->addCompanyChangeLogEntry('form', 'Identify Company', 'Lead added to the company, '.$company['companyname'], $company['id']);
        } elseif ($companyEntity instanceof Company) {
            $this->companyModel->setFieldValues($companyEntity, $query);
            $this->companyModel->saveEntity($companyEntity);
        }

        if (!empty($company) && $companyEntity instanceof Company) {
            // Save after the lead in for new leads created through the API and maybe other places
            $this->companyModel->addLeadToCompany($companyEntity, $lead);
            $this->leadModel->setPrimaryCompany($companyEntity->getId(), $lead->getId());
        }

        if (null !== $companyChangeLog) {
            $this->companyLeadRepository->detachEntity($companyChangeLog);
        }
    }

    /**
     * @param string|int $code
     *
     * @return bool If hit is tracked or not
     * @throws \Exception
     */
    public function hitPage(Redirect|Page|null $page, Request $request, $code = '200', ?Lead $lead = null, array|string|null $query = [], ?\DateTime $dateTime = null): bool
    {
        // Don't skew results with user hits
        if (!$this->security->isAnonymous() || $request->cookies->get('Blocked-Tracking')) {
            // A tracked link brought a contact who turned tracking off to this page. The cookie of that click keeps
            // the visit from being looked at any further, and it still adds to the total of the page.
            if ($page instanceof Page && self::BLOCKED_TRACKING_COUNT_VISIT === $request->cookies->get('Blocked-Tracking')) {
                $this->countVisitOfUntrackedContact($page);
            }

            return false;
        }

        if (!$this->ipLookupHelper->isRequestTrackable()) {
            return false;
        }

        $ipAddress = $this->ipLookupHelper->getIpAddress();

        // Process the query
        if ($query === [] || !is_array($query)) {
            $query = $this->getHitQuery($request, $page);
        }

        $dateTime  = $dateTime ?: new \DateTime();
        $userAgent = $request->server->get('HTTP_USER_AGENT');
        if (array_key_exists('ct', $query) && is_array($query['ct']) && array_key_exists('email', $query['ct']) && array_key_exists('stat', $query['ct'])) {
            /** @var Stat $stat */
            $stat = $this->statRepository->findOneBy(['trackingHash' => $query['ct']['stat']]);
            if (null !== $stat && $this->isHitByEmailBot($stat, $dateTime, (string) $userAgent)) {
                return false;
            }
        }

        // Get lead if required
        if (null == $lead) {
            $lead = $this->contactRequestHelper->getContactFromQuery($query);

            // The request of a contact who turned tracking off puts them into no company and changes none
            if (!$lead instanceof Lead || $this->contactTrackingPreferenceHelper->allowsActivityTracking($lead)) {
                $this->identifyCompanyOfContact($query, $lead);
            }
        }

        if (!$lead || !$lead->getId()) {
            // Lead came from a non-trackable IP so ignore. A browser that is only known to belong to a contact who
            // turned tracking off still has its click on a tracked link counted, with nothing that links it to them.
            if ($page instanceof Redirect && $this->ipLookupHelper->isVisitorUntracked()) {
                $this->countClickOfUntrackedContact($page, $query);
            } elseif ($page instanceof Page && $this->ipLookupHelper->isVisitorUntracked()) {
                $this->countVisitOfUntrackedContact($page);
            }

            return false;
        }

        if (!$this->contactTrackingPreferenceHelper->allowsActivityTracking($lead)) {
            // Nothing a contact who turned tracking off does is recorded on their profile: no hit, and with no hit
            // no points, campaign decision or webhook either. A click on a tracked link or a visit of a landing
            // page is still counted, with nothing that links it to them.
            $this->ipLookupHelper->markVisitorAsUntracked();
            // No hit ID is kept either, it would link their next page view to an earlier one
            $this->cookieHelper->deleteCookie('mautic_referer_id', sameSite: Cookie::SAMESITE_NONE);

            if ($page instanceof Redirect) {
                $this->countClickOfUntrackedContact($page, $query);
            } elseif ($page instanceof Page) {
                $this->countVisitOfUntrackedContact($page);
            }

            return false;
        }

        $hit = new Hit();
        $hit->setDateHit($dateTime);
        $hit->setIpAddress($ipAddress);

        // Set info from request
        $hit->setQuery($query);
        $hit->setCode($code);

        $trackedDevice = $this->deviceTracker->createDeviceFromUserAgent($lead, $userAgent);

        $hit->setTrackingId($this->limitString($trackedDevice->getTrackingId()));
        $hit->setDeviceStat($trackedDevice);

        // Persist first so the message carries a valid hit ID for async processing.
        $this->em->persist($hit);
        $this->em->flush();

        if ($hit->getId()) {
            $this->cookieHelper->setCookie(
                name: 'mautic_referer_id',
                value: $hit->getId(),
                sameSite: Cookie::SAMESITE_NONE
            );
        }

        $message = new PageHitNotification(
            $hit->getId(),
            $request,
            $this->deviceTracker->wasDeviceChanged(),
            $page instanceof Redirect,
            $page?->getId(),
            $lead->getId()
        );

        try {
            $this->messageBus->dispatch($message);
        } catch (\Exception $exception) {
            $this->logger->error('Failed to dispatch a message to messenger. '.$exception->getMessage());
            // Fallback measure
            $this->processPageHit($hit, $page, $request, $lead, $this->deviceTracker->wasDeviceChanged());
        }

        return true;
    }

    /**
     * @throws \Exception
     */
    public function processPageHit(
        Hit $hit,
        Redirect|Page|null $page,
        Request $request,
        Lead $lead,
        bool $trackingNewlyGenerated,
        bool $activeRequest = true,
        ?\DateTimeInterface $hitDate = null,
    ): void {
        // Store Page/Redirect association
        if ($page) {
            if ($page instanceof Page) {
                $hit->setPage($page);
            } else {
                $hit->setRedirect($page);
            }
        }

        // Check for any clickthrough info
        $clickthrough = $this->generateClickThrough($hit);
        if (!empty($clickthrough)) {
            [$channel, $channelId] = $this->getClickthroughChannel($clickthrough);
            if (null !== $channel) {
                $hit->setSource($this->limitString($channel));
                $hit->setSourceId($channelId);
            }

            if (!empty($clickthrough['email'])) {
                if ($emailEntity = $this->emailRepository->getEntity($clickthrough['email'])) {
                    $hit->setEmail($emailEntity);
                }
            }
        }

        $query = $hit->getQuery();

        if (!$lead->getTimezone()) {
            if (isset($query['timezone'])) {
                $lead->setTimezone($query['timezone']);
            } elseif (isset($query['timezone_offset'])) {
                // timezone_offset holds timezone offset in minutes. Multiply by 60 to get seconds.
                // Multiply by -1 because Firgerprint2 seems to have it the other way around.
                $timezone = (-1 * $query['timezone_offset'] * 60);
                $lead->setTimezone($this->dateTimeHelper->guessTimezoneFromOffset($timezone));
            }
        }

        $query = $this->cleanQuery($query);

        if (isset($query['page_referrer'])) {
            $hit->setReferer($query['page_referrer']);
        }
        if (isset($query['page_language'])) {
            $hit->setPageLanguage($this->limitString($query['page_language']));
        }

        if ($pageTitle = $query['page_title'] ?? ($page instanceof Page ? $page->getTitle() : false)) {
            // Transliterate page titles.
            if ($this->coreParametersHelper->get('transliterate_page_title')) {
                $pageTitle = InputHelper::transliterate($pageTitle);
            }

            $query['page_title'] = $pageTitle;
            $hit->setUrlTitle($this->limitString($pageTitle));
        }

        $hit->setQuery($query);
        $hit->setUrl($query['page_url'] ?? $request->getRequestUri());

        /** @var ConstraintViolationList $errors */
        $errors = $this->validator->validate($hit);
        if ($errors->count() > 0) {
            $this->logger->error((string) $errors);
            // Remove the pre-persisted bare hit so no orphan row is left in the database.
            $this->em->remove($hit);
            $this->em->flush();

            return;
        }

        // Add entry to contact log table
        $this->setLeadManipulator($page, $hit, $lead);

        // Store tracking ID
        $hit->setLead($lead);

        if (!$activeRequest) {
            // Queue is consuming this hit outside of the lead's active request so this must be set in order for listeners to know who the request belongs to
            $this->contactTracker->setSystemContact($lead);
        }

        // Update previous hit's date_left if cookie exists
        // This happens when user navigates from one page to another
        $lastHit = $request->cookies->get('mautic_referer_id');
        if (!empty($lastHit) && is_numeric($lastHit)) {
            // Update the last hit with the date/time the user left
            $this->hitRepository->updateHitDateLeft((int) $lastHit);
        }

        // Check if this is a unique page hit
        $trackingId = $hit->getTrackingId();
        $isUnique   = $this->hitRepository->isUniquePageHit($page, $trackingId, $lead);

        if ($page instanceof Page) {
            $hit->setPageLanguage($this->limitString($page->getLanguage()));

            $isVariant = ($isUnique) ? $page->getVariantStartDate() : false;

            try {
                $this->getRepository()->upHitCount($page->getId(), 1, $isUnique, !empty($isVariant));
            } catch (\Exception $exception) {
                $this->logger->error(
                    $exception->getMessage(),
                    ['exception' => $exception]
                );
            }
        } elseif ($page instanceof Redirect && $this->aggregateAnalyticsHelper->isEnabled()) {
            // Click totals are aggregate analytics, the contact-linked hit above is recorded either way
            try {
                $this->redirectRepository->upHitCount($page->getId(), 1, $isUnique);

                // If this is a trackable, up the trackable counts as well
                if ($hit->getSource() && $hit->getSourceId()) {
                    $this->trackableRepository->upHitCount(
                        $page->getId(),
                        $hit->getSource(),
                        $hit->getSourceId(),
                        1,
                        $isUnique
                    );
                }
            } catch (\Exception $exception) {
                if (MAUTIC_ENV !== 'prod') {
                    throw $exception;
                }
                $this->logger->error(
                    $exception->getMessage(),
                    ['exception' => $exception]
                );
            }
        }

        // glean info from the IP address
        $ipAddress = $hit->getIpAddress();
        if ($ipAddress && $details = $ipAddress->getIpDetails()) {
            $hit->setCountry($this->limitString($details['country']));
            $hit->setRegion($this->limitString($details['region']));
            $hit->setCity($this->limitString($details['city']));
            $hit->setIsp($this->limitString($details['isp']));
            $hit->setOrganization($this->limitString($details['organization']));
        }

        if (!$hit->getReferer()) {
            $hit->setReferer($request->server->get('HTTP_REFERER'));
        }

        $hit->setUserAgent($request->server->get('HTTP_USER_AGENT'));
        $hit->setRemoteHost($this->limitString($request->server->get('REMOTE_HOST')));

        $this->setUtmTags($hit, $lead);

        // get a list of the languages the user prefers
        $browserLanguages = $request->server->get('HTTP_ACCEPT_LANGUAGE');
        if (!empty($browserLanguages)) {
            $languages = explode(',', $browserLanguages);
            foreach ($languages as $k => $l) {
                if (($pos = strpos(';q=', $l)) !== false) {
                    // remove weights
                    $languages[$k] = substr($l, 0, $pos);
                }
            }
            $hit->setBrowserLanguages($languages);
        }

        // Wrap in a try/catch to prevent deadlock errors on busy servers
        try {
            $this->em->persist($hit);
            $this->em->flush();
        } catch (\Exception $exception) {
            if (MAUTIC_ENV === 'dev') {
                throw $exception;
            }
            $this->logger->error(
                $exception->getMessage(),
                ['exception' => $exception]
            );
        }

        if ($this->dispatcher->hasListeners(PageHitEvent::class)) {
            $event = new PageHitEvent($hit, $request, $hit->getCode(), $clickthrough, $isUnique);
            $this->dispatcher->dispatch($event);
        }

        if (null !== $hitDate) {
            if (null === $lead->getLastActive() || $lead->getLastActive() < $hitDate) {
                try {
                    $this->leadRepository->updateLastActive($lead->getId(), $hitDate);
                } catch (\Exception $e) {
                    $data = [
                        'unique'             => ($isUnique ? 'true' : 'false'),
                        'lead'               => $lead->getId(),
                        'page'               => $page->getId(),
                        'hit'                => $hit->getId(),
                        'lastActiveOriginal' => $lead->getLastActive(),
                        'newLastActive'      => $hitDate,
                    ];

                    $this->logger->error(
                        'Failed to update event time due to '.$e->getMessage(),
                        ['context' => $data, 'exception' => (array) $e]
                    );
                }
            }
        }
    }

    /**
     * @param array<mixed> $query
     */
    private function countClickOfUntrackedContact(Redirect $redirect, array $query): void
    {
        try {
            $this->countUntrackedClick($redirect, is_array($query['ct'] ?? null) ? $query['ct'] : []);
        } catch (DBALException $e) {
            // A count that couldn't be written mustn't keep the visitor from the link
            $this->logger->error('Could not count an untracked click: '.$e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * Adds the visit of a contact who turned tracking off to the total of the landing page, with nothing that links
     * it to them. Without an identifier it can't count as unique. Bots, excluded addresses and prefetches aren't
     * counted.
     */
    private function countVisitOfUntrackedContact(Page $page): void
    {
        // Don't skew results with user visits
        if (!$this->security->isAnonymous() || !$this->ipLookupHelper->isRequestCountable()) {
            return;
        }

        if (!$this->aggregateAnalyticsHelper->isEnabled()) {
            return;
        }

        try {
            $this->getRepository()->upHitCount($page->getId());
        } catch (DBALException $e) {
            // A count that couldn't be written mustn't keep the visitor from the page
            $this->logger->error('Could not count an untracked visit: '.$e->getMessage(), ['exception' => $e]);
        }
    }

    /**
     * Counts a click on a tracked link from a visitor Mautic doesn't track, with nothing that links it to them.
     * Without an identifier it can't count as unique. Bots, excluded addresses and prefetches aren't counted.
     *
     * @param array<string, mixed> $clickthrough only the channel the link was sent in is read
     */
    public function countUntrackedClick(Redirect $redirect, array $clickthrough = []): void
    {
        // Don't skew results with user clicks
        if (!$this->security->isAnonymous() || !$this->ipLookupHelper->isRequestCountable()) {
            return;
        }

        if (!$this->aggregateAnalyticsHelper->isEnabled()) {
            return;
        }

        $this->redirectRepository->upHitCount($redirect->getId());

        [$channel, $channelId] = $this->getClickthroughChannel($clickthrough);
        if (null !== $channel && null !== $channelId) {
            $this->trackableRepository->upHitCount($redirect->getId(), $channel, $channelId);
        }
    }

    /**
     * Whether the email bot check takes the click for one a mail scanner made.
     *
     * @param array<string, mixed> $clickthrough
     */
    public function isClickByEmailBot(array $clickthrough, Request $request): bool
    {
        $trackingHash = $clickthrough['stat'] ?? null;
        if (!is_string($trackingHash) || '' === $trackingHash || !array_key_exists('email', $clickthrough)) {
            return false;
        }

        $stat = $this->statRepository->findOneBy(['trackingHash' => $trackingHash]);
        if (!$stat instanceof Stat) {
            return false;
        }

        return $this->isHitByEmailBot($stat, new \DateTime(), (string) $request->server->get('HTTP_USER_AGENT'));
    }

    /**
     * Every click is checked with the address the request came from, which is the visitor's own behind a proxy too.
     * The address that is saved with a hit can't be used: when addresses are anonymised it matches no scanner. This
     * one is on an entity that is never saved, so nothing about the visitor is stored by the check.
     */
    private function isHitByEmailBot(Stat $stat, \DateTimeInterface $dateTime, string $userAgent): bool
    {
        return $this->botRatioHelper->isHitByBot(
            $stat,
            $dateTime,
            new IpAddress((string) $this->ipLookupHelper->getIpAddressFromRequest()),
            $userAgent
        );
    }

    /**
     * Whether the link that was clicked comes from an email that has tracking off, or from a copy that was sent with it
     * off. Such a click is only redirected: no hit, no count and nothing about the visitor is recorded.
     *
     * @param array<string, mixed> $clickthrough
     */
    public function isClickFromUntrackedEmail(array $clickthrough): bool
    {
        // The clickthrough comes from the URL, so anything that isn't the expected shape is ignored
        $trackingHash = $clickthrough['stat'] ?? null;

        if (is_string($trackingHash) && '' !== $trackingHash) {
            if (Stat::isHashUntracked($trackingHash)) {
                return true;
            }

            $stat = $this->statRepository->findOneBy(['trackingHash' => $trackingHash]);

            if ($stat instanceof Stat) {
                return !$stat->allowsTracking();
            }
        }

        $emailId = $clickthrough['email'] ?? null;

        if (!is_numeric($emailId)) {
            return false;
        }

        $email = $this->emailRepository->getEntity((int) $emailId);

        return $email instanceof Email && !$email->allowsTracking();
    }

    /**
     * @param array<string, mixed> $clickthrough
     *
     * @return array{0: ?string, 1: ?int}
     */
    private function getClickthroughChannel(array $clickthrough): array
    {
        // The clickthrough comes from the URL, so anything that isn't the expected shape is ignored
        $channel = $clickthrough['channel'] ?? null;
        $source  = $clickthrough['source'] ?? null;
        if (is_array($channel) && 1 === count($channel)) {
            [$name, $id] = [key($channel), reset($channel)];
        } elseif (is_array($channel) && [] !== $channel) {
            [$name, $id] = [$channel[0] ?? null, $channel[1] ?? null];
        } elseif (is_array($source) && [] !== $source) {
            [$name, $id] = [$source[0] ?? null, $source[1] ?? null];
        } else {
            return [null, null];
        }

        if (!is_string($name) || '' === $name || !is_numeric($id)) {
            return [null, null];
        }

        return [$name, (int) $id];
    }

    public function getHitQuery(Request $request, Redirect|Page|null $page = null): array
    {
        $get  = $request->query->all();
        $post = $request->request->all();

        $query = \array_merge($get, $post);

        // Set generated page url
        $query['page_url'] = $this->getPageUrl($request, $page);

        // get all params from the url (actual url or passed in as page_url)
        if (!empty($query['page_url'])) {
            $queryUrl = $this->getQueryFromUrl($query['page_url']);
            $query    = \array_merge($queryUrl, $query);
        }

        // Process clickthrough if applicable
        if (!empty($query['ct'])) {
            $query['ct'] = $this->decodeArrayFromUrl($query['ct']);
        }

        return $query;
    }

    /**
     * Get array of page builder tokens from bundles subscribed to PageBuilderEvent.
     *
     * @param array|string $requestedComponents all | tokens | abTestWinnerCriteria
     */
    public function getBuilderComponents(?Page $page = null, $requestedComponents = 'all', string $tokenFilter = ''): array
    {
        $event = new PageBuilderEvent($this->translator, $page, $requestedComponents, $tokenFilter);
        $this->dispatcher->dispatch($event);

        return $this->getCommonBuilderComponents($requestedComponents, $event);
    }

    /**
     * Get number of page bounces.
     *
     * @return mixed[]
     */
    public function getBounces(Page $page, ?\DateTime $fromDate = null): array
    {
        return $this->hitRepository->getBounces($page->getId(), $fromDate);
    }

    /**
     * Joins the page table and limits created_by to currently logged in user.
     */
    public function limitQueryToCreator(QueryBuilder $q): void
    {
        $q->join('t', MAUTIC_TABLE_PREFIX.'pages', 'p', 'p.id = t.page_id')
            ->andWhere('p.created_by = :userId')
            ->setParameter('userId', $this->userHelper->getUser()->getId());
    }

    /**
     * Get line chart data of hits.
     *
     * @param ?string              $unit          {@link php.net/manual/en/function.date.php#refsect1-function.date-parameters}
     * @param string               $dateFormat
     * @param array<string, mixed> $filter
     */
    public function getHitsLineChartData($unit, \DateTime $dateFrom, \DateTime $dateTo, $dateFormat = null, array $filter = [], bool $canViewOthers = true): array
    {
        $flag = null;

        if (isset($filter['flag'])) {
            $flag = $filter['flag'];
            unset($filter['flag']);
        }

        $chart = new LineChart($unit, $dateFrom, $dateTo, $dateFormat);
        $query = new ChartQuery($this->em->getConnection(), $dateFrom, $dateTo);

        if (!$flag || 'total_and_unique' == $flag) {
            $q = $query->prepareTimeDataQuery('page_hits', 'date_hit', $filter);

            if (!$canViewOthers) {
                $this->limitQueryToCreator($q);
            }

            $data = $query->loadAndBuildTimeData($q);
            $chart->setDataset($this->translator->trans('mautic.page.show.total.visits'), $data);
        }

        if ('unique' == $flag || 'total_and_unique' == $flag) {
            $q = $query->prepareTimeDataQuery(
                'page_hits',
                'date_hit',
                $filter,
                'distinct(t.lead_id)',
                true,
                false
            );

            if (!$canViewOthers) {
                $this->limitQueryToCreator($q);
            }

            $data = $query->loadAndBuildTimeData($q);
            $chart->setDataset($this->translator->trans('mautic.page.show.unique.visits'), $data);
        }

        return $chart->render();
    }

    /**
     * Get data for pie chart showing new vs returning leads.
     * Returning leads are even leads who visits 2 different page once.
     *
     * @return array<string, array<int|string>>
     */
    public function getUniqueVsReturningPieChartData(\DateTime $dateFrom, \DateTime $dateTo, bool $canViewOthers = true): array
    {
        $chart              = new PieChart();
        $query              = new ChartQuery($this->em->getConnection(), $dateFrom, $dateTo);

        $filters = [
            'lead_id' => [
                'expression' => 'isNotNull',
            ],
            'date_left' => [
                'expression' => 'isNull',
            ],
            'redirect_id' => [
                'expression' => 'isNull',
            ],
            'email_id' => [
                'expression' => 'isNull',
            ],
        ];

        $allQ               = $query->getCountQuery('page_hits', 'id', 'date_hit', $filters);

        if (!$canViewOthers) {
            $this->limitQueryToCreator($allQ);
        }

        $allQ->resetQueryPart('select')->select('t.lead_id');
        $allQ->groupBy('t.lead_id');

        // fetch all group by lead_id
        $q  = $this->em->getConnection()->createQueryBuilder();
        $q->select('COUNT(*) as count')
            ->from(
                sprintf('(%s)', $allQ->getSQL()),
                'tt'
            );
        $q->setParameters($allQ->getParameters());
        $all       = $query->fetchCount($q);

        // date_left is NULL more like 1 mean returned visitor
        $allQ->having('COUNT(t.id) > 1');
        $q  = $this->em->getConnection()->createQueryBuilder();
        $q->select('COUNT(*) as count')
            ->from(
                sprintf('(%s)', $allQ->getSQL()),
                'tt'
            );
        $q->setParameters($allQ->getParameters());
        $returning = $query->fetchCount($q);

        $unique    = $all - $returning;
        $chart->setDataset($this->translator->trans('mautic.page.unique'), $unique);
        $chart->setDataset($this->translator->trans('mautic.page.graph.pie.new.vs.returning.returning'), $returning);

        return $chart->render();
    }

    /**
     * Get pie chart data of dwell times.
     */
    public function getDwellTimesPieChartData(\DateTime $dateFrom, \DateTime $dateTo, array $filters = [], bool $canViewOthers = true): array
    {
        $timesOnSite = $this->hitRepository->getDwellTimeLabels();
        $chart       = new PieChart();
        $query       = new ChartQuery($this->em->getConnection(), $dateFrom, $dateTo);

        foreach ($timesOnSite as $time) {
            $q = $query->getCountDateDiffQuery('page_hits', 'date_hit', 'date_left', $time['from'], $time['till'], $filters);

            if (!$canViewOthers) {
                $this->limitQueryToCreator($q);
            }

            $data = $query->fetchCountDateDiff($q);
            $chart->setDataset($time['label'], $data);
        }

        return $chart->render();
    }

    /**
     * Get bar chart data of hits.
     */
    public function getDeviceGranularityData(\DateTime $dateFrom, \DateTime $dateTo, array $filters = [], bool $canViewOthers = true): array
    {
        $q = $this->em->getConnection()->createQueryBuilder();

        $q->select('count(h.id) as count, ds.device as device')
            ->from(MAUTIC_TABLE_PREFIX.'page_hits', 'h')
            ->join('h', MAUTIC_TABLE_PREFIX.'lead_devices', 'ds', 'ds.id=h.device_id')
            ->orderBy('device', 'DESC')
            ->andWhere($q->expr()->gte('h.date_hit', ':date_from'))
            ->setParameter('date_from', $dateFrom->format('Y-m-d'))
            ->andWhere($q->expr()->lte('h.date_hit', ':date_to'))
            ->setParameter('date_to', $dateTo->format('Y-m-d 23:59:59'));
        $q->groupBy('ds.device');

        $results = $q->executeQuery()->fetchAllAssociative();

        $chart   = new PieChart();

        if ($results === []) {
            $results[] = [
                'device' => $this->translator->trans('mautic.report.report.noresults'),
                'count'  => 0,
            ];
        }

        foreach ($results as $result) {
            $label = empty($result['device']) ? $this->translator->trans('mautic.core.no.info') : $result['device'];

            $chart->setDataset($label, $result['count']);
        }

        return $chart->render();
    }

    /**
     * Get a list of popular (by hits) pages.
     */
    public function getPopularPages(int $limit = 10, ?\DateTime $dateFrom = null, ?\DateTime $dateTo = null, array $filters = [], bool $canViewOthers = true): array
    {
        $q = $this->em->getConnection()->createQueryBuilder();
        $q->select('COUNT(DISTINCT t.id) AS hits, p.id, p.title, p.alias')
            ->from(MAUTIC_TABLE_PREFIX.'page_hits', 't')
            ->join('t', MAUTIC_TABLE_PREFIX.'pages', 'p', 'p.id = t.page_id')
            ->orderBy('hits', 'DESC')
            ->groupBy('p.id')
            ->setMaxResults($limit);

        if (!$canViewOthers) {
            $q->andWhere('p.created_by = :userId')
                ->setParameter('userId', $this->userHelper->getUser()->getId());
        }

        $chartQuery = new ChartQuery($this->em->getConnection(), $dateFrom, $dateTo);
        $chartQuery->applyFilters($q, $filters);
        $chartQuery->applyDateFilters($q, 'date_hit');

        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * Get a list of pages created in a date range.
     */
    public function getPageList(int $limit = 10, ?\DateTime $dateFrom = null, ?\DateTime $dateTo = null, array $filters = [], bool $canViewOthers = true): array
    {
        $q = $this->em->getConnection()->createQueryBuilder();
        $q->select('t.id, t.title AS name, t.date_added, t.date_modified')
            ->from(MAUTIC_TABLE_PREFIX.'pages', 't')
            ->setMaxResults($limit);

        if (!$canViewOthers) {
            $q->andWhere('t.created_by = :userId')
                ->setParameter('userId', $this->userHelper->getUser()->getId());
        }

        $chartQuery = new ChartQuery($this->em->getConnection(), $dateFrom, $dateTo);
        $chartQuery->applyFilters($q, $filters);
        $chartQuery->applyDateFilters($q, 'date_added');

        return $q->executeQuery()->fetchAllAssociative();
    }

    /**
     * Get all params (e.g. UTM tags) from a url.
     */
    private function getQueryFromUrl(string $pageUrl): array
    {
        $query    = [];
        $urlQuery = parse_url($pageUrl, PHP_URL_QUERY);

        if (empty($urlQuery)) {
            return $query;
        }

        if (is_string($urlQuery)) {
            $urlQueryArray = Query::parse($urlQuery);

            foreach ($urlQueryArray as $key => $value) {
                if (is_string($value)) {
                    $key         = strtolower($key);
                    $query[$key] = urldecode($value);
                }
            }
        }

        return $query;
    }

    /**
     * Set UTM Tags based on the query of a page hit.
     */
    private function setUtmTags(Hit $hit, Lead $lead): void
    {
        // Add UTM tags entry if a UTM tag exist
        $queryHasUtmTags = false;
        $query           = $hit->getQuery();
        foreach ($query as $key => $value) {
            if (str_contains($key, 'utm_')) {
                $queryHasUtmTags = true;
                break;
            }
        }

        if ($queryHasUtmTags) {
            $utmTags = new UtmTag();
            $utmTags->setDateAdded($hit->getDateHit());
            $utmTags->setUrl($hit->getUrl());
            $utmTags->setReferer($hit->getReferer());
            $utmTags->setQuery($hit->getQuery());
            $utmTags->setUserAgent($hit->getUserAgent());
            $utmTags->setRemoteHost($hit->getRemoteHost());
            $utmTags->setLead($lead);

            if (array_key_exists('utm_campaign', $query)) {
                $utmTags->setUtmCampaign($query['utm_campaign']);
            }
            if (array_key_exists('utm_term', $query)) {
                $utmTags->setUtmTerm($query['utm_term']);
            }
            if (array_key_exists('utm_content', $query)) {
                $utmTags->setUtmContent($query['utm_content']);
            }
            if (array_key_exists('utm_medium', $query)) {
                $utmTags->setUtmMedium($query['utm_medium']);
            }
            if (array_key_exists('utm_source', $query)) {
                $utmTags->setUtmSource($query['utm_source']);
            }

            $this->utmTagRepository->saveEntity($utmTags);

            $this->leadModel->setUtmTags($lead, $utmTags);
        }
    }

    private function setLeadManipulator(Page|Redirect|null $page, Hit $hit, Lead $lead): void
    {
        // Only save the lead and dispatch events if needed
        $source   = 'hit';
        $sourceId = $hit->getId();
        if ($page) {
            $source   = $page instanceof Page ? 'page' : 'redirect';
            $sourceId = $page->getId();
        }

        $lead->setManipulator(
            new LeadManipulator(
                'page',
                $source,
                $sourceId,
                $hit->getUrl()
            )
        );

        $this->leadModel->saveEntity($lead);
    }

    /**
     * @return mixed|string
     */
    private function getPageUrl(Request $request, Redirect|Page|null $page)
    {
        // Default to page_url set in the query from tracking pixel and/or contactfield token
        if ($pageURL = $request->attributes->all()['page_url'] ?? $request->query->all()['page_url'] ?? $request->request->all()['page_url'] ?? null) {
            return $pageURL;
        }

        if ($page instanceof Redirect) {
            // use the configured redirect URL
            return $page->getUrl();
        }

        // Use the current URL
        $isPageEvent = false;
        if (str_contains((string) $request->server->get('REQUEST_URI'), $this->router->generate('mautic_page_tracker'))) {
            // Tracking pixel is used
            if ($request->server->get('QUERY_STRING')) {
                parse_str($request->server->get('QUERY_STRING'), $query);
                $isPageEvent = true;
            }
        } elseif (str_contains((string) $request->server->get('REQUEST_URI'), $this->router->generate('mautic_page_tracker_cors'))) {
            $query       = $request->request->all();
            $isPageEvent = true;
        }

        if ($isPageEvent) {
            $pageURL = $request->server->get('HTTP_REFERER');

            // if additional data were sent with the tracking pixel
            if (isset($query)) {
                // URL attr 'd' is encoded so let's decode it first.
                $decoded = false;
                if (isset($query['d'])) {
                    // parse_str auto urldecodes
                    $query   = $this->decodeArrayFromUrl($query['d'], false);
                    $decoded = true;
                }

                if (is_array($query) && [] !== $query) {
                    if (isset($query['page_url'])) {
                        $pageURL = $query['page_url'];
                        if (!$decoded) {
                            $pageURL = urldecode($pageURL);
                        }
                    }

                    if (isset($query['page_referrer'])) {
                        if (!$decoded) {
                            $query['page_referrer'] = urldecode($query['page_referrer']);
                        }
                    }

                    if (isset($query['page_language'])) {
                        if (!$decoded) {
                            $query['page_language'] = urldecode($query['page_language']);
                        }
                    }

                    if (isset($query['page_title'])) {
                        if (!$decoded) {
                            $query['page_title'] = urldecode($query['page_title']);
                        }
                    }

                    if (isset($query['tags'])) {
                        if (!$decoded) {
                            $query['tags'] = urldecode($query['tags']);
                        }
                    }
                }
            }

            return $pageURL;
        }

        $pageURL = 'http';
        if ('on' == $request->server->get('HTTPS')) {
            $pageURL .= 's';
        }
        $pageURL .= '://';

        if (!in_array((int) $request->server->get('SERVER_PORT', 80), [80, 8080, 443], true)) {
            return $pageURL.$request->server->get('SERVER_NAME').':'.$request->server->get('SERVER_PORT').
                $request->server->get('REQUEST_URI');
        }

        return $pageURL.$request->server->get('SERVER_NAME').$request->server->get('REQUEST_URI');
    }

    /**
     * Converts a variant to the main item and the original main item a variant.
     */
    public function convertWinnerVariant(VariantEntityInterface $entity): void
    {
        // let saveEntities() know it does not need to set variant start dates
        $this->inConversion = true;

        $this->variantConverterService->convertWinnerVariant($entity);
        /** @var iterable<Page> $save */
        $save = $this->variantConverterService->getUpdatedVariants();

        // save the entities
        $this->saveEntities($save, false);
    }

    /**
     * Cleans query params saving url values.
     */
    private function cleanQuery(array $query): array
    {
        foreach ($query as $key => $value) {
            if (filter_var($value, FILTER_VALIDATE_URL)) {
                $query[$key] = InputHelper::url($value);
            } else {
                $query[$key] = InputHelper::clean($value);
            }
        }

        return $query;
    }

    /**
     * This function limits $value to desired length.
     *
     * @param mixed $value The string to limit or other value to return as-is
     *
     * @return mixed The limited string or the original value if not a string
     */
    private function limitString(mixed $value)
    {
        if (!is_string($value)) {
            return $value;
        }

        if (self::MAX_FIELD_LENGTH >= mb_strwidth($value, self::STRING_ENCODING)) {
            return $value;
        }

        return rtrim(mb_strimwidth($value, 0, self::MAX_FIELD_LENGTH, '', self::STRING_ENCODING));
    }
}
