<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\State;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Mautic\CoreBundle\Entity\FormEntity;
use Mautic\CoreBundle\Helper\UserHelper;

/**
 * Sets the dates and the author of an entity before the API saves it.
 *
 * It decorates the default persist processor inside PutProcessor,
 * so a PUT request brings the existing entity here and not the one built from the request.
 */
final readonly class DateAndAuthorProcessor implements ProcessorInterface
{
    public function __construct(
        private ProcessorInterface $persistProcessor,
        private EntityManagerInterface $entityManager,
        private UserHelper $userHelper,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof FormEntity) {
            $this->setDatesAndAuthor($data);
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    /**
     * Set who saves the entity and when. A new date in the request stays.
     */
    private function setDatesAndAuthor(FormEntity $entity): void
    {
        $user = $this->userHelper->getUser();
        $now  = new \DateTime();

        if ($entity->isNew()) {
            $entity->setCreatedBy($user);

            if (null === $entity->getDateAdded()) {
                $entity->setDateAdded($now);
            }
        }

        $entity->setModifiedBy($user);

        $dateModified       = $entity->getDateModified();
        $storedDateModified = $this->entityManager->getUnitOfWork()->getOriginalEntityData($entity)['dateModified'] ?? null;

        if (null === $dateModified || $dateModified == $storedDateModified) {
            $entity->setDateModified($now);
        }
    }
}
