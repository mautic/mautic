<?php

namespace Mautic\DynamicContentBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\DynamicContentBundle\Helper\DynamicContentHelper;
use Mautic\LeadBundle\Helper\ContactRequestHelper;
use Mautic\LeadBundle\Helper\ContactTrackingPreferenceHelper;
use Mautic\LeadBundle\Tracker\Service\DeviceTrackingService\DeviceTrackingServiceInterface;
use Mautic\PageBundle\Model\PageModel;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Service\Attribute\Required;

final class DynamicContentApiController extends CommonController
{
    private PageModel $pageModel;

    private ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper;

    #[Required]
    public function autowireDynamicContentApiController(
        PageModel $pageModel,
        ContactTrackingPreferenceHelper $contactTrackingPreferenceHelper,
    ): void {
        $this->pageModel                       = $pageModel;
        $this->contactTrackingPreferenceHelper = $contactTrackingPreferenceHelper;
    }

    #[Route(
        path: '/dwc/{objectAlias}',
        name: 'mautic_api_dynamicContent_action',
    )]
    public function processAction(Request $request, $objectAlias): Response
    {
        // Don't store a visitor with this request
        if (!defined('MAUTIC_NON_TRACKABLE_REQUEST')) {
            define('MAUTIC_NON_TRACKABLE_REQUEST', 1);
        }

        $method = strtolower($request->getMethod());
        if (method_exists($this, $method.'Action')) {
            return $this->forwardWithPost(
                self::class.'::'.$method.'Action',
                $request->request->all(),
                [
                    'objectAlias' => $objectAlias,
                ],
                $request->query->all()
            );
        }
        throw new HttpException(Response::HTTP_FORBIDDEN, 'This endpoint is not able to process '.strtoupper($method).' requests.');
    }

    #[Route(
        path: '/dwc',
        name: 'mautic_api_dynamicContent_index',
    )]
    public function getAction(
        Request $request,
        DynamicContentHelper $helper,
        DeviceTrackingServiceInterface $deviceTrackingService,
        ContactRequestHelper $contactRequestHelper,
        string $objectAlias,
    ): Response {
        $lead    = $contactRequestHelper->getContactFromQuery($this->pageModel->getHitQuery($request));
        $content = $helper->getDynamicContentForLead($objectAlias, $lead);

        if (empty($content)) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        // A contact who turned tracking off still gets the content, but nothing that would let the script recognise them again
        if ($lead && !$this->contactTrackingPreferenceHelper->allowsActivityTracking($lead)) {
            return new JsonResponse(['content' => $content, 'id' => null, 'sid' => null, 'device_id' => null]);
        }

        $trackedDevice = $deviceTrackingService->getTrackedDevice();
        $deviceId      = ($trackedDevice?->getTrackingId());

        return new JsonResponse(
            [
                'content'   => $content,
                'id'        => $lead->getId(),
                'sid'       => $deviceId,
                'device_id' => $deviceId,
            ]
        );
    }
}
