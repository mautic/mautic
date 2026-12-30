<?php

namespace Mautic\ReportBundle\Model;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Connections\PrimaryReadReplicaConnection;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\ChannelBundle\Helper\ChannelListHelper;
use Mautic\CoreBundle\Doctrine\Query\QueryBuilder;
use Mautic\CoreBundle\Helper\Chart\ChartQuery;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\FormModel;
use Mautic\CoreBundle\Model\GlobalSearchInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\ReportBundle\Builder\MauticReportBuilder;
use Mautic\ReportBundle\Crate\ReportDataResult;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Entity\ReportRepository;
use Mautic\ReportBundle\Event\ReportBuilderEvent;
use Mautic\ReportBundle\Event\ReportDataEvent;
use Mautic\ReportBundle\Event\ReportGraphEvent;
use Mautic\ReportBundle\Event\ReportQueryEvent;
use Mautic\ReportBundle\Generator\ReportGenerator;
use Mautic\ReportBundle\Helper\ReportHelper;
use Mautic\ReportBundle\Helper\SortExpressionHelper;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Exception\SessionNotFoundException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * @extends FormModel<Report>
 */
final class ReportModel extends FormModel implements GlobalSearchInterface
{
    public static function getName(): string
    {
        return 'report.report';
    }

    public const string CHANNEL_FEATURE = 'reporting';

    /**
     * @var array
     */
    private $reportBuilderData;

    /**
     * @var mixed
     */
    private $defaultPageLimit;

    public function __construct(
        CoreParametersHelper $coreParametersHelper,
        private readonly Environment $twig,
        private readonly ChannelListHelper $channelListHelper,
        private readonly FieldModel $fieldModel,
        private readonly ReportHelper $reportHelper,
        private readonly CsvExporter $csvExporter,
        private readonly ExcelExporter $excelExporter,
        EntityManagerInterface $em,
        CorePermissions $security,
        EventDispatcherInterface $dispatcher,
        UrlGeneratorInterface $router,
        Translator $translator,
        UserHelper $userHelper,
        LoggerInterface $mauticLogger,
        private readonly RequestStack $requestStack,
        private readonly ReportRepository $reportRepository,
    ) {
        $this->defaultPageLimit  = $coreParametersHelper->get('default_pagelimit');

        parent::__construct($em, $security, $dispatcher, $router, $translator, $userHelper, $mauticLogger, $coreParametersHelper);
    }

    public function getRepository(): ReportRepository
    {
        return $this->reportRepository;
    }

    public function getPermissionBase(): string
    {
        return 'report:reports';
    }

    private function getSession(): SessionInterface
    {
        try {
            return $this->requestStack->getSession();
        } catch (SessionNotFoundException) {
            return new Session(); // in case of CLI
        }
    }

