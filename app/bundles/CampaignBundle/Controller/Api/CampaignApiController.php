<?php

namespace Mautic\CampaignBundle\Controller\Api;

use Doctrine\Persistence\ManagerRegistry;
use Mautic\ApiBundle\Controller\CommonApiController;
use Mautic\ApiBundle\Helper\EntityResultHelper;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\CampaignBundle\Entity\Event;
use Mautic\CampaignBundle\Helper\CampaignContactCountHelper;
use Mautic\CampaignBundle\Membership\MembershipManager;
use Mautic\CampaignBundle\Model\CampaignModel;
use Mautic\CampaignBundle\Model\EventModel;
use Mautic\CoreBundle\Controller\Api\StatsApiController;
use Mautic\CoreBundle\Event\EntityExportEvent;
use Mautic\CoreBundle\Event\EntityImportEvent;
use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Helper\AppVersion;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\ImportHelper;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\FormBundle\Exception\InvalidImportAliasException;
use Mautic\LeadBundle\Controller\LeadAccessTrait;
use Mautic\LeadBundle\Model\LeadModel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\ConstraintViolationListInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * @extends CommonApiController<Campaign>
 */
final class CampaignApiController extends CommonApiController
{
    use LeadAccessTrait;

    /**
     * @var CampaignModel|null
     */
    protected $model;

    public function __construct(
        CorePermissions $security,
        Translator $translator,
        EntityResultHelper $entityResultHelper,
        RouterInterface $router,
        FormFactoryInterface $formFactory,
        AppVersion $appVersion,
        private readonly RequestStack $requestStack,
        private readonly MembershipManager $membershipManager,
        ManagerRegistry $doctrine,
        ModelFactory $modelFactory,
        EventDispatcherInterface $dispatcher,
        CoreParametersHelper $coreParametersHelper,
        private readonly ValidatorInterface $validator,
        private readonly EventModel $eventModel,
        private readonly CampaignContactCountHelper $contactCountHelper,
        CampaignModel $campaignModel,
        private readonly LeadModel $leadModel,
    ) {
        $this->model             = $campaignModel;
        $this->entityClass       = Campaign::class;
        $this->entityNameOne     = 'campaign';
        $this->entityNameMulti   = 'campaigns';
        $this->permissionBase    = 'campaign:campaigns';
        $this->serializerGroups  = [
            'campaignDetails',
            'campaignEventDetails',
            'categoryList',
            'publishDetails',
            'leadListList',
            'formList',
        ];

        parent::__construct($security, $translator, $entityResultHelper, $router, $formFactory, $appVersion, $requestStack, $doctrine, $modelFactory, $dispatcher, $coreParametersHelper);
    }

    public function getEntitiesAction(Request $request, UserHelper $userHelper): Response
    {
        $response = parent::getEntitiesAction($request, $userHelper);

        $withCounts = $request->query->has('withContactCounts')
            && 'false' !== strtolower((string) $request->query->get('withContactCounts', 'true'));
        if (!$withCounts) {
            return $response;
        }

        $content = json_decode($response->getContent(), true);

        if (!isset($content[$this->entityNameMulti]) || empty($content[$this->entityNameMulti])) {
            return $response;
        }

        $campaignIds = array_keys($content[$this->entityNameMulti]);

        $contactCounts = $this->contactCountHelper->getContactCounts($campaignIds);

        foreach ($content[$this->entityNameMulti] as $id => &$campaign) {
            $campaign['contactCount']          = $contactCounts[$id]['contactCount'] ?? 0;
            $campaign['contactCountFetchedAt'] = $contactCounts[$id]['countFetchedAt'] ?? null;
        }

        $response->setContent(json_encode($content));

        return $response;
    }

