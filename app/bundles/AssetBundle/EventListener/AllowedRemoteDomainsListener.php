<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\EventListener;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Events;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\CoreBundle\DTO\AllowedRemoteDomains;
use Mautic\CoreBundle\Helper\CoreParametersHelper;

#[AsEntityListener(event: Events::postLoad, entity: Asset::class)]
final readonly class AllowedRemoteDomainsListener
{
    public function __construct(
        private CoreParametersHelper $coreParametersHelper,
    ) {
    }

    /**
     * Limits the remote requests of an asset read from the database to the allowed domains.
     *
     * @param Asset $asset the asset that was read
     */
    public function postLoad(Asset $asset): void
    {
        $asset->setAllowedRemoteDomains(AllowedRemoteDomains::fromConfiguration($this->coreParametersHelper));
    }
}