    /**
     * @param Report|array<string, mixed> $entity
     *
     * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
     */
    public function createForm(object|array $entity, $action = null, array $options = []): FormInterface
    {
        if (!$entity instanceof Report) {
            throw new MethodNotAllowedHttpException(['Report']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        $options = array_merge($options, [
            'table_list' => $this->getTableData('all', $entity->getSource()),
            'attr'       => [
                'readonly' => false,
            ],
        ]);

        // Fire the REPORT_ON_BUILD event off to get the table/column data

        $reportGenerator = new ReportGenerator($this->dispatcher, $this->em->getConnection(), $entity, $this->channelListHelper, $this->formFactory);

        return $reportGenerator->getForm($entity, $options);
    }

    public function getEntity($id = null): ?Report
    {
        if (null === $id) {
            return new Report();
        }

        return parent::getEntity($id);
    }

    /**
     * Build the table and graph data.
     *
     * @return mixed
     */
    public function buildAvailableReports(string $context, ?string $reportSource = null)
    {
        if (empty($this->reportBuilderData[$context])) {
            // Check to see if all has been obtained
            if (isset($this->reportBuilderData['all'])) {
                $this->reportBuilderData[$context]['tables'] = $this->reportBuilderData['all']['tables'][$context] ?? [];
                $this->reportBuilderData[$context]['graphs'] = $this->reportBuilderData['all']['graphs'][$context] ?? [];
            } else {
                // build them
                $eventContext = ('all' === $context) ? '' : $context;

                $event = new ReportBuilderEvent($this->translator, $this->channelListHelper, $eventContext, $this->fieldModel->getPublishedFieldArrays(), $this->reportHelper, $reportSource);
                $this->dispatcher->dispatch($event);

                $tables = $event->getTables();
                $graphs = $event->getGraphs();

                if ('all' === $context) {
                    $this->reportBuilderData[$context]['tables'] = $tables;
                    $this->reportBuilderData[$context]['graphs'] = $graphs;
                } else {
                    if (isset($tables[$context])) {
                        $this->reportBuilderData[$context]['tables'] = $tables[$context];
                    } else {
                        $this->reportBuilderData[$context]['tables'] = $tables;
                    }

                    if (isset($graphs[$context])) {
                        $this->reportBuilderData[$context]['graphs'] = $graphs[$context];
                    } else {
                        $this->reportBuilderData[$context]['graphs'] = $graphs;
                    }
                }
            }
        }

        return $this->reportBuilderData[$context];
    }

    /**
     * Builds the table lookup data for the report forms.
     */
    public function getTableData(string $context = 'all', ?string $reportSource = null): array
    {
        $data = $this->buildAvailableReports($context, $reportSource);

        $data = (!isset($data['tables'])) ? [] : $data['tables'];

        if (array_key_exists('columns', $data)) {
            $data['columns'] = $this->preventSameAliases($data['columns']);
        }

        return $data;
    }

    /**
     * Prevent same aliases using numeric suffixes for each alias.
     */
    private function preventSameAliases(array $columns): array
    {
        $existingAliases = [];

        foreach ($columns as $key => $column) {
            $alias = $column['alias'];

            // Count suffixes
            if (!array_key_exists($alias, $existingAliases)) {
                $existingAliases[$alias] = 0;
            } else {
                ++$existingAliases[$alias];
            }

            // Add numeric suffix
            if ($existingAliases[$alias] > 0) {
                $columns[$key]['alias'] = $alias.$existingAliases[$alias];
            }
        }

        return $columns;
    }

    /**
     * @return mixed
     */
    public function getGraphData(string $context = 'all')
    {
        $data = $this->buildAvailableReports($context);

        return (!isset($data['graphs'])) ? [] : $data['graphs'];
    }

    /**
     * @param string $context
     *
     * @return \stdClass ['choices' => [], 'choiceHtml' => '', definitions => []]
     */
    public function getColumnList($context, bool $isGroupBy = false): \stdClass
    {
        $tableData           = $this->getTableData($context);
        $columns             = $tableData['columns'] ?? [];
        $return              = new \stdClass();
        $return->choices     = [];
        $return->choiceHtml  = '';
        $return->definitions = [];

        foreach ($columns as $column => $data) {
            if ($isGroupBy && ('unsubscribed' == $column || 'unsubscribed_ratio' == $column || 'unique_ratio' == $column)) {
                continue;
            }
            if (isset($data['label'])) {
                $return->choiceHtml .= "<option value=\"{$column}\">{$data['label']}</option>\n";
                $return->choices[$column]     = $data['label'];
                $return->definitions[$column] = $data;
            }
        }

        return $return;
    }

    /**
     * return \stdClass{filterList: mixed[], definitions: mixed[], operatorChoices: mixed[], operatorHtml: mixed[], filterListHtml: string}
     */
    public function getFilterList(string $context = 'all'): \stdClass
    {
        $tableData = $this->getTableData($context);

        $return                  = new \stdClass();
        $filters                 = $tableData['filters'] ?? $tableData['columns'] ?? [];
        $return->choices         = [];
        $return->choiceHtml      = '';
        $return->definitions     = [];
        $return->operatorHtml    = [];
        $return->operatorChoices = [];

        foreach ($filters as $filter => $data) {
            if (isset($data['label'])) {
                $return->definitions[$filter] = $data;
                $return->choices[$filter]     = $data['label'];
                $return->choiceHtml .= "<option value=\"{$filter}\">{$data['label']}</option>\n";

                $return->operatorChoices[$filter] = $this->getOperatorOptions($data);
                $return->operatorHtml[$filter]    = '';

                foreach ($return->operatorChoices[$filter] as $value => $label) {
                    $return->operatorHtml[$filter] .= "<option value=\"{$value}\">{$label}</option>\n";
                }
            }
        }

        return $return;
    }

    /**
     * @return \stdClass ['choices' => [], choiceHtml = '']
     */
    public function getGraphList(string $context = 'all'): \stdClass
    {
        $graphData          = $this->getGraphData($context);
        $return             = new \stdClass();
        $return->choices    = [];
        $return->choiceHtml = '';

        // First sort
        foreach ($graphData as $key => $details) {
            $return->choices[$key] = $this->translator->trans($key).' ('.$this->translator->trans('mautic.report.graph.'.$details['type']).')';
        }
        natsort($return->choices);

        foreach ($return->choices as $key => $value) {
            $return->choiceHtml .= '<option value="'.$key.'">'.$value."</option>\n";
        }

        return $return;
    }

    /**
     * @param resource|null $handle
     *
     * @throws \Exception
     */
    public function exportResults(string $format, Report $report, ReportDataResult $reportDataResult, mixed $handle = null, ?int $page = null): StreamedResponse|Response|null
    {
        $date = new DateTimeHelper()->toLocalString();
        $name = str_replace(' ', '_', $date).'_'.InputHelper::alphanum($report->getName(), false, '-');

        switch ($format) {
            case 'csv':
                if (null !== $handle) {
                    $this->csvExporter->export($reportDataResult, $handle, $page);

                    return null;
                }

                $response = new StreamedResponse(
                    function () use ($reportDataResult): void {
                        $handle = fopen('php://output', 'r+');
                        $this->csvExporter->export($reportDataResult, $handle);
                        fclose($handle);
                    }
                );

                $fileName = $name.'.csv';
                ExportResponse::setResponseHeaders($response, $fileName);

                return $response;

            case 'html':
                $content = $this->twig->render(
                    '@MauticReport/Report/export.html.twig',
                    [
                        'pageTitle'        => $name,
                        'report'           => $report,
                        'reportDataResult' => $reportDataResult,
                    ]
                );

                return new Response($content);

            case 'xlsx':
                if (!class_exists(Spreadsheet::class)) {
                    throw new \Exception('PHPSpreadsheet is required to export to Excel spreadsheets');
                }

                $response = new StreamedResponse(
                    function () use ($reportDataResult, $name): void {
                        $this->excelExporter->export($reportDataResult, $name);
                    }
                );

                $fileName = $name.'.xlsx';
                ExportResponse::setResponseHeaders($response, $fileName);

                return $response;

            default:
                return new Response();
        }
    }

    /**
     * Get report data for view rendering.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    public function getReportData(Report $entity, ?FormFactoryInterface $formFactory = null, array $options = []): array
    {
        // Clone dateFrom/dateTo because they handled separately in charts
        $chartDateFrom = isset($options['dateFrom']) ? clone $options['dateFrom'] : (new \DateTime('-30 days'));
        $chartDateTo   = isset($options['dateTo']) ? clone $options['dateTo'] : (new \DateTime());
        $debugData     = [];

        // UI doesn't set time so reset it to midnight. API can set time so do not reset it. Using DateTimeImmutable to distinguish.
        $resetTime = !isset($options['dateFrom']) || !$options['dateFrom'] instanceof \DateTimeImmutable;

        if ($resetTime && isset($options['dateFrom'])) {
            $now = new \DateTime();

            $options['dateTo'] ??= $now;

            /** @var \DateTime $dateFrom */
            $dateFrom = $options['dateFrom'];
            /** @var \DateTime $dateTo */
            $dateTo = $options['dateTo'];

            // Set time to the last second of the "to date" date
            if ($now->format('Y-m-d') === $dateTo->format('Y-m-d')) {
                $dateTo = $now->setTime(23, 59, 59);
            } else {
                $dateTo->setTime(23, 59, 59);
            }

            // Convert date ranges to UTC for fetching tabular data
            $dateFrom->setTimeZone(new \DateTimeZone('UTC'));
            $dateTo->setTimeZone(new \DateTimeZone('UTC'));

            $options['dateTo'] = $dateTo;
        }

        $paginate        = !empty($options['paginate']);
        $reportPage      = $options['reportPage'] ?? 1;
        $data            = [];
        $graphs            = [];
        $reportGenerator = new ReportGenerator($this->dispatcher, $this->getConnection(), $entity, $this->channelListHelper, $formFactory);

        $selectedColumns = $entity->getColumns();
        $totalResults    = 0;
        $limit    = 0;

        // Prepare the query builder
        $tableDetails      = $this->getTableData($entity->getSource());
        $dataColumns       = [];
        $dataAggregatorColumns = [];
        $aggregatorColumns = ($aggregators = $entity->getAggregators()) ? $aggregators : [];

        foreach ($aggregatorColumns as $aggregatorColumn) {
            $selectedColumns[] = $aggregatorColumn['column'];
            // add aggregator columns to dataColumns also
            $dataColumns[$aggregatorColumn['function'].' '.$aggregatorColumn['column']]           = $aggregatorColumn['column'];
            $dataAggregatorColumns[$aggregatorColumn['function'].' '.$aggregatorColumn['column']] = $aggregatorColumn['column'];
        }
        // Build a reference for column to data column (without table prefix)
        foreach ($tableDetails['columns'] as $dbColumn => $columnData) {
            $dataColumns[$columnData['alias']] = $dbColumn;
        }

        $session    = $this->getSession();
        $orderBy    = '';
        $orderByDir = 'ASC';
        // make sure to use the session if it's started. Otherwise this is impossible to test:
        // Failed to start the session because headers have already been sent by "/var/www/html/vendor/phpunit/phpunit/src/Util/Printer.php" at line 104.
        if ($session->isStarted()) {
            $orderBy    = $session->get('mautic.report.'.$entity->getId().'.orderby', $orderBy);
            $orderByDir = $session->get('mautic.report.'.$entity->getId().'.orderbydir', $orderByDir);
        }

        $dataOptions = [
            'order'          => (!empty($orderBy)) ? [$orderBy, $orderByDir] : false,
            'columns'        => $tableDetails['columns'],
            'filters'        => $tableDetails['filters'] ?? $tableDetails['columns'],
            'dateFrom'       => $options['dateFrom'] ?? null,
            'dateTo'         => $options['dateTo'] ?? null,
            'dynamicFilters' => $options['dynamicFilters'] ?? [],
            'isExport'       => !empty($options['isExport']),
        ];

        $query                 = $reportGenerator->getQuery($dataOptions);
        $options['translator'] = $this->translator;

        $contentTemplate = $reportGenerator->getContentTemplate();

        // set what page currently on so that we can return here after form submission/cancellation
        $session = $this->getSession();
        if ($session->isStarted()) {
            $session->set('mautic.report.'.$entity->getId().'.page', $reportPage);
        }

        // Reset the orderBy as it causes errors in graphs and the count query in table data
        $parts = $query->getQueryParts();
        $order = $parts['orderBy'];
        $query->resetQueryPart('orderBy');

        if (empty($options['ignoreGraphData'])) {
            $chartQuery            = new ChartQuery($this->em->getConnection(), $chartDateFrom, $chartDateTo);
            $options['chartQuery'] = $chartQuery;

            // Check to see if this is an update from AJAX
            $selectedGraphs = (!empty($options['graphName'])) ? [$options['graphName']] : $entity->getGraphs();
            if ($selectedGraphs !== []) {
                $availableGraphs = $this->getGraphData($entity->getSource());

                $eventGraphs                     = [];
                $defaultGraphOptions             = $options;
                $defaultGraphOptions['dateFrom'] = $chartDateFrom;
                $defaultGraphOptions['dateTo']   = $chartDateTo;

                foreach ($selectedGraphs as $g) {
                    if (isset($availableGraphs[$g])) {
                        $graphOptions    = $availableGraphs[$g]['options'] ?? [];
                        $graphOptions    = array_merge($defaultGraphOptions, $graphOptions);
                        $eventGraphs[$g] = [
                            'options' => $graphOptions,
                            'type'    => $availableGraphs[$g]['type'],
                        ];
                    }
                }

                $event = new ReportGraphEvent($entity, $eventGraphs, $query);
                $this->dispatcher->dispatch($event);
                $graphs = $event->getGraphs();

                unset($defaultGraphOptions);
            }
        }

        $columnsAllowed = $this->getColumnList($entity->getSource());
        $order          = $this->getOrderBySanitized(
            $order,
            $columnsAllowed,
            $reportGenerator->getSortTargets()
        );
        if ($order['hasOrderBy']) {
            $query->add('orderBy', $order['orderBy']);
        }

        // Allow plugin to manipulate the query
        $event = new ReportQueryEvent($entity, $query, $totalResults, $dataOptions);
        $this->dispatcher->dispatch($event);
        $query = $event->getQuery();

        if (empty($options['ignoreTableData']) && $selectedColumns !== []) {
            if ($paginate) {
                // Build the options array to pass into the query
                if ($session->isStarted()) {
                    $limit = $session->get('mautic.report.'.$entity->getId().'.limit', $this->defaultPageLimit);
                }
                if (!empty($options['limit'])) {
                    $limit      = $options['limit'];
                    $reportPage = $options['page'];
                }
                $start = (1 === $reportPage) ? 0 : (($reportPage - 1) * $limit);
                if ($start < 0) {
                    $start = 0;
                }

                if (empty($options['totalResults'])) {
                    $options['totalResults'] = $totalResults = $this->getTotalCount($query, $debugData);
                } else {
                    $totalResults = $options['totalResults'];
                }

                if ($limit > 0) {
                    $query->setFirstResult($start)
                        ->setMaxResults($limit);
                }
            }

            $queryTime = microtime(true);
            $data      = $query->executeQuery()->fetchAllAssociative();
            $queryTime = round((microtime(true) - $queryTime) * 1000);

            if ($queryTime >= 1000) {
                $queryTime *= 1000;

                $queryTime .= 's';
            } else {
                $queryTime .= 'ms';
            }

            if (!$paginate) {
                $totalResults = count($data);
            }

            // Allow plugin to manipulate the data
            $event = new ReportDataEvent($entity, $data, $totalResults, $dataOptions);
            $this->dispatcher->dispatch($event);
            $data        = $event->getData();
            $dataOptions = $event->getOptions();
        }

        if ($this->isDebugMode()) {
            $debugData['query'] = $query->getSQL();
            $params             = $query->getParameters();

            foreach ($params as $name => $param) {
                if (is_array($param)) {
                    $param = implode("','", $param);
                }
                $debugData['query'] = str_replace(":{$name}", "'{$param}'", $debugData['query']);
            }

            $debugData['query_time'] = $queryTime ?? 'N/A';
        }

        foreach ($data as $keys => $lead) {
            foreach ($lead as $key => $field) {
                $data[$keys][$key] = html_entity_decode((string) $field, ENT_QUOTES);
            }
        }

        return [
            'totalResults'      => $totalResults,
            'data'              => $data,
            'dataColumns'       => $dataColumns,
            'graphs'            => $graphs,
            'contentTemplate'   => $contentTemplate,
            'columns'           => $dataOptions['columns'],
            'limit'             => ($paginate) ? $limit : 0,
            'page'              => ($paginate) ? $reportPage : 1,
            'dateFrom'          => $dataOptions['dateFrom'],
            'dateTo'            => $dataOptions['dateTo'],
            'debug'             => $debugData,
            'aggregatorColumns' => $dataAggregatorColumns,
        ];
    }

