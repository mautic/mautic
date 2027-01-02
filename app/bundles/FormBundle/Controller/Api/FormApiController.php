<?php

namespace Mautic\FormBundle\Controller\Api;

use Doctrine\Persistence\ManagerRegistry;
use Mautic\ApiBundle\Controller\CommonApiController;
use Mautic\ApiBundle\Helper\EntityResultHelper;
use Mautic\CoreBundle\Entity\CommonEntity;
use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Helper\AppVersion;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\FormBundle\Entity\Action;
use Mautic\FormBundle\Entity\Field;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\FormRepository;
use Mautic\FormBundle\Model\ActionModel;
use Mautic\FormBundle\Model\FieldModel;
use Mautic\FormBundle\Model\FormModel;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;

/**
 * @extends CommonApiController<Form>
 */
final class FormApiController extends CommonApiController
{
    /**
     * @var FormModel|null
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
        private readonly FormModel $formModel,
        private readonly FieldModel $fieldModel,
        private readonly ActionModel $actionModel,
        private readonly FormRepository $formRepository,
    ) {
        $this->model            = $formModel;
        $this->entityClass      = Form::class;
        $this->entityNameOne    = 'form';
        $this->entityNameMulti  = 'forms';
        $this->serializerGroups = ['formDetails', 'categoryList', 'publishDetails'];

        $this->dataInputMasks  = [
            'text'    => 'html',
            'message' => 'html',
        ];

        parent::__construct($security, $translator, $entityResultHelper, $router, $formFactory, $appVersion, $requestStack, $doctrine, $modelFactory, $dispatcher, $coreParametersHelper);
    }

    /**
     * Delete fields from a form.
     */
    public function deleteFieldsAction(Request $request, $formId): Response
    {
        if (!$this->security->isGranted(['form:forms:editown', 'form:forms:editother'], 'MATCH_ONE')) {
            return $this->accessDenied();
        }

        $entity = $this->model->getEntity($formId);

        if (null === $entity) {
            return $this->notFound();
        }

        $fieldsToDelete = $request->query->all()['fields'] ?? $request->request->all()['fields'] ?? [];

        if (!is_array($fieldsToDelete)) {
            return $this->badRequest('The fields attribute must be array.');
        }

        $this->model->deleteFields($entity, $fieldsToDelete);

        $view = $this->view([$this->entityNameOne => $entity]);

        return $this->handleView($view);
    }

    /**
     * Delete fields from a form.
     */
    public function deleteActionsAction(Request $request, $formId): Response
    {
        if (!$this->security->isGranted(['form:forms:editown', 'form:forms:editother'], 'MATCH_ONE')) {
            return $this->accessDenied();
        }

        $entity = $this->model->getEntity($formId);

        if (null === $entity) {
            return $this->notFound();
        }

        $actionsToDelete = $request->query->all()['actions'] ?? $request->request->all()['actions'] ?? [];

        if (!is_array($actionsToDelete)) {
            return $this->badRequest('The actions attribute must be array.');
        }

        $this->model->deleteActions($entity, $actionsToDelete);

        $view = $this->view([$this->entityNameOne => $entity]);

        return $this->handleView($view);
    }

