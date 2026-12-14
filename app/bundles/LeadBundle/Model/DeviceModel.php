<?php

namespace Mautic\LeadBundle\Model;

use Mautic\CoreBundle\Model\FormModel;
use Mautic\LeadBundle\Entity\LeadDevice;
use Mautic\LeadBundle\Entity\LeadDeviceRepository;
use Mautic\LeadBundle\Form\Type\DeviceType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * @extends FormModel<LeadDevice>
 */
final class DeviceModel extends FormModel
{
    public static function getName(): string
    {
        return 'lead.device';
    }

    private LeadDeviceRepository $leadDeviceRepository;

    #[Required]
    public function autowireDeviceModel(
        LeadDeviceRepository $leadDeviceRepository,
    ): void {
        $this->leadDeviceRepository = $leadDeviceRepository;
    }

    public function getRepository(): LeadDeviceRepository
    {
        return $this->leadDeviceRepository;
    }

    /**
     * The devices lose their tracking ID, so Mautic stops recognising a browser that still holds one. The device rows
     * and what was recorded with them before stay.
     *
     * @param string[] $trackingIds
     */
    public function forgetTrackingIds(array $trackingIds): void
    {
        foreach ($this->leadDeviceRepository->findByTrackingIds($trackingIds) as $device) {
            $device->setTrackingId(null);
            $this->em->persist($device);
        }

        $this->em->flush();
    }

    public function getPermissionBase(): string
    {
        return 'lead:leads';
    }

    /**
     * Get a specific entity or generate a new one if id is empty.
     */
    public function getEntity($id = null): ?LeadDevice
    {
        if (null === $id) {
            return new LeadDevice();
        }

        return parent::getEntity($id);
    }

    /**
     * @param LeadDevice|array<string, mixed> $entity
     */
    public function createForm(object|array $entity, $action = null, array $options = []): FormInterface
    {
        if (!$entity instanceof LeadDevice) {
            throw new MethodNotAllowedHttpException(['LeadDevice']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $this->formFactory->create(DeviceType::class, $entity, $options);
    }
}