    /**
     * Sanitize ORDER BY SQL strings comparing them to the allowed columns.
     *
     * Each entry of $orderBys is an SQL string as built by
     * MauticReportBuilder (a column, a selected alias, a formula, an
     * aggregate-safe CASE expression, or an aggregator header such as
     * `COUNT e.id`, each optionally followed by ASC/DESC; one string may
     * carry several comma-separated sorts). $sortTargets is the builder's
     * own sort mapping (normalized sort expression to the SQL expression to
     * order by), reused here so a listener alias or a grouped date resolves
     * exactly as the builder rewrote it instead of being dropped or swapped
     * for a blank value by a second, divergent mapping.
     *
     * @param iterable<string>      $orderBys
     * @param array<string, string> $sortTargets
     *
     * @return array{orderBy: string[], hasOrderBy: bool}
     */
    private function getOrderBySanitized(iterable $orderBys, \stdClass $allowedColumns, array $sortTargets = []): array
    {
        $hasOrderBy  = false;
        $definitions = isset($allowedColumns->definitions) && is_array($allowedColumns->definitions)
            ? $allowedColumns->definitions
            : [];
        $choices = isset($allowedColumns->choices) && is_array($allowedColumns->choices)
            ? $allowedColumns->choices
            : [];

        // A single ORDER BY part may carry several sorts.
        $expandedOrderBys = [];
        foreach ($orderBys as $orderBy) {
            foreach (SortExpressionHelper::split((string) $orderBy) as $part) {
                $expandedOrderBys[] = $part;
            }
        }

        $sanitizedOrderBys = [];
        foreach ($expandedOrderBys as $orderBy) {
            $order = $this->parseOrderBy($orderBy);

            if (null !== $order && in_array($order['direction'], ['ASC', 'DESC', ''], true)) {
                $target = $sortTargets[SortExpressionHelper::normalize($order['column'])]
                    ?? $sortTargets[SortExpressionHelper::normalize(SortExpressionHelper::unwrapParentheses($order['column']))]
                    ?? null;
                if (null !== $target) {
                    $sanitizedOrderBys[] = trim($target.' '.$order['direction']);
                    $hasOrderBy          = true;
                    continue;
                }
            }

            if (null !== $order && $this->orderByIsValid($order['column'], $order['direction'], $choices)) {
                $sanitizedOrderBys[] = $this->getOrderByExpression($order['column'], $order['direction'], $definitions);
                $hasOrderBy          = true;
            }

            // An unrecognized sort is dropped outright: keeping a blank
            // entry next to a valid one would leave a stray comma in the
            // ORDER BY clause and fail the whole report query.
        }

        return [
            'orderBy'    => $sanitizedOrderBys,
            'hasOrderBy' => $hasOrderBy,
        ];
    }

