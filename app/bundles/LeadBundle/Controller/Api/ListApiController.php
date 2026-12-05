<?php

namespace Mautic\LeadBundle\Controller\Api;

use Doctrine\Persistence\ManagerRegistry;
use Mautic\ApiBundle\Controller\CommonApiController;
use Mautic\ApiBundle\Helper\EntityResultHelper;
use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Helper\AppVersion;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\LeadBundle\Controller\LeadAccessTrait;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Model\ListModel;
use Mautic\LeadBundle\Security\Permissions\LeadPermissions;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * @extends CommonApiController<LeadList>
 */
final class ListApiController extends CommonApiController
{
    use LeadAccessTrait;

    /**
     * @var ListModel|null
     */
    protected $model;

    public function __construct(
        CorePermissions $security,
        Translator $translator,
        EntityResultHelper $entityResultHelper,
        RouterInterface $router,
        FormFactoryInterface $formFactory,
        AppVersion $appVersion,
        RequestStack $requestStack,
        ManagerRegistry $doctrine,
        ModelFactory $modelFactory,
        EventDispatcherInterface $dispatcher,
        CoreParametersHelper $coreParametersHelper,
        private readonly ListModel $listModel,
        private readonly LeadModel $leadModel,
    ) {
        $this->model            = $listModel;
        $this->entityClass      = LeadList::class;
        $this->entityNameOne    = 'list';
        $this->entityNameMulti  = 'lists';
        $this->serializerGroups = [
            'leadListDetails',
            'userList',
            'publishDetails',
            'ipAddress',
            'categoryList',
        ];

        parent::__construct($security, $translator, $entityResultHelper, $router, $formFactory, $appVersion, $requestStack, $doctrine, $modelFactory, $dispatcher, $coreParametersHelper);
    }

    protected function getEntityFormOptions(): array
    {
        return ['localize_public_name' => false];
    }

    /**
     * @deprecated This conversion won't be needed in couple of years.
     *
     * The 'filter' and 'display' fields used to be part of each segment filter root array.
     * Those fields were moved to 'properties' subarray. We have to ensure BC and remove them
     * from filter root array so Symfony forms would not fail with unknown field error.
     */
    protected function prepareParametersForBinding(Request $request, array $parameters, object $entity, string $action): array
    {
        if (empty($parameters['filters']) || !is_array($parameters['filters'])) {
            return $parameters;
        }

        foreach ($parameters['filters'] as $key => $filter) {
            $bcFilterValue                                       = $filter['filter'] ?? null;
            $filterValue                                         = $filter['properties']['filter'] ?? $bcFilterValue;
            $parameters['filters'][$key]['properties']['filter'] = $filterValue;

            if (!empty($filter['display']) && !isset($filter['properties']['display'])) {
                $parameters['filters'][$key]['properties']['display'] = $filter['display'];
            }

            unset($parameters['filters'][$key]['filter'], $parameters['filters'][$key]['display']);
        }

        return $parameters;
    }

    /**
     * Obtains a list of entities.
     */
    public function getEntitiesAction(Request $request, UserHelper $userHelper): Response
    {
        $withCounts = $request->query->has('withCounts');
        $response   = parent::getEntitiesAction($request, $userHelper);

        if ($withCounts && $response instanceof Response && Response::HTTP_OK === $response->getStatusCode()) {
            $content = json_decode($response->getContent(), true);

            if (isset($content['lists']) && is_array($content['lists'])) {
                $segmentIds = array_column($content['lists'], 'id');

                if ([] !== $segmentIds) {
                    /** @var ListModel $model */
                    $model      = $this->model;
                    $leadCounts = $model->getSegmentContactCount($segmentIds);

                    foreach ($content['lists'] as &$segment) {
                        $segment['contactCount'] = $leadCounts[$segment['id']] ?? 0;
                    }

                    $view = $this->view($content, Response::HTTP_OK);
                    $this->setSerializationContext($view);

                    return $this->handleView($view);
                }
            }
        }

        return $response;
    }

