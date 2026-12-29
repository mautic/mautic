<?php

namespace MauticPlugin\MauticFocusBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Helper\TrackingPixelHelper;
use Mautic\LeadBundle\Tracker\ContactTracker;
use MauticPlugin\MauticFocusBundle\Entity\Stat;
use MauticPlugin\MauticFocusBundle\Enum\FocusJsScope;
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

    /**
     * Shows the item without tracking. Tracking loads separately once Mautic tracking is enabled on the page.
     */
    public function generateAction($id): Response
    {
        return $this->buildJavascript($id, [FocusJsScope::RUNTIME, FocusJsScope::DISPLAY]);
    }

    public function trackingAction($id): Response
    {
        return $this->buildJavascript($id, [FocusJsScope::TRACKING]);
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

    /**
     * @param FocusJsScope[] $acceptedScopes
     */
    private function buildJavascript($id, array $acceptedScopes): Response
    {
        // Don't store a visitor with this request
        if (!defined('MAUTIC_NON_TRACKABLE_REQUEST')) {
            define('MAUTIC_NON_TRACKABLE_REQUEST', 1);
        }

        $focus = $this->focusModel->getEntity($id);

        if (!$focus || !$focus->isPublished()) {
            return new Response('', Response::HTTP_NOT_FOUND);
        }

        $content = $this->focusModel->generateJavascript($focus, false, $acceptedScopes);

        return new Response($content, Response::HTTP_OK, [
            'Content-Type'  => 'application/javascript',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