    /**
     * Adds a lead to a campaign.
     *
     * @param int        $id     Campaign ID
     *
     * @throws NotFoundHttpException
     */
    #[Route(
        path: '/api/campaigns/{id}/contact/{leadId}/add',
        name: 'mautic_api_campaignaddcontact',
        requirements: ['id' => '\d+', 'leadId' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function addLeadAction(int $id, int|string $leadId): Response
    {
        $entity = $this->model->getEntity($id);
        if (null !== $entity) {
            $lead = $this->leadModel->getEntity($leadId);

            if (null == $lead) {
                return $this->notFound();
            }
            if (!$this->security->hasEntityAccess('lead:leads:editown', 'lead:leads:editother', $lead->getOwner())) {
                return $this->accessDenied();
            }

            $this->membershipManager->addContact($lead, $entity);

            $view = $this->view(['success' => 1], Response::HTTP_OK);

            return $this->handleView($view);
        }

        return $this->notFound();
    }

    /**
     * Removes given lead from a campaign.
     *
     * @param int $id     Campaign ID
     *
     * @throws NotFoundHttpException
     */
    #[Route(
        path: '/api/campaigns/{id}/contact/{leadId}/remove',
        name: 'mautic_api_campaignremovecontact',
        requirements: ['id' => '\d+', 'leadId' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function removeLeadAction(int $id, int|string $leadId): Response
    {
        $entity = $this->model->getEntity($id);
        if (null !== $entity) {
            $lead = $this->checkLeadAccess($leadId, 'edit');
            if ($lead instanceof Response) {
                return $lead;
            }

            $this->membershipManager->removeContact($lead, $entity);

            $view = $this->view(['success' => 1], Response::HTTP_OK);

            return $this->handleView($view);
        }

        return $this->notFound();
    }

    /**
     * @param Campaign             $entity
     * @param FormInterface<mixed> $form
     * @param array<mixed>         $parameters
     */
    protected function preSaveEntity(object &$entity, FormInterface $form, array $parameters, string $action = 'edit'): Response|array|null
    {
        $method = $this->requestStack->getCurrentRequest()->getMethod();

        if ('POST' === $method || 'PUT' === $method) {
            if (empty($parameters['events'])) {
                $msg = $this->translator->trans('mautic.campaign.form.events.notempty', [], 'validators');

                return $this->returnError($msg, Response::HTTP_BAD_REQUEST);
            }
            if (empty($parameters['lists']) && empty($parameters['forms'])) {
                $msg = $this->translator->trans('mautic.campaign.form.sources.notempty', [], 'validators');

                return $this->returnError($msg, Response::HTTP_BAD_REQUEST);
            }
        }

        foreach (['lists', 'forms'] as $source) {
            if (isset($parameters[$source]) && !is_array($parameters[$source])) {
                return $this->returnError('$campaign['.$source.'] must be an array', Response::HTTP_BAD_REQUEST);
            }
        }

        $deletedSources = ['lists' => [], 'forms' => []];
        $deletedEvents  = [];
        $currentSources = [
            'lists' => isset($parameters['lists']) ? $this->modifyCampaignEventArray($parameters['lists']) : [],
            'forms' => isset($parameters['forms']) ? $this->modifyCampaignEventArray($parameters['forms']) : [],
        ];

        // delete events and sources which does not exist in the PUT request
        if ('PUT' === $method) {
            $requestEventIds   = [];
            $requestSegmentIds = [];
            $requestFormIds    = [];

            foreach ($parameters['events'] as $key => $requestEvent) {
                if (!isset($requestEvent['id'])) {
                    return $this->returnError('$campaign[events]['.$key.']["id"] is missing', Response::HTTP_BAD_REQUEST);
                }
                $requestEventIds[] = $requestEvent['id'];
            }

            foreach ($entity->getEvents() as $currentEvent) {
                if (!in_array($currentEvent->getId(), $requestEventIds)) {
                    $deletedEvents[] = ['id' => $currentEvent->getId()];
                }
            }

            if (isset($parameters['lists'])) {
                foreach ($parameters['lists'] as $requestSegment) {
                    if (!isset($requestSegment['id'])) {
                        return $this->returnError('$campaign[lists]['.$key.']["id"] is missing', Response::HTTP_BAD_REQUEST);
                    }
                    $requestSegmentIds[] = $requestSegment['id'];
                }
            }

            foreach ($entity->getLists() as $currentSegment) {
                if (!in_array($currentSegment->getId(), $requestSegmentIds)) {
                    $deletedSources['lists'][$currentSegment->getId()] = 'ignore';
                }
            }

            if (isset($parameters['forms'])) {
                foreach ($parameters['forms'] as $requestForm) {
                    if (!isset($requestForm['id'])) {
                        return $this->returnError('$campaign[forms]['.$key.']["id"] is missing', Response::HTTP_BAD_REQUEST);
                    }
                    $requestFormIds[] = $requestForm['id'];
                }
            }

            foreach ($entity->getForms() as $currentForm) {
                if (!in_array($currentForm->getId(), $requestFormIds)) {
                    $deletedSources['forms'][$currentForm->getId()] = 'ignore';
                }
            }
        }

        // Set lead sources
        $this->model->setLeadSources($entity, $currentSources, $deletedSources);

        // Build and set Event entities
        if (isset($parameters['events']) && isset($parameters['canvasSettings'])) {
            $this->model->setEvents($entity, $parameters['events'], $parameters['canvasSettings'], $deletedEvents);
        }

        /** @var array<ConstraintViolationListInterface<ConstraintViolationInterface>> $eventViolations */
        $eventViolations = array_filter(
            array_map(
                fn (Event $event): ConstraintViolationListInterface => $this->validator->validate($event),
                $entity->getEvents()->toArray()
            ),
            fn (ConstraintViolationListInterface $error): bool => $error->count() > 0
        );

        if (count($eventViolations) > 0) {
            $errors = [];
            foreach ($eventViolations as $violationList) {
                foreach ($violationList as $violation) {
                    $errors[] = [
                        'code'    => $violation->getCode(),
                        'message' => $violation->getMessage(),
                        'details' => $violation->getPropertyPath(),
                        'type'    => 'validation',
                    ];
                }
            }

            $view = $this->view(['errors' => $errors], Response::HTTP_UNPROCESSABLE_ENTITY);

            return $this->handleView($view);
        }

        // Persist to the database before building connection so that IDs are available
        $this->model->saveEntity($entity);

        // Update canvas settings with new event IDs then save
        if (isset($parameters['canvasSettings'])) {
            $this->model->setCanvasSettings($entity, $parameters['canvasSettings']);
        }

        if (Request::METHOD_PUT === $method && [] !== $deletedEvents) {
            $this->eventModel->deleteEvents($entity->getEvents()->toArray(), $deletedEvents);
        }

        return null;
    }

    /**
     * Change the array structure.
     */
    private function modifyCampaignEventArray(array $events): array
    {
        $updatedEvents = [];

        foreach ($events as $event) {
            if (!empty($event['id'])) {
                $updatedEvents[$event['id']] = 'ignore';
            }
        }

        return $updatedEvents;
    }

    /**
     * Obtains a list of campaign contacts.
     */
    #[Route(
        path: '/api/campaigns/{id}/contacts',
        name: 'mautic_api_campaigngetcontacts',
        requirements: ['id' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['GET']
    )]
    public function getContactsAction(Request $request, int $id): Response
    {
        $entity = $this->model->getEntity($id);

        if (null === $entity) {
            return $this->notFound();
        }

        if (!$this->checkEntityAccess($entity)) {
            return $this->accessDenied();
        }

        $where = InputHelper::clean($request->query->get('where') ?? []);
        $order = InputHelper::clean($request->query->get('order') ?? []);
        $start = (int) $request->query->get('start', 0);
        $limit = (int) $request->query->get('limit', 100);

        $where[] = [
            'col'  => 'campaign_id',
            'expr' => 'eq',
            'val'  => $id,
        ];

        $where[] = [
            'col'  => 'manually_removed',
            'expr' => 'eq',
            'val'  => 0,
        ];

        return $this->forward(
            StatsApiController::class.'::listAction',
            [
                'table'     => 'campaign_leads',
                'itemsName' => 'contacts',
                'order'     => $order,
                'where'     => $where,
                'start'     => $start,
                'limit'     => $limit,
            ]
        );
    }

    #[Route(
        path: '/api/campaigns/clone/{campaignId}',
        name: 'mautic_api_contact_clone_campaign',
        requirements: ['campaignId' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function cloneCampaignAction(int $campaignId): Response
    {
        if (empty($campaignId) || false == intval($campaignId)) {
            return $this->notFound();
        }

        $original = $this->model->getEntity($campaignId);
        if (empty($original)) {
            return $this->notFound();
        }
        $entity = clone $original;

        if (!$this->checkEntityAccess($entity, 'create')) {
            return $this->accessDenied();
        }

        $this->model->saveEntity($entity);

        $headers = [];
        // return the newly created entities location if applicable

        $route               = 'mautic_api_campaigns_getone';
        $headers['Location'] = $this->generateUrl(
            $route,
            array_merge(['id' => $entity->getId()], $this->routeParams),
            UrlGeneratorInterface::ABSOLUTE_URL
        );

        $view = $this->view([$this->entityNameOne => $entity], Response::HTTP_OK, $headers);

        $this->setSerializationContext($view);

        return $this->handleView($view);
    }

    /**
     * Get a list of events.
     */
    #[Route(
        path: '/api/campaigns/export/{campaignId}',
        name: 'mautic_api_export_campaign',
        requirements: ['campaignId' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['GET']
    )]
    public function exportCampaignAction(int $campaignId): Response
    {
        // Check if the campaign exists
        $campaign = $this->model->getEntity($campaignId);
        if (!$campaign) {
            return $this->notFound();
        }

        // Check if user has permission to export campaigns
        if (!$this->security->isGranted('campaign:export:enable', 'MATCH_ONE')) {
            return $this->accessDenied();
        }

        // Dispatch event to collect campaign data for export
        $event = new EntityExportEvent(Campaign::ENTITY_NAME, $campaignId);
        $this->dispatcher->dispatch($event);
        $data = $event->getEntities();

        // Prepare response
        $view = $this->view([$data], Response::HTTP_OK);
        $this->setSerializationContext($view);

        return $this->handleView($view);
    }

    #[Route(
        path: '/api/campaigns/import',
        name: 'mautic_api_import_campaign',
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function importCampaignAction(Request $request, UserHelper $userHelper, ImportHelper $importHelper): Response
    {
        // Check if user has permission to import campaigns
        if (!$this->security->isGranted('campaign:imports:create')) {
            return $this->accessDenied();
        }

        // Decode request JSON
        $data = json_decode($request->getContent(), true);

        if (!$data || !isset($data[0][Campaign::ENTITY_NAME])) {
            $files = $request->files->all();

            if (1 !== count($files)) {
                return $this->handleView(
                    $this->view(['error' => $this->translator->trans('mautic.campaign.api.import.incorrect_zip_file', [], 'messages')], Response::HTTP_BAD_REQUEST)
                );
            }

            $uploadedFile = array_values($files)[0];

            if (!$uploadedFile instanceof UploadedFile) {
                return $this->handleView(
                    $this->view(['error' => $this->translator->trans('mautic.campaign.api.import.incorrect_zip_file', [], 'messages')], Response::HTTP_BAD_REQUEST)
                );
            }

            if (!$uploadedFile->isValid()) {
                return $this->handleView(
                    $this->view(['error' => $this->translator->trans('mautic.campaign.api.import.upload_failed', [], 'messages')], Response::HTTP_BAD_REQUEST)
                );
            }

            if ('zip' !== strtolower($uploadedFile->getClientOriginalExtension())) {
                return $this->handleView(
                    $this->view(['error' => $this->translator->trans('mautic.campaign.api.import.incorrect_upload_file_format', [], 'messages')], Response::HTTP_BAD_REQUEST)
                );
            }

            $zipPath = $uploadedFile->getPathname();

            if (!file_exists($zipPath)) {
                return $this->handleView(
                    $this->view(['error' => $this->translator->trans('mautic.campaign.api.import.uploaded_file_no_exist', [], 'messages')], Response::HTTP_INTERNAL_SERVER_ERROR)
                );
            }

            try {
                $data = $importHelper->readZipFile($zipPath);
            } catch (\RuntimeException $e) {
                unlink($zipPath);

                return $this->handleView(
                    $this->view(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST)
                );
            }
        }
        $importHelper->recursiveRemoveEmailaddress($data);
        $userId = $userHelper->getUser()->getId();

        try {
            foreach ($data as $entity) {
                $event  = new EntityImportEvent(Campaign::ENTITY_NAME, $entity, $userId);
                $this->dispatcher->dispatch($event);
            }
        } catch (InvalidImportAliasException $e) {
            // Like an archive that can't be read
            return $this->handleView($this->view(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST));
        }
        $view = $this->view([$this->translator->trans('mautic.campaign.campaign.import.finished', [], 'messages')], Response::HTTP_CREATED);
        $this->setSerializationContext($view);

        return $this->handleView($view);
    }
}
