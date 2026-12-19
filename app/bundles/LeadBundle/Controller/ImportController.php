<?php

namespace Mautic\LeadBundle\Controller;

use Mautic\CoreBundle\Controller\AbstractStandardFormController;
use Mautic\CoreBundle\Helper\CsvHelper;
use Mautic\CoreBundle\Model\NotificationModel;
use Mautic\CoreBundle\Service\FlashBag;
use Mautic\LeadBundle\Entity\Import;
use Mautic\LeadBundle\Entity\ImportRepository;
use Mautic\LeadBundle\Event\ImportInitEvent;
use Mautic\LeadBundle\Event\ImportMappingEvent;
use Mautic\LeadBundle\Event\ImportValidateEvent;
use Mautic\LeadBundle\Form\Type\LeadImportFieldType;
use Mautic\LeadBundle\Form\Type\LeadImportType;
use Mautic\LeadBundle\Helper\Progress;
use Mautic\LeadBundle\Model\ImportModel;
use Mautic\UserBundle\Entity\User;
use Mautic\UserBundle\Entity\UserRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Form\Exception\LogicException;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Contracts\Service\Attribute\Required;

final class ImportController extends AbstractStandardFormController
{
    // Steps of the import
    public const int STEP_UPLOAD_CSV      = 1;

    public const int STEP_MATCH_FIELDS    = 2;

    public const int STEP_PROGRESS_BAR    = 3;

    public const int STEP_IMPORT_FROM_CSV = 4;

    private LoggerInterface $logger;

    private RequestStack $requestStack;

    private ImportModel $importModel;

    private ImportRepository $importRepository;

    #[Required]
    public function autowireImportController(
        LoggerInterface $logger,
        RequestStack $requestStack,
        ImportModel $importModel,
        ImportRepository $importRepository,
    ): void {
        $this->logger = $logger;
        $this->requestStack = $requestStack;
        $this->importModel = $importModel;
        $this->importRepository = $importRepository;
    }

