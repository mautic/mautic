<?php

declare(strict_types=1);

namespace Mautic\StatsBundle\Aggregate\Collection\DAO;

final class StatDAO
{
    private array $stats = [];

    public function addStat(int|string $key, int $value): static
    {
        $this->stats[$key] ??= 0;

        $this->stats[$key] += $value;

        return $this;
    }

    /**
     * @return mixed
     */
    public function getStat(int|string $key)
    {
        if (!isset($this->stats[$key])) {
            throw new \InvalidArgumentException($key.' does not exist');
        }

        return $this->stats[$key];
    }

    public function getStats(): array
    {
        return $this->stats;
    }
}