    /**
     * Obtains a list of smart lists for the user.
     */
    #[Route(
        path: '/api/contacts/list/segments',
        name: 'mautic_api_getcontactsegments',
        defaults: ['_format' => 'json'],
        methods: ['GET']
    )]
    public function getListsAction(): Response
    {
        $lists   = $this->listModel->getUserLists();
        $view    = $this->view($lists, Response::HTTP_OK);
        $context = $view->getContext()->setGroups(['leadListList']);
        $view->setContext($context);

        return $this->handleView($view);
    }

    /**
     * Adds a lead to a list.
     *
     * @param int $id     List ID
     *
     * @throws NotFoundHttpException
     */
    #[Route(
        path: '/api/segments/{id}/contact/{leadId}/add',
        name: 'mautic_api_segmentaddcontact',
        requirements: ['id' => '\d+', 'leadId' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function addLeadAction(int $id, int|string $leadId): Response
    {
        $entity = $this->model->getEntity($id);

        if (null === $entity) {
            return $this->notFound();
        }

        $contact = $this->checkLeadAccess($leadId, 'edit');
        if ($contact instanceof Response) {
            return $contact;
        }

        // Does the user have access to the list
        $lists = $this->model->getUserLists();
        if (!isset($lists[$id])) {
            return $this->accessDenied();
        }

        $this->leadModel->addToLists($leadId, $entity);

        $view = $this->view(['success' => 1], Response::HTTP_OK);

        return $this->handleView($view);
    }

    /**
     * Adds a leads to a list.
     *
     * @param int $id segement ID
     *
     * @throws NotFoundHttpException
     */
    #[Route(
        path: '/api/segments/{id}/contacts/add',
        name: 'mautic_api_segmentaddcontacts',
        requirements: ['id' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function addLeadsAction(Request $request, int $id): Response
    {
        $contactIds = $request->request->all()['ids'] ?? null;
        if (null === $contactIds) {
            return $this->returnError('mautic.core.error.badrequest', Response::HTTP_BAD_REQUEST);
        }

        $entity = $this->model->getEntity($id);

        if (null === $entity) {
            return $this->notFound();
        }

        // Does the user have access to the list
        $lists = $this->model->getUserLists();
        if (!isset($lists[$id])) {
            return $this->accessDenied();
        }

        $responseDetail = [];
        foreach ($contactIds as $contactId) {
            $contact = $this->checkLeadAccess($contactId, 'edit');
            if ($contact instanceof Response) {
                $responseDetail[$contactId] = ['success' => false];
            } else {
                $this->leadModel->addToLists($contact, $entity);
                $responseDetail[$contact->getId()] = ['success' => true];
            }
        }

        $view = $this->view(['success' => 1, 'details' => $responseDetail], Response::HTTP_OK);

        return $this->handleView($view);
    }

    /**
     * Removes given contact from a list.
     *
     * @param int $id     List ID
     *
     * @throws NotFoundHttpException
     */
    #[Route(
        path: '/api/segments/{id}/contact/{leadId}/remove',
        name: 'mautic_api_segmentremovecontact',
        requirements: ['id' => '\d+', 'leadId' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function removeLeadAction(int $id, int|string $leadId): Response
    {
        $entity = $this->model->getEntity($id);

        if (null === $entity) {
            return $this->notFound();
        }

        $contact = $this->checkLeadAccess($leadId, 'edit');
        if ($contact instanceof Response) {
            return $contact;
        }

        // Does the user have access to the list
        $lists = $this->model->getUserLists();
        if (!isset($lists[$id])) {
            return $this->accessDenied();
        }

        $this->leadModel->removeFromLists($leadId, $entity);

        $view = $this->view(['success' => 1], Response::HTTP_OK);

        return $this->handleView($view);
    }

    /**
     * Checks if user has permission to access retrieved entity.
     *
     * @param string $action view|create|edit|publish|delete
     */
    protected function checkEntityAccess(?object $entity, string $action = 'view'): bool
    {
        if ('create' === $action || 'edit' === $action || 'view' === $action) {
            return $this->security->isGranted(LeadPermissions::LISTS_VIEW_OWN);
        }
        if ('delete' === $action) {
            return $this->security->hasEntityAccess(
                true,
                LeadPermissions::LISTS_DELETE_OTHER,
                $entity->getCreatedBy()
            );
        }

        return parent::checkEntityAccess($entity, $action);
    }
}
