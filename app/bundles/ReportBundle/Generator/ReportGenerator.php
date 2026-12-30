<?php

namespace Mautic\ReportBundle\Generator;

use Doctrine\DBAL\Connection;
use Mautic\ChannelBundle\Helper\ChannelListHelper;
use Mautic\CoreBundle\Doctrine\Query\QueryBuilder;
use Mautic\ReportBundle\Builder\MauticReportBuilder;
use Mautic\ReportBundle\Builder\ReportBuilderInterface;
use Mautic\ReportBundle\Entity\Report;
use Mautic\ReportBundle\Form\Type\ReportType;
use Symfony\Component\DependencyInjection\Exception\RuntimeException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

final class ReportGenerator
{
    private string $validInterface = ReportBuilderInterface::class;

    private ?string $contentTemplate = null;

    /**
     * @var array<string, string>
     */
    private array $sortTargets = [];

    public function __construct(
        private readonly EventDispatcherInterface $dispatcher,
        private readonly Connection $db,
        private readonly Report $entity,
        private readonly ChannelListHelper $channelListHelper,
        private readonly ?FormFactoryInterface $formFactory = null,
    ) {
    }

    /**
     * @param array $options Optional options array for the query
     */
    public function getQuery(array $options = []): QueryBuilder
    {
        // A failed call must not leave the previous call's mapping behind.
        $this->sortTargets = [];

        $builder = $this->getBuilder();

        $query = $builder->getQuery($options);

        $this->contentTemplate = $builder->getContentTemplate();
        $this->sortTargets     = $builder->getSortTargets();

        return $query;
    }

    /**
     * @param array $options Parameters set by the caller
     *
     * @return FormInterface<Report>
     */
    public function getForm(Report $entity, array $options): FormInterface
    {
        return $this->formFactory->createBuilder(ReportType::class, $entity, $options)->getForm();
    }

    /**
     * Gets the getContentTemplate path.
     */
    public function getContentTemplate(): ?string
    {
        return $this->contentTemplate;
    }

    /**
     * Sort mapping built by the query builder during getQuery(), for
     * ReportModel to reuse when sanitizing the ORDER BY.
     *
     * @return array<string, string>
     */
    public function getSortTargets(): array
    {
        return $this->sortTargets;
    }

    /**
     * @throws RuntimeException
     */
    private function getBuilder(): MauticReportBuilder
    {
        $className = MauticReportBuilder::class;

        if (!class_exists($className)) {
            throw new RuntimeException('The MauticReportBuilder does not exist.');
        }

        $reflection = new \ReflectionClass($className);

        if (!$reflection->implementsInterface($this->validInterface)) {
            throw new RuntimeException(sprintf("ReportBuilders have to implement %s, and %s doesn't implement it", $this->validInterface, $className));
        }

        return $reflection->newInstanceArgs([$this->dispatcher, $this->db, $this->entity, $this->channelListHelper]);
    }
}