    /**
     * @param Form                 $entity
     * @param FormInterface<mixed> $form
     * @param array<mixed>         $parameters
     * @param string               $action
     */
    protected function preSaveEntity(&$entity, $form, $parameters, $action = 'edit')
    {
        $method = $this->getCurrentRequest()->getMethod();
        $isNew  = false;
        $alias  = $entity->getAlias();

        if (empty($alias)) {
            // Set clean alias to prevent SQL errors
            $alias = $this->model->cleanAlias($entity->getName(), '', 10);
            $entity->setAlias($alias);
        }

        // Set timestamps
        $this->model->setTimestamps($entity, true, false);

        $customFields = [];
        if (!empty($parameters['fields']) && is_array($parameters['fields'])) {
            $customFields = $this->formModel->getCustomComponents()['fields'];

            // Validate explicit field types before a new form is saved to obtain its ID.
            foreach ($parameters['fields'] as $fieldParams) {
                if (!empty($fieldParams['id']) || !array_key_exists('type', $fieldParams)) {
                    continue;
                }

                if ($error = $this->getUnregisteredFieldTypeError($fieldParams['type'], $customFields)) {
                    return $error;
                }
            }
        }

        if (!$entity->getId()) {
            $isNew = true;

            // Save the form first to get the form ID.
            // Using the repository function to not trigger the listeners twice.
            $this->formRepository->saveEntity($entity);
        }

        $formId             = $entity->getId();
        $requestFieldIds    = [];
        $requestActionIds   = [];
        $requestUsedAliases = [];
        $currentFields      = $entity->getFields();
        $currentActions     = $entity->getActions();

        // Add fields from the request
        if (!empty($parameters['fields']) && is_array($parameters['fields'])) {
            $aliases = $entity->getFieldAliases();

            foreach ($parameters['fields'] as &$fieldParams) {
                if (empty($fieldParams['id'])) {
                    // Create an unique ID if not set - the following code requires one
                    $fieldParams['id'] = 'new'.hash('sha1', uniqid(mt_rand()));
                    $fieldEntity       = $this->fieldModel->getEntity();
                } else {
                    $fieldEntity       = $this->fieldModel->getEntity($fieldParams['id']);
                    $requestFieldIds[] = $fieldParams['id'];
                }

                if (null === $fieldEntity) {
                    $msg = $this->translator->trans(
                        'mautic.core.error.entity.not.found',
                        [
                            '%entity%' => $this->translator->trans('mautic.form.field'),
                            '%id%'     => $fieldParams['id'],
                        ],
                        'flashes'
                    );

                    return $this->returnError($msg, Response::HTTP_NOT_FOUND);
                }

                $fieldEntityArray                 = $fieldEntity->convertToArray();
                $fieldEntityArray['formId']       = $formId;
                $fieldEntityArray['mappedObject'] = $fieldParams['mappedObject'] ?? null;

                if (!empty($fieldParams['alias'])) {
                    $fieldParams['alias'] = $this->fieldModel->cleanAlias($fieldParams['alias'], 'f_', 25);

                    if (!in_array($fieldParams['alias'], $aliases)) {
                        $fieldEntityArray['alias'] = $fieldParams['alias'];
                    }
                }

                if (empty($fieldEntityArray['alias'])) {
                    $fieldEntityArray['alias'] = $fieldParams['alias'] = $this->fieldModel->generateAlias($fieldEntityArray['label'] ?? '', $aliases);
                }

                // Check that the alias is not already in use by another field
                if (in_array($fieldEntityArray['alias'], $requestUsedAliases)) {
                    $msg = $this->translator->trans('mautic.form.field.alias.unique', ['%alias%' => $fieldEntityArray['alias']], 'validators');

                    return $this->returnError($msg, Response::HTTP_BAD_REQUEST);
                }
                $requestUsedAliases[] = $fieldEntityArray['alias'];

                // Resolve custom field metadata on the server instead of trusting API input.
                unset($fieldParams['isCustom'], $fieldParams['customParameters']);

                $fieldType        = $fieldParams['type'] ?? $fieldEntityArray['type'] ?? null;
                $customParameters = is_string($fieldType) ? ($customFields[$fieldType] ?? false) : false;

                if ($error = $this->getUnregisteredFieldTypeError($fieldType, $customFields)) {
                    return $error;
                }

                if (false !== $customParameters) {
                    $fieldParams['isCustom']              = true;
                    $fieldParams['customParameters']      = $customParameters;
                    $fieldEntityArray['isCustom']         = true;
                    $fieldEntityArray['customParameters'] = $customParameters;
                } else {
                    $fieldParams['isCustom']              = false;
                    $fieldParams['customParameters']      = [];
                    $fieldEntityArray['isCustom']         = false;
                    $fieldEntityArray['customParameters'] = [];
                }

                $fieldForm = $this->createFieldEntityForm($fieldEntityArray, $customParameters);
                $fieldForm->submit($fieldParams, 'PATCH' !== $method);

                if (!$fieldForm->isValid()) {
                    $formErrors = $this->getFormErrorMessages($fieldForm);
                    $msg        = $this->getFormErrorMessage($formErrors);

                    return $this->returnError($msg, Response::HTTP_BAD_REQUEST);
                }
            }

            $this->model->setFields($entity, $parameters['fields']);
        }

        // Remove fields which weren't in the PUT request
        if (!$isNew && 'PUT' === $method) {
            $fieldsToDelete = [];

            foreach ($currentFields as $currentField) {
                if (!in_array($currentField->getId(), $requestFieldIds)) {
                    $fieldsToDelete[] = $currentField->getId();
                }
            }

            if ([] !== $fieldsToDelete) {
                $this->model->deleteFields($entity, $fieldsToDelete);
            }
        }

        // Add actions from the request
        if (!empty($parameters['actions']) && is_array($parameters['actions'])) {
            $actions = [];
            foreach ($parameters['actions'] as &$actionParams) {
                if (empty($actionParams['id'])) {
                    $actionParams['id'] = 'new'.hash('sha1', uniqid(mt_rand()));
                    $actionEntity       = $this->actionModel->getEntity();
                } else {
                    $actionEntity       = $this->actionModel->getEntity($actionParams['id']);
                    $requestActionIds[] = $actionParams['id'];
                }

                if ('PATCH' === $method) {
                    $actionParams += ['type' => $actionEntity?->getType()];
                }

                if ($error = $this->getActionError($actionEntity, $actionParams)) {
                    return $error;
                }

                $actionEntity->setForm($entity);

                $actionForm = $this->createActionEntityForm($actionEntity, $actionParams);
                $actionForm->submit($actionParams, 'PATCH' !== $method);

                if (!$actionForm->isValid()) {
                    $formErrors = $this->getFormErrorMessages($actionForm);
                    $msg        = $this->getFormErrorMessage($formErrors);

                    return $this->returnError($msg, Response::HTTP_BAD_REQUEST);
                }
                $actions[] = $actionForm->getNormData();
            }

            // Save the form first and new actions so that new fields are available to actions.
            // Using the repository function to not trigger the listeners twice.
            $this->formRepository->saveEntity($entity);
            $this->model->setActions($entity, $actions);
        }

        // Remove actions which weren't in the PUT request
        if (!$isNew && 'PUT' === $method) {
            $actionsToDelete = [];

            foreach ($currentActions as $currentAction) {
                if (!in_array($currentAction->getId(), $requestActionIds)) {
                    $actionsToDelete[] = $currentAction->getId();
                }
            }

            if ([] !== $actionsToDelete) {
                $this->model->deleteActions($entity, $actionsToDelete);
            }
        }
    }

