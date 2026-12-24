<?php

declare(strict_types=1);

namespace Mautic\CoreBundle\Helper\Chart;

final class BarChart extends AbstractChart implements ChartInterface
{
    /**
     * Defines the basic chart values, generates the time axe labels from it.
     */
    public function __construct(array $labels)
    {
        $this->labels = $labels;
    }

    /**
     * @return array{labels: mixed[], datasets: mixed[]}
     */
    public function render(): array
    {
        ksort($this->datasets);

        return [
            'labels'   => $this->labels,
            'datasets' => $this->datasets,
        ];
    }

    /**
     * Define a dataset by name and data. Method will add the rest.
     *
     * @param string|null $label
     */
    public function setDataset($label, array $data, ?int $order = null): static
    {
        $datasetId = count($this->datasets);

        $baseData = [
            'label' => $label,
            'data'  => $data,
        ];

        $order ??= count($this->datasets);

        $this->datasets[$order] = array_merge($baseData, $this->generateColors($datasetId));

        return $this;
    }

    /**
     * Generate unique color for the dataset.
     *
     * @return array<string, string|bool>
     */
    public function generateColors(int $datasetId): array
    {
        $color = $this->configureColorHelper($datasetId);

        return [
            'fill'                      => true,
            'backgroundColor'           => $color->toRgba(0.7),
            'borderColor'               => $color->toRgba(0.8),
            'pointHoverBackgroundColor' => $color->toRgba(0.9),
            'pointHoverBorderColor'     => $color->toRgba(1),
        ];
    }
}