    /**
     * @return array{column: string, direction: string}|null
     */
    private function parseOrderBy(string $order): ?array
    {
        $order = trim($order);

        if (empty($order)) {
            return null;
        }

        $direction = '';

        if (preg_match('/\s+(ASC|DESC)$/i', $order, $matches)) {
            $direction = strtoupper($matches[1]);
            $order     = trim(substr($order, 0, -strlen($matches[0])));
        }

        // Unquote a fully quoted identifier (`e`.`id`, `COUNT e.id`) without
        // touching backticks inside an expression.
        if (preg_match('/^`[^`]+`(?:\.`[^`]+`)*$/', $order)) {
            $order = str_replace('`', '', $order);
        }

        return [
            'column'    => $order,
            'direction' => $direction,
        ];
    }

    /**
     * Check if order by is valid.
     *
     * @param array<string, string> $allowedColumns
     */
    private function orderByIsValid(string $orderBy, string $orderByDirection, array $allowedColumns): bool
    {
        return array_key_exists($orderBy, $allowedColumns) && in_array($orderByDirection, ['ASC', 'DESC', ''], true);
    }

    /**
     * @param array<string, array<string, mixed>> $definitions
     */
    private function getOrderByExpression(string $orderBy, string $orderByDirection, array $definitions): string
    {
        $expression = $orderBy;
        $definition = $definitions[$orderBy] ?? [];

        if (is_array($definition) && isset($definition['channelData']) && is_array($definition['channelData'])) {
            // channel.* is virtual; order by the CASE that resolves it.
            $expression = SortExpressionHelper::buildChannelCaseSelect($definition['channelData']);
        } elseif (is_array($definition) && !empty($definition['formula']) && is_string($definition['formula'])) {
            $expression = $definition['formula'];

            if (!empty($definition['prefix']) || !empty($definition['suffix'])) {
                $expression = sprintf('(%s) + 0', $expression);
            }
        }

        return trim($expression.' '.$orderByDirection);
    }

