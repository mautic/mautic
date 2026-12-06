<?php

namespace MauticPlugin\MauticFocusBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Helper\TrackingPixelHelper;
use Mautic\LeadBundle\Tracker\ContactTracker;
use MauticPlugin\MauticFocusBundle\Entity\Stat;
use MauticPlugin\MauticFocusBundle\Event\FocusViewEvent;
use MauticPlugin\MauticFocusBundle\Model\FocusModel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Service\Attribute\Required;

final class PublicController extends CommonController
{
    private FocusModel $focusModel;

    #[Required]
    public function autowirePublicController(
        FocusModel $focusModel,
    ): void {
        $this->focusModel = $focusModel;
    }

    public function generateAction($id): Response
    {
        // Don't store a visitor with this request
        if (!defined('MAUTIC_NON_TRACKABLE_REQUEST')) {
            define('MAUTIC_NON_TRACKABLE_REQUEST', 1);
        }
        $focus = $this->focusModel->getEntity($id);

        if ($focus) {
            if (!$focus->isPublished()) {
                return new Response('', Response::HTTP_NOT_FOUND);
            }

            $content = $this->focusModel->generateJavascript($focus);

            return new Response($content, Response::HTTP_OK, ['Content-Type' => 'application/javascript']);
        }

        return new Response('', Response::HTTP_NOT_FOUND);
    }

    public function viewPixelAction(Request $request, ContactTracker $contactTracker): Response
    {
        $id = $request->attributes->all()['id'] ?? $request->query->all()['id'] ?? $request->request->all()['id'] ?? false;
        if ($id) {
            $focus = $this->focusModel->getEntity($id);

            $lead = $contactTracker->getContact();

            if ($focus && $focus->isPublished() && $lead) {
                $stat = $this->focusModel->addStat($focus, Stat::TYPE_NOTIFICATION, $request, $lead);
                if ($stat && $this->dispatcher->hasListeners(FocusViewEvent::class)) {
                    $event = new FocusViewEvent($stat);
                    $this->dispatcher->dispatch($event);
                    unset($event);
                }
            }
        }

        return TrackingPixelHelper::getResponse($request);
    }
}
