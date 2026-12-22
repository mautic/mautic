<?php

namespace Mautic\LeadBundle\Entity;

use Doctrine\ORM\Tools\Pagination\Paginator;
use Mautic\CoreBundle\Entity\CommonRepository;

/**
 * @extends CommonRepository<LeadDevice>
 */
final class LeadDeviceRepository extends CommonRepository
{
    /**
     * {@inhertidoc}.
     *
     * @return Paginator
     */
    public function getEntities(array $args = []): iterable
    {
        $q = $this
            ->createQueryBuilder($this->getTableAlias())
            ->select($this->getTableAlias());
        $args['qb'] = $q;

        return parent::getEntities($args);
    }

    public function getTableAlias(): string
    {
        return 'd';
    }

    public function getDevice(Lead $lead, array|string|null $deviceNames = null, array|string|null $deviceBrands = null, array|string|null $deviceModels = null, array|string|null $deviceOss = null, int|string|null $deviceId = null): array
    {
        $selectQuery = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $selectQuery->select('es.id as id, es.device as device')
            ->from(MAUTIC_TABLE_PREFIX.'lead_devices', 'es');

        if (null !== $deviceNames) {
            if (!is_array($deviceNames)) {
                $deviceNames = [$deviceNames];
            }

            $or = $selectQuery->expr()->or(
                ...array_map(fn ($key, $deviceName): string => $selectQuery->expr()->eq('es.device', ':device'.$key), array_keys($deviceNames), $deviceNames)
            );
            $selectQuery->andWhere($or);
            foreach ($deviceNames as $key => $deviceName) {
                $selectQuery->setParameter('device'.$key, $deviceName);
            }
        }

        if (null !== $deviceBrands) {
            if (!is_array($deviceBrands)) {
                $deviceBrands = [$deviceBrands];
            }

            $or = $selectQuery->expr()->or(
                ...array_map(fn ($key, $deviceBrand): string => $selectQuery->expr()->eq('es.device_brand', ':deviceBrand'.$key), array_keys($deviceBrands), $deviceBrands)
            );
            $selectQuery->andWhere($or);
            foreach ($deviceBrands as $key => $deviceBrand) {
                $selectQuery->setParameter('deviceBrand'.$key, $deviceBrand);
            }
        }

        if (null !== $deviceModels) {
            if (!is_array($deviceModels)) {
                $deviceModels = [$deviceModels];
            }

            $or = $selectQuery->expr()->or(
                ...array_map(fn ($key, $deviceModel): string => $selectQuery->expr()->eq('es.device_model', ':deviceModel'.$key), array_keys($deviceModels), $deviceModels)
            );
            $selectQuery->andWhere($or);
            foreach ($deviceModels as $key => $deviceModel) {
                $selectQuery->setParameter('deviceModel'.$key, $deviceModel);
            }
        }

        if (null !== $deviceOss) {
            if (!is_array($deviceOss)) {
                $deviceOss = [$deviceOss];
            }

            $or = $selectQuery->expr()->or(
                ...array_map(fn ($key, $deviceOs): string => $selectQuery->expr()->eq('es.device_os_name', ':deviceOs'.$key), array_keys($deviceOss), $deviceOss)
            );
            $selectQuery->andWhere($or);
            foreach ($deviceOss as $key => $deviceOs) {
                $selectQuery->setParameter('deviceOs'.$key, $deviceOs);
            }
        }

        if (null !== $deviceId) {
            $selectQuery->andWhere(
                $selectQuery->expr()->eq('es.id', $deviceId)
            );
        } elseif ($lead) {
            /** @var Lead $lead */
            $selectQuery->andWhere(
                $selectQuery->expr()->eq('es.lead_id', (string) $lead->getId())
            );
        }

        // get totals
        $device = $selectQuery->executeQuery()->fetchAllAssociative();

        return $device[0] ?? [];
    }

    /**
     * @param string[] $trackingIds
     *
     * @return LeadDevice[]
     */
    public function findByTrackingIds(array $trackingIds): array
    {
        return [] === $trackingIds ? [] : $this->findBy(['trackingId' => $trackingIds]);
    }

    public function getByTrackingId(string $trackingId): ?LeadDevice
    {
        return $this->findOneBy([
            'trackingId' => $trackingId,
        ]);
    }

    /**
     * Check if there is at least one device with filled tracking code assigned to Lead.
     */
    public function isAnyLeadDeviceTracked(Lead $lead): bool
    {
        $alias = $this->getTableAlias();
        $qb    = $this->createQueryBuilder($alias);
        $qb->where(
            $qb->expr()->andX(
                $qb->expr()->eq($alias.'.lead', ':lead'),
                $qb->expr()->isNotNull($alias.'.trackingId')
            )
        )
            ->setParameter('lead', $lead);

        $devices = $qb->getQuery()->getResult();

        return !empty($devices);
    }

    public function getLeadDevices(Lead $lead): array
    {
        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder();

        return $qb->select('*')
            ->from(MAUTIC_TABLE_PREFIX.'lead_devices', 'es')
            ->where('lead_id = :leadId')
            ->setParameter('leadId', $lead->getId())
            ->orderBy('date_added', 'desc')
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * Updates lead ID (e.g. after a lead merge).
     */
    public function updateLead(int $fromLeadId, int $toLeadId): void
    {
        $q = $this->getEntityManager()->getConnection()->createQueryBuilder();
        $q->update(MAUTIC_TABLE_PREFIX.'lead_devices')
            ->set('lead_id', (string) $toLeadId)
            ->where('lead_id = '.$fromLeadId)
            ->executeStatement();
    }

    public function findExistingDevice(LeadDevice $device): ?LeadDevice
    {
        return $this->findOneBy(
            [
                'lead'         => $device->getLead(),
                'device'       => $device->getDevice(),
                'deviceBrand'  => $device->getDeviceBrand(),
                'deviceModel'  => $device->getDeviceModel(),
                'deviceOsName' => $device->getDeviceOsName(),
            ]
        );
    }
}