    /**
     * @return mixed[]
     */
    public function getReportsWithGraphs(): array
    {
        $ownedBy = $this->security->isGranted('report:reports:viewother') ? null : $this->userHelper->getUser()->getId();

        return $this->reportRepository->findReportsWithGraphs($ownedBy);
    }

    /**
     * Determine what operators should be used for the filter type.
     *
     * @param array<string, mixed> $data
     *
     * @return mixed|string
     */
    private function getOperatorOptions(array $data)
    {
        if (isset($data['operators'])) {
            // Custom operators
            $options = $data['operators'];
        } else {
            $operator = $data['operatorGroup'] ?? $data['type'];

            if (!array_key_exists($operator, MauticReportBuilder::OPERATORS)) {
                $operator = 'default';
            }

            $options = MauticReportBuilder::OPERATORS[$operator];
        }

        foreach ($options as &$label) {
            $label = $this->translator->trans($label);
        }

        return $options;
    }

    /**
     * @param array<string, mixed> $debugData
     */
    private function getTotalCount(QueryBuilder $qb, array &$debugData): int
    {
        $countQb = clone $qb;
        $countQb->resetQueryParts();

        $countQb->select('count(*)')
            ->from('('.$qb->getSQL().')', 'c');

        if ($this->isDebugMode()) {
            $debugData['count_query'] = $countQb->getSQL();
        }

        return (int) $countQb->executeQuery()->fetchOne();
    }