    #[Route(
        path: '/s/{object}/import/{objectAction}/{objectId}',
        name: 'mautic_import_action',
        requirements: ['objectId' => '[a-zA-Z0-9_-]+'],
        defaults: ['objectId' => 0],
    )]
    public function executeAction(Request $request, $objectAction, $objectId = 0, $objectSubId = 0, $objectModel = ''): Response
    {
        return parent::executeAction($request, $objectAction, $objectId, $objectSubId, $objectModel);
    }

    #[Route(
        path: '/s/{object}/import/{page}',
        name: 'mautic_import_index',
        requirements: ['page' => '\d+'],
        defaults: ['page' => 0],
    )]
    public function indexAction(Request $request, int $page = 1): Response
    {
        $initEvent = $this->dispatchImportOnInit();
        $this->requestStack->getSession()->set('mautic.import.object', $initEvent->objectSingular);

        return $this->indexStandard($request, $page);
    }

    /**
     * Get items for index list.
     *
     * @param int     $start
     * @param int     $limit
     * @param mixed[] $filter
     * @param string  $orderBy
     * @param string  $orderByDir
     * @param mixed[] $args
     */
    protected function getIndexItems($start, $limit, $filter, $orderBy, $orderByDir, array $args = []): array
    {
        $object = $this->requestStack->getSession()->get('mautic.import.object');

        $filter['force'][] = [
            'column' => $this->importRepository->getTableAlias().'.object',
            'expr'   => 'eq',
            'value'  => $object,
        ];

        $items = $this->importModel->getEntities(
            array_merge(
                [
                    'start'      => $start,
                    'limit'      => $limit,
                    'filter'     => $filter,
                    'orderBy'    => $orderBy,
                    'orderByDir' => $orderByDir,
                ],
                $args
            )
        );

        $count = count($items);

        return [$count, $items];
    }

    /**
     * @param int $objectId
     */
    public function viewAction(Request $request, $objectId): Response
    {
        return $this->viewStandard($request, $objectId, 'import', 'lead');
    }

    /**
     * Cancel and unpublish the import during manual import.
     */
    public function cancelAction(Request $request, NotificationModel $notificationModel, UserRepository $userRepository): Response
    {
        $initEvent   = $this->dispatchImportOnInit();
        $object      = $initEvent->objectSingular;
        $fullPath    = $this->getFullCsvPath($object);
        $import      = $this->importModel->getEntity($this->requestStack->getSession()->get('mautic.'.$object.'.import.id'));

        if ($import && $import->getId()) {
            $import->setStatus($import::STOPPED)
                ->setIsPublished(false);
            $this->importModel->saveEntity($import);
        }

        $this->resetImport($object);

        $fileName         = basename($fullPath);
        $notificationUser = $this->getImportNotificationUser($import, $userRepository);
        $message          = $this->getImportCancellationMessage($fileName, $import, $notificationUser);
        $notificationModel->addNotification($message, 'warning', false, null, null, null, $notificationUser);

        $this->removeImportFile($fullPath);
        $this->logger->log(LogLevel::INFO, "Import for file {$fullPath} was canceled.");

        return $this->indexAction($request);
    }

    /**
     * Schedules manual import to background queue.
     */
    public function queueAction(Request $request): Response
    {
        $initEvent   = $this->dispatchImportOnInit();
        $object      = $initEvent->objectSingular;
        $fullPath    = $this->getFullCsvPath($object);
        $import      = $this->importModel->getEntity($this->requestStack->getSession()->get('mautic.'.$object.'.import.id'));

        if ($import && $import->getId()) {
            $import->setStatus($import::QUEUED);
            $this->importModel->saveEntity($import);
        }

        $this->resetImport($object);
        $this->logger->log(LogLevel::INFO, "Import for file {$fullPath} moved to be processed in the background.");

        return $this->indexAction($request);
    }

    public function newAction(Request $request, bool $ignorePost = false): Response
    {
        try {
            $initEvent = $this->dispatchImportOnInit();
        } catch (AccessDeniedException $accessDeniedException) {
            $this->throwAccessDenied();
        }

        if (!$initEvent->objectSupported) {
            return $this->notFound();
        }

        $object = $initEvent->objectSingular;

        $this->requestStack->getSession()->set('mautic.import.object', $object);

        // Move the file to cache and rename it
        $forceStop = $request->attributes->all()['cancel'] ?? $request->query->all()['cancel'] ?? $request->request->all()['cancel'] ?? false;
        $step      = ($forceStop) ? self::STEP_UPLOAD_CSV : $this->requestStack->getSession()->get('mautic.'.$object.'.import.step', self::STEP_UPLOAD_CSV);
        $fileName  = $this->getImportFileName($object);
        $importDir = $this->getImportDirName();
        $fullPath  = $this->getFullCsvPath($object);
        $fs        = new Filesystem();
        $complete  = false;

        if (!file_exists($fullPath) && self::STEP_UPLOAD_CSV !== $step) {
            // Force step one if the file doesn't exist
            $this->logger->log(LogLevel::WARNING, "File {$fullPath} does not exist anymore. Reseting import to step STEP_UPLOAD_CSV.");
            $this->addFlashMessage('mautic.import.file.missing', ['%file%' => $this->getImportFileName($object)], FlashBag::LEVEL_ERROR);
            $step = self::STEP_UPLOAD_CSV;
            $this->requestStack->getSession()->set('mautic.'.$object.'.import.step', self::STEP_UPLOAD_CSV);
        }

        $progress = new Progress()->bindArray($this->requestStack->getSession()->get('mautic.'.$object.'.import.progress', [0, 0]));
        $import   = $this->importModel->getEntity();
        $action   = $this->generateUrl('mautic_import_action', ['object' => $request->attributes->all()['object'] ?? $request->query->all()['object'] ?? $request->request->all()['object'] ?? null, 'objectAction' => 'new']);

        switch ($step) {
            case self::STEP_UPLOAD_CSV:
                if ($forceStop) {
                    $this->resetImport($object);
                    $this->removeImportFile($fullPath);
                    $this->logger->log(LogLevel::WARNING, "Import for file {$fullPath} was force-stopped.");
                }

                $form = $this->formFactory->create(LeadImportType::class, [], ['action' => $action]);
                break;
            case self::STEP_MATCH_FIELDS:
                $mappingEvent = $this->dispatcher->dispatch(
                    new ImportMappingEvent($request->attributes->all()['object'] ?? $request->query->all()['object'] ?? $request->request->all()['object'] ?? null)
                );

                try {
                    $form = $this->formFactory->create(
                        LeadImportFieldType::class,
                        [],
                        [
                            'object'           => $object,
                            'action'           => $action,
                            'all_fields'       => $mappingEvent->fields,
                            'import_fields'    => $this->requestStack->getSession()->get('mautic.'.$object.'.import.importfields', []),
                            'line_count_limit' => $this->getLineCountLimit(),
                        ]
                    );
                } catch (LogicException $accessDeniedException) {
                    $this->resetImport($object);
                    $this->removeImportFile($fullPath);
                    $this->logger->log(LogLevel::INFO, "Import for file {$fullPath} failed with: {$accessDeniedException->getMessage()}.");

                    return $this->newAction($request, true);
                }

                break;
            case self::STEP_PROGRESS_BAR:
                // Just show the progress form
                $this->requestStack->getSession()->set('mautic.'.$object.'.import.step', self::STEP_IMPORT_FROM_CSV);
                break;

            case self::STEP_IMPORT_FROM_CSV:
                ignore_user_abort(true);

                $inProgress = $this->requestStack->getSession()->get('mautic.'.$object.'.import.inprogress', false);
                $checks     = $this->requestStack->getSession()->get('mautic.'.$object.'.import.progresschecks', 1);
                if (!$inProgress || $checks > 5) {
                    $this->requestStack->getSession()->set('mautic.'.$object.'.import.inprogress', true);
                    $this->requestStack->getSession()->set('mautic.'.$object.'.import.progresschecks', 1);

                    $import = $this->importModel->getEntity($this->requestStack->getSession()->get('mautic.'.$object.'.import.id'));

                    if (!$import->getDateStarted()) {
                        $import->setDateStarted(new \DateTime());
                    }

                    $this->importModel->process($import, $progress);

                    // Clear in progress
                    if ($progress->isFinished()) {
                        $import->setStatus($import::IMPORTED)
                            ->setDateEnded(new \DateTime());
                        $this->resetImport($object);
                        $this->removeImportFile($fullPath);
                        $complete = true;
                    } else {
                        $complete = false;
                        $this->requestStack->getSession()->set('mautic.'.$object.'.import.inprogress', false);
                        $this->requestStack->getSession()->set('mautic.'.$object.'.import.progress', $progress->toArray());
                    }

                    $this->importModel->saveEntity($import);

                    break;
                }
                ++$checks;
                $this->requestStack->getSession()->set('mautic.'.$object.'.import.progresschecks', $checks);
        }

        // /Check for a submitted form and process it
        if (!$ignorePost && 'POST' === $request->getMethod()) {
            if (!isset($form) || $this->isFormCancelled($form)) {
                $this->resetImport($object);
                $this->removeImportFile($fullPath);
                $reason = isset($form) ? 'the form is empty' : 'the form was canceled';
                $this->logger->log(LogLevel::WARNING, "Import for file {$fullPath} was aborted because {$reason}.");

                return $this->newAction($request, true);
            }

            $valid = $this->isFormValid($form);
            switch ($step) {
                case self::STEP_UPLOAD_CSV:
                    if ($valid) {
                        if (file_exists($fullPath)) {
                            unlink($fullPath);
                        }

                        /** @var UploadedFile|null $fileData */
                        $fileData = $form['file']->getData();
                        if (!empty($fileData)) {
                            $errorMessage    = null;
                            $errorParameters = [];
                            try {
                                // Create the import dir recursively
                                $fs->mkdir($importDir);

                                $fileData->move($importDir, $fileName);

                                $file = new \SplFileObject($fullPath);

                                $config = $form->getData();
                                unset($config['file']);
                                unset($config['start']);

                                foreach ($config as $key => &$c) {
                                    $c = htmlspecialchars_decode($c);

                                    if ('batchlimit' == $key) {
                                        $c = (int) $c;
                                    }
                                }

                                $this->requestStack->getSession()->set('mautic.'.$object.'.import.config', $config);

                                // Get the headers for matching
                                // Parsed the way ImportModel::process() parses the rows; SplFileObject::fgetcsv() is deprecated since PHP 8.6
                                $headers = CsvHelper::strGetCsv((string) $file->current(), $config['delimiter'], $config['enclosure'], $config['escape']);

                                // Get the number of lines so we can track progress. Counted as line breaks, which is what
                                // seek(PHP_INT_MAX) and key() gave before PHP 8.6; since then they count one more line when
                                // the file does not end with a line break, and the import would never reach 100%
                                $file->rewind();
                                $linecount = 0;
                                while (!$file->eof()) {
                                    $linecount += substr_count((string) $file->fread(65536), "\n");
                                }

                                if ($headers !== [] && is_array($headers)) {
                                    $headers = CsvHelper::sanitizeHeaders($headers);

                                    $this->requestStack->getSession()->set('mautic.'.$object.'.import.headers', $headers);
                                    $this->requestStack->getSession()->set('mautic.'.$object.'.import.step', self::STEP_MATCH_FIELDS);
                                    $this->requestStack->getSession()->set('mautic.'.$object.'.import.importfields', CsvHelper::convertHeadersIntoFields($headers));
                                    $this->requestStack->getSession()->set('mautic.'.$object.'.import.progress', [0, $linecount]);
                                    $this->requestStack->getSession()->set('mautic.'.$object.'.import.original.file', $fileData->getClientOriginalName());

                                    return $this->newAction($request, true);
                                }
                            } catch (FileException $accessDeniedException) {
                                if (str_contains($accessDeniedException->getMessage(), 'upload_max_filesize')) {
                                    $errorMessage    = 'mautic.lead.import.filetoolarge';
                                    $errorParameters = [
                                        '%upload_max_filesize%' => ini_get('upload_max_filesize'),
                                    ];
                                } else {
                                    $errorMessage = 'mautic.lead.import.filenotreadable';
                                }
                            } catch (\Exception) {
                                $errorMessage = 'mautic.lead.import.filenotreadable';
                            } finally {
                                if (null !== $errorMessage) {
                                    $form->addError(
                                        new FormError(
                                            $this->translator->trans($errorMessage, $errorParameters, 'validators')
                                        )
                                    );
                                }
                            }
                        }
                    }
                    break;
                case self::STEP_MATCH_FIELDS:
                    $validateEvent = new ImportValidateEvent($request->attributes->all()['object'] ?? $request->query->all()['object'] ?? $request->request->all()['object'] ?? null, $form);

                    $this->dispatcher->dispatch($validateEvent);

                    if ($validateEvent->hasErrors()) {
                        break;
                    }

                    $matchedFields = $validateEvent->getMatchedFields();

                    if ([] === $matchedFields) {
                        $this->resetImport($object);
                        $this->removeImportFile($fullPath);
                        $this->logger->log(LogLevel::WARNING, "Import for file {$fullPath} was aborted as there were no matched files found.");

                        return $this->newAction($request, true);
                    }

                    /** @var Import $import */
                    $import = $this->importModel->getEntity();

                    $import->setMatchedFields($matchedFields)
                        ->setObject($object)
                        ->setDir($importDir)
                        ->setLineCount($this->getLineCount($object))
                        ->setFile($fileName)
                        ->setOriginalFile($this->requestStack->getSession()->get('mautic.'.$object.'.import.original.file'))
                        ->setDefault('owner', $validateEvent->getOwnerId())
                        ->setDefault('list', $validateEvent->getList())
                        ->setDefault('tags', $validateEvent->getTags())
                        ->setDefault('skip_if_exists', $validateEvent->getSkipIfExists())
                        ->setDefault('create_new', $validateEvent->getCreateNew())
                        ->setHeaders($this->requestStack->getSession()->get('mautic.'.$object.'.import.headers'))
                        ->setParserConfig($this->requestStack->getSession()->get('mautic.'.$object.'.import.config'));

                    $successMessage = 'mautic.lead.batch.import.created';
                    if (!$this->security->isGranted($this->getPermissionBase().':publish')) {
                        $import->setIsPublished(false);
                        $successMessage = 'mautic.lead.batch.import.created.unpublished';
                    }

                    // In case the user chose to import in browser
                    if ($this->importInBrowser($form, $object)) {
                        $import->setStatus($import::MANUAL);
                        $this->requestStack->getSession()->set('mautic.'.$object.'.import.step', self::STEP_PROGRESS_BAR);
                    }
                    $this->importModel->saveEntity($import);
                    $this->requestStack->getSession()->set('mautic.'.$object.'.import.id', $import->getId());
                    // In case the user decided to queue the import
                    if ($this->importInCli($form, $object)) {
                        $this->addFlashMessage($successMessage);
                        $this->resetImport($object);

                        return $this->indexAction($request);
                    }

                    return $this->newAction($request, true);
                default:
                    // Done or something wrong

                    $this->resetImport($object);
                    $this->removeImportFile($fullPath);
                    $this->logger->log(LogLevel::ERROR, "Import for file {$fullPath} was aborted for unknown step of '{$step}'");

                    break;
            }
        }

        if (self::STEP_UPLOAD_CSV === $step || self::STEP_MATCH_FIELDS === $step) {
            $contentTemplate = '@MauticLead/Import/new.html.twig';
            $viewParameters  = [
                'form'       => $form->createView(),
                'objectName' => $initEvent->objectName,
            ];
        } else {
            $contentTemplate = '@MauticLead/Import/progress.html.twig';
            $viewParameters  = [
                'progress'         => $progress,
                'import'           => $import,
                'complete'         => $complete,
                'failedRows'       => $this->importModel->getFailedRows($import->getId(), $import->getObject()),
                'objectName'       => $initEvent->objectName,
                'indexRoute'       => $initEvent->indexRoute,
                'indexRouteParams' => $initEvent->indexRouteParams,
            ];
        }

        if (!$complete && $request->query->has('importbatch')) {
            // Ajax request to batch process so just return ajax response unless complete

            $response = new JsonResponse(['success' => 1, 'ignore_wdt' => 1]);
        } else {
            $viewParameters['step'] = $step;

            $response = $this->delegateView(
                [
                    'viewParameters'  => $viewParameters,
                    'contentTemplate' => $contentTemplate,
                    'passthroughVars' => [
                        'activeLink'    => $initEvent->activeLink,
                        'mauticContent' => 'leadImport',
                        'route'         => $this->generateUrl(
                            'mautic_import_action',
                            [
                                'object'       => $initEvent->routeObjectName,
                                'objectAction' => 'new',
                            ]
                        ),
                        'step'     => $step,
                        'progress' => $progress,
                    ],
                ]
            );
        }
        // For uploading file Keep-Alive should not be used.
        $response->headers->set('Connection', 'close');

        return $response;
    }

    /**
     * Returns line count from the session.
     *
     * @param string $object
     *
     * @return int
     */
    protected function getLineCount($object)
    {
        $progress = $this->requestStack->getSession()->get('mautic.'.$object.'.import.progress', [0, 0]);

        return $progress[1] ?? 0;
    }

    /**
     * Decide whether the import will be processed in client's browser.
     *
     * @param FormInterface<mixed> $form
     * @param string               $object
     */
    protected function importInBrowser(FormInterface $form, $object): bool
    {
        $browserImportLimit = $this->getLineCountLimit();

        if ($browserImportLimit && $this->getLineCount($object) < $browserImportLimit) {
            return true;
        }

        return !$browserImportLimit && $this->getFormButton($form, ['buttons', 'save'])->isClicked();
    }

    protected function getLineCountLimit(): ?int
    {
        return $this->coreParametersHelper->get('background_import_if_more_rows_than', 0);
    }

    /**
     * Decide whether the import will be queued to be processed by the CLI command in the background.
     *
     * @param FormInterface<mixed> $form
     * @param string               $object
     */
    protected function importInCli(FormInterface $form, $object): bool
    {
        $browserImportLimit = $this->getLineCountLimit();

        if ($browserImportLimit && $this->getLineCount($object) >= $browserImportLimit) {
            return true;
        }

        return !$browserImportLimit && $this->getFormButton($form, ['buttons', 'apply'])->isClicked();
    }

    /**
     * Generates import directory path.
     */
    protected function getImportDirName(): string
    {
        return $this->importModel->getImportDir();
    }

    /**
     * Generates unique import directory name inside the cache dir if not stored in the session.
     * If it exists in the session, returns that one.
     *
     * @param string $object
     *
     * @return string
     */
    protected function getImportFileName($object)
    {
        // Return the dir path from session if exists
        if ($fileName = $this->requestStack->getSession()->get('mautic.'.$object.'.import.file')) {
            return $fileName;
        }

        $fileName = $this->importModel->getUniqueFileName();

        // Set the dir path to session
        $this->requestStack->getSession()->set('mautic.'.$object.'.import.file', $fileName);

        return $fileName;
    }

    /**
     * Return full absolute path to the CSV file.
     *
     * @param string $object
     */
    protected function getFullCsvPath($object): string
    {
        return $this->getImportDirName().'/'.$this->getImportFileName($object);
    }

    private function resetImport(string $object): void
    {
        $this->requestStack->getSession()->set('mautic.'.$object.'.import.headers', []);
        $this->requestStack->getSession()->set('mautic.'.$object.'.import.file', null);
        $this->requestStack->getSession()->set('mautic.'.$object.'.import.step', self::STEP_UPLOAD_CSV);
        $this->requestStack->getSession()->set('mautic.'.$object.'.import.progress', [0, 0]);
        $this->requestStack->getSession()->set('mautic.'.$object.'.import.inprogress', false);
        $this->requestStack->getSession()->set('mautic.'.$object.'.import.importfields', []);
        $this->requestStack->getSession()->set('mautic.'.$object.'.import.original.file', null);
        $this->requestStack->getSession()->set('mautic.'.$object.'.import.id', null);
    }

    private function removeImportFile(string $filepath): void
    {
        if (file_exists($filepath) && is_readable($filepath)) {
            unlink($filepath);

            $this->logger->log(LogLevel::WARNING, "File {$filepath} was removed.");
        }
    }

    private function getImportNotificationUser(?Import $import, UserRepository $userRepository): ?User
    {
        if (!$import || !$import->getCreatedBy()) {
            return null;
        }

        $user = $userRepository->find($import->getCreatedBy());

        return $user instanceof User ? $user : null;
    }

    private function getImportCancellationMessage(string $fileName, ?Import $import, ?User $notificationUser): string
    {
        if (!$import || !$import->getId()) {
            return $this->translator->trans('mautic.lead.import.canceled', ['%file%' => $fileName]);
        }

        if ($notificationUser && $this->user && $notificationUser->getId() !== $this->user->getId()) {
            return $this->translator->trans('mautic.lead.import.canceled.with_id_and_user', [
                '%file%' => $fileName,
                '%id%'   => $import->getId(),
                '%user%' => $this->user->getName(),
            ]);
        }

        return $this->translator->trans('mautic.lead.import.canceled.with_id', ['%file%' => $fileName, '%id%' => $import->getId()]);
    }

    /**
     * @return mixed[]
     */
    protected function getViewArguments(array $args, string $action): array
    {
        if ('view' === $action) {
            /** @var Import $entity */
            $entity = $args['entity'];
            $args['viewParameters'] = array_merge(
                $args['viewParameters'],
                [
                    'failedRows'        => $this->importModel->getFailedRows($entity->getId(), $entity->getObject()),
                    'importedRowsChart' => $entity->getDateStarted() ? $this->importModel->getImportedRowsLineChartData(
                        'i',
                        $entity->getDateStarted(),
                        $entity->getDateEnded() ?: $entity->getDateModified(),
                        null,
                        [
                            'object_id' => $entity->getId(),
                        ]
                    ) : [],
                ]
            );
        }

        return $args;
    }

    /**
     * Support non-index pages such as modal forms.
     */
    protected function generateUrl(string $route, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string
    {
        if (!isset($parameters['object'])) {
            $request              = $this->getCurrentRequest();
            $parameters['object'] = $request->attributes->all()['object'] ?? $request->query->all()['object'] ?? $request->request->all()['object'] ?? 'contacts';
        }

        return parent::generateUrl($route, $parameters, $referenceType);
    }

    protected function getModelName(): string
    {
        return 'lead.import';
    }

    protected function getSessionBase($objectId = null): string
    {
        $initEvent = $this->dispatchImportOnInit();
        $object    = $initEvent->objectSingular;

        return $object.'.import'.(($objectId) ? '.'.$objectId : '');
    }

    protected function getPermissionBase(): string
    {
        return $this->importModel->getPermissionBase();
    }

    protected function getRouteBase(): string
    {
        return 'import';
    }

    protected function getTemplateBase(): string
    {
        return '@MauticLead/Import';
    }

    /**
     * Provide the name of the column which is used for default ordering.
     */
    protected function getDefaultOrderColumn(): string
    {
        return 'dateAdded';
    }

    /**
     * Provide the direction for default ordering.
     */
    protected function getDefaultOrderDirection(): string
    {
        return 'DESC';
    }

    private function dispatchImportOnInit(): ImportInitEvent
    {
        $request = $this->getCurrentRequest();
        $event   = new ImportInitEvent($request->attributes->all()['object'] ?? $request->query->all()['object'] ?? $request->request->all()['object'] ?? null);

        $this->dispatcher->dispatch($event);

        return $event;
    }
}