    /**
     * Creates the form instance.
     *
     * @return FormInterface<mixed>
     */
    protected function createActionEntityForm(Action $entity, array $action): FormInterface
    {
        $components = $this->formModel->getCustomComponents();
        $type       = $action['type'] ?? $entity->getType();

        return $this->actionModel->createForm(
            $entity,
            $this->formFactory,
            null,
            [
                'csrf_protection'    => false,
                'allow_extra_fields' => true,
                'settings'           => $components['actions'][$type],
            ]
        );
    }

    /**
     * Creates the form instance.
     *
     * @return FormInterface<mixed>
     */
    protected function createFieldEntityForm(array $entity, array|false $customParameters = false): FormInterface
    {
        return $this->fieldModel->createForm(
            $entity,
            $this->formFactory,
            null,
            [
                'csrf_protection'    => false,
                'allow_extra_fields' => true,
                'customParameters'   => $customParameters,
            ]
        );
    }

    /**
     * @param array<string, array<string, mixed>> $customFields
     *
     * @return array<string, array<mixed>|int|string|null>|Response|null
     */
    private function getUnregisteredFieldTypeError(mixed $fieldType, array $customFields): array|Response|null
    {
        if (is_string($fieldType)
            && (isset($customFields[$fieldType]) || $this->formModel->isFieldTypeRegistered($fieldType))
        ) {
            return null;
        }

        $type = is_string($fieldType) ? $fieldType : get_debug_type($fieldType);
        $msg  = $this->translator->trans(
            'mautic.form.field.type.not_registered',
            ['%type%' => $type],
            'validators',
        );

        return $this->returnError($msg, Response::HTTP_BAD_REQUEST);
    }

    /**
     * Returns an error for an action that does not exist or has no type.
     *
     * @param array<string, mixed> $actionParams
     *
     * @return array<string, array<mixed>|int|string|null>|Response|null
     */
    private function getActionError(?Action $actionEntity, array $actionParams): array|Response|null
    {
        if (!$actionEntity instanceof Action) {
            $msg = $this->translator->trans(
                'mautic.core.error.entity.not.found',
                [
                    '%entity%' => $this->translator->trans('mautic.form.action'),
                    '%id%'     => $actionParams['id'],
                ],
                'flashes'
            );

            return $this->returnError($msg, Response::HTTP_NOT_FOUND);
        }

        $type = $actionParams['type'] ?? null;
        if (!is_scalar($type) || '' === (string) $type) {
            $msg = $this->getFormErrorMessage(['type' => $this->translator->trans('mautic.core.value.required', [], 'validators')]);

            return $this->returnError($msg, Response::HTTP_BAD_REQUEST);
        }

        return null;
    }

    /**
     * @param CommonEntity $entity
     * @param array<mixed> $parameters
     *
     * @return mixed
     */
    protected function processForm(Request $request, $entity, $parameters = null, $method = 'PUT')
    {
        if (!isset($parameters['postAction'])) {
            $parameters['postAction'] = 'return';
        }

        return parent::processForm($request, $entity, $parameters, $method);
    }

    public function newEntityAction(Request $request): Response
    {
        $parameters = $request->request->all();

        if (!isset($parameters['postAction'])) {
            $request->request->add(['postAction' => 'return']);
        }

        return parent::newEntityAction($request);
    }
}