    /**
     * @return iterable<Report>
     */
    public function getEntities(array $args = []): iterable
    {
        return parent::getEntities($args);
    }

    public function getReportsIdsWithDependenciesOnSegment(int $segmentId): array
    {
        $search = 'lll.leadlist_id';
        $filter = [
            'force'  => [
                ['column' => 'r.filters', 'expr' => 'LIKE', 'value'=>'%'.$search.'"%'],
            ],
        ];
        $entities = $this->getEntities(
            [
                'filter'     => $filter,
            ]
        );
        $dependents = [];
        foreach ($entities as $entity) {
            $retrFilters = $entity->getFilters();
            foreach ($retrFilters as $eachFilter) {
                if ($eachFilter['column'] == $search && $eachFilter['value'] == $segmentId) {
                    $dependents[] = $entity->getId();
                }
            }
        }

        return $dependents;
    }

    /**
     * @return array<int, int>
     */
    public function getReportsIdsWithDependenciesOnEmail(int $emailId): array
    {
        $search = 'e.id';
        $filter = [
            'force'  => [
                ['column' => 'r.source', 'expr' => 'IN', 'value'=> ['emails', 'email.stats']],
                ['column' => 'r.filters', 'expr' => 'LIKE', 'value'=>'%'.$search.'"%'],
            ],
        ];
        $entities = $this->getEntities(
            [
                'filter'     => $filter,
            ]
        );

        $dependents = [];
        foreach ($entities as $entity) {
            foreach ($entity->getFilters() as $entityFilter) {
                if ($entityFilter['column'] == $search && $entityFilter['value'] == $emailId) {
                    $dependents[] = $entity->getId();
                }
            }
        }

        return array_unique($dependents);
    }

    /**
     * @return array<int, int>
     */
    public function getReportsIdsWithDependenciesOnTag(int $tagId): array
    {
        $search = 'tag';
        $filter = [
            'force'  => [
                ['column' => 'r.filters', 'expr' => 'LIKE', 'value'=>'%'.$search.'"%'],
            ],
        ];
        $entities = $this->getEntities(
            [
                'filter'     => $filter,
            ]
        );

        $dependents = [];
        foreach ($entities as $entity) {
            foreach ($entity->getFilters() as $entityFilter) {
                if ($entityFilter['column'] == $search && (is_array($entityFilter['value']) && in_array($tagId, $entityFilter['value']))) {
                    $dependents[] = $entity->getId();
                }
            }
        }

        return array_unique($dependents);
    }

    private function getConnection(): Connection
    {
        $connection = $this->em->getConnection();
        if ($connection instanceof PrimaryReadReplicaConnection) {
            $connection->ensureConnectedToReplica();
        }

        return $connection;
    }

    private function isDebugMode(): bool
    {
        return MAUTIC_ENV == 'dev' || $this->coreParametersHelper->get('debug');
    }
}
