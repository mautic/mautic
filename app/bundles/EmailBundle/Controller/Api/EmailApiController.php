<?php

namespace Mautic\EmailBundle\Controller\Api;

use Doctrine\ORM\EntityNotFoundException;
use Doctrine\Persistence\ManagerRegistry;
use Mautic\ApiBundle\Controller\CommonApiController;
use Mautic\ApiBundle\Helper\EntityResultHelper;
use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Helper\AppVersion;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\CoreBundle\Helper\RandomHelper\RandomHelperInterface;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\EmailBundle\Entity\Email;
use Mautic\EmailBundle\Model\EmailModel;
use Mautic\EmailBundle\MonitoredEmail\Processor\Reply;
use Mautic\LeadBundle\Controller\LeadAccessTrait;
use Mautic\LeadBundle\Entity\Lead;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\RouterInterface;

/**
 * @extends CommonApiController<Email>
 */
final class EmailApiController extends CommonApiController
{
    use LeadAccessTrait;

    /**
     * @var EmailModel|null
     */
    protected $model;

    /**
     * @var array<string, mixed>
     */
    protected array $extraGetEntitiesArguments = ['ignoreListJoin' => true];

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
        EmailModel $emailModel,
    ) {
        $this->model            = $emailModel;
        $this->entityClass      = Email::class;
        $this->entityNameOne    = 'email';
        $this->entityNameMulti  = 'emails';
        $this->serializerGroups = [
            'emailDetails',
            'categoryList',
            'publishDetails',
            'assetList',
            'formList',
            'leadListList',
        ];
        $this->dataInputMasks   = [
            'customHtml'     => 'html',
            'dynamicContent' => [
                'content' => 'html',
                'filters' => [
                    'content' => 'html',
                ],
            ],
        ];

        parent::__construct($security, $translator, $entityResultHelper, $router, $formFactory, $appVersion, $requestStack, $doctrine, $modelFactory, $dispatcher, $coreParametersHelper);
    }

    /**
     * Obtains a list of emails.
     */
    public function getEntitiesAction(Request $request, UserHelper $userHelper): Response
    {
        // get parent level only
        $this->listFilters[] = [
            'column' => 'e.variantParent',
            'expr'   => 'isNull',
        ];

        return parent::getEntitiesAction($request, $userHelper);
    }

    protected function checkEntityAccess(?object $entity, string $action = 'view'): bool|Response
    {
        if ($entity instanceof Email && $entity->isArchived() && in_array($action, ['edit', 'delete'], true)) {
            return false;
        }

        return parent::checkEntityAccess($entity, $action);
    }

    /**
     * Sends the email to it's assigned lists.
     *
     * @param int $id Email ID
     *
     * @throws NotFoundHttpException
     */
    #[Route(
        path: '/api/emails/{id}/send',
        name: 'mautic_api_sendemail',
        requirements: ['id' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function sendAction(Request $request, int $id): Response
    {
        $entity = $this->model->getEntity($id);

        if (null === $entity || !$entity->isPublished()) {
            return $this->notFound();
        }

        if (!$this->checkEntityAccess($entity)) {
            return $this->accessDenied();
        }

        $lists = $request->request->all()['lists'] ?? [];
        $limit = $request->request->get('limit');
        $limit = is_numeric($limit) ? (int) $limit : null;
        $batch = $request->request->get('batch');
        $batch = is_numeric($batch) ? (int) $batch : null;

        [$count, $failed] = $this->model->sendEmailToLists($entity, $lists, $limit, $batch);

        $view = $this->view(
            [
                'success'          => 1,
                'sentCount'        => $count,
                'failedRecipients' => $failed,
            ],
            Response::HTTP_OK
        );

        return $this->handleView($view);
    }

    /**
     * Sends the email to a specific lead.
     *
     * @param int $id     Email ID
     *
     * @throws NotFoundHttpException
     */
    #[Route(
        path: '/api/emails/{id}/contact/{leadId}/send',
        name: 'mautic_api_sendcontactemail',
        requirements: ['id' => '\d+', 'leadId' => '\d+'],
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function sendLeadAction(Request $request, int $id, int|string $leadId): Response
    {
        $entity = $this->model->getEntity($id);

        if (!$entity) {
            return $this->notFound();
        }

        if ($entity->isArchived()) {
            return $this->accessDenied();
        }

        if (!$this->checkEntityAccess($entity)) {
            return $this->accessDenied();
        }

        /** @var Lead $lead */
        $lead = $this->checkLeadAccess($leadId, 'edit');
        if ($lead instanceof Response) {
            return $lead;
        }

        $post       = $request->request->all();
        $tokens     = (!empty($post['tokens'])) ? $post['tokens'] : [];
        $assetsIds  = (!empty($post['assetAttachments'])) ? $post['assetAttachments'] : [];
        $response   = ['success' => false];

        $cleanTokens = [];

        foreach ($tokens as $token => $value) {
            $value = InputHelper::html($value);
            if (!preg_match('/^{.*?}$/', $token)) {
                $token = '{'.$token.'}';
            }

            $cleanTokens[$token] = $value;
        }

        $leadFields = array_merge(['id' => $leadId], $lead->getProfileFields());
        // Set owner_id to support the "Owner is mailer" feature
        if ($lead->getOwner()) {
            $leadFields['owner_id'] = $lead->getOwner()->getId();
        }

        $result = $this->model->sendEmail(
            $entity,
            $leadFields,
            [
                'source'            => ['api', 0],
                'tokens'            => $cleanTokens,
                'assetAttachments'  => $assetsIds,
                'return_errors'     => true,
                'ignoreDNC'         => $entity->getSendToDnc(),
            ]
        );

        if (is_bool($result)) {
            $response['success'] = $result;
        } else {
            $response['failed'] = $result;
        }

        $view = $this->view($response, Response::HTTP_OK);

        return $this->handleView($view);
    }

    /**
     * @param string $trackingHash
     */
    #[Route(
        path: '/api/emails/reply/{trackingHash}',
        name: 'mautic_api_reply',
        defaults: ['_format' => 'json'],
        methods: ['POST']
    )]
    public function replyAction(Reply $replyService, RandomHelperInterface $randomHelper, $trackingHash): Response
    {
        try {
            $replyService->createReplyByHash($trackingHash, "api-{$randomHelper->generate()}");
        } catch (EntityNotFoundException $entityNotFoundException) {
            return $this->notFound($entityNotFoundException->getMessage());
        }

        return $this->handleView(
            $this->view(['success' => true], Response::HTTP_CREATED)
        );
    }

    protected function prepareParametersFromRequest(FormInterface $form, array &$params, ?object $entity = null, array $masks = [], array $fields = []): void
    {
        if (isset($params['publicPreview']) && $entity instanceof Email) {
            $entity->setPublicPreview(InputHelper::boolean($params['publicPreview']) ?? false);
            unset($params['publicPreview']);
        }
        parent::prepareParametersFromRequest($form, $params, $entity, $masks, $fields);
    }

    /**
     * Processes API Form.
     *
     * @param Email        $entity
     * @param mixed[]|null $parameters
     *
     * @return mixed
     */
    protected function processForm(Request $request, object $entity, ?array $parameters = null, string $method = 'PUT')
    {
        if (array_key_exists('sendToDnc', $parameters)
            && !$this->security->isGranted('email:emails:sendtodnc')) {
            // do not save user defined value for sendToDnc if user do not have permission
            unset($parameters['sendToDnc']);
        }

        if (Request::METHOD_PUT === $method) {
            // use default values, in case of PUT method it does not use default value if entity is already exist and tried to call setter method with null value.
            if (!array_key_exists('sendToDnc', $parameters)) {
                $parameters['sendToDnc'] = false;
            }

            if (!array_key_exists('trackingEnabled', $parameters)) {
                // A PUT that leaves the option out keeps the email's choice, so an update can't turn tracking back on by accident
                $parameters['trackingEnabled'] = $entity->getId() ? $entity->getTrackingEnabled() : true;
            }
        }

        if (Request::METHOD_PATCH === $method && !array_key_exists('dynamicContent', $parameters)) {
            // EmailType replaces a missing dynamicContent with the default one, so a partial update must send the current one.
            $parameters['dynamicContent'] = $entity->getDynamicContent();
        }

        return parent::processForm($request, $entity, $parameters, $method);
    }
}
