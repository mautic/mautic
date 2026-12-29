<?php

namespace Mautic\LeadBundle\EventListener;

use DateTime;
use Mautic\CoreBundle\Helper\IpLookupHelper;
use Mautic\FormBundle\Crate\FieldCrate;
use Mautic\FormBundle\Crate\ObjectCrate;
use Mautic\FormBundle\Event\FieldCollectEvent;
use Mautic\FormBundle\Event\FormBuilderEvent;
use Mautic\FormBundle\Event\ObjectCollectEvent;
use Mautic\FormBundle\Event\SubmissionEvent;
use Mautic\FormBundle\FormEvents;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadFieldRepository;
use Mautic\LeadBundle\Entity\PointsChangeLog;
use Mautic\LeadBundle\Entity\UtmTag;
use Mautic\LeadBundle\Entity\UtmTagRepository;
use Mautic\LeadBundle\Form\Type\ActionAddUtmTagsType;
use Mautic\LeadBundle\Form\Type\ActionRemoveDoNotContact;
use Mautic\LeadBundle\Form\Type\CompanyChangeScoreActionType;
use Mautic\LeadBundle\Form\Type\FormSubmitActionPointsChangeType;
use Mautic\LeadBundle\Form\Type\ListActionType;
use Mautic\LeadBundle\Form\Type\ModifyLeadTagsType;
use Mautic\LeadBundle\Form\Type\UpdateLeadActionType;
use Mautic\LeadBundle\Helper\CustomFieldHelper;
use Mautic\LeadBundle\Helper\TokenHelper;
use Mautic\LeadBundle\LeadEvents;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Model\LeadModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\PointBundle\Entity\Group;
use Mautic\PointBundle\Model\PointGroupModel;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

final readonly class FormSubscriber
{
    public function __construct(
        private LeadModel $leadModel,
        private ContactTracker $contactTracker,
        private LeadFieldRepository $leadFieldRepository,
        private PointGroupModel $groupModel,
        private DoNotContact $doNotContact,
        private FieldModel $leadFieldModel,
        private UtmTagRepository $utmTagRepository,
        private IpLookupHelper $ipLookupHelper,
    ) {
    }

    /**
     * Add a lead generation action to available form submit actions.
     */
    #[AsEventListener(
        event: FormBuilderEvent::class,
    )]
    public function onFormBuilder(FormBuilderEvent $event): void
    {
        $event->addSubmitAction('lead.pointschange', [
            'group'       => 'mautic.lead.lead.submitaction',
            'label'       => 'mautic.lead.lead.submitaction.changepoints',
            'description' => 'mautic.lead.lead.submitaction.changepoints_descr',
            'formType'    => FormSubmitActionPointsChangeType::class,
            'formTheme'   => '@MauticLead/FormTheme/FormActionChangePoints/_formaction_properties_row.html.twig',
            'eventName'   => FormEvents::ON_EXECUTE_SUBMIT_ACTION,
            'template'    => '@MauticLead/Action/points.html.twig',
        ]);

        $event->addSubmitAction('lead.changelist', [
            'group'       => 'mautic.lead.lead.submitaction',
            'label'       => 'mautic.lead.lead.events.changelist',
            'description' => 'mautic.lead.lead.events.changelist_descr',
            'formType'    => ListActionType::class,
            'eventName'   => FormEvents::ON_EXECUTE_SUBMIT_ACTION,
            'template'    => '@MauticLead/Action/segments.html.twig',
        ]);

        $event->addSubmitAction('lead.changetags', [
            'group'       => 'mautic.lead.lead.submitaction',
            'label'       => 'mautic.lead.lead.events.changetags',
            'description' => 'mautic.lead.lead.events.changetags_descr',
            'formType'    => ModifyLeadTagsType::class,
            'eventName'   => FormEvents::ON_EXECUTE_SUBMIT_ACTION,
            'template'    => '@MauticLead/Action/tags.html.twig',
        ]);

        $event->addSubmitAction('lead.addutmtags', [
            'group'       => 'mautic.lead.lead.submitaction',
            'label'       => 'mautic.lead.lead.events.addutmtags',
            'description' => 'mautic.lead.lead.events.addutmtags_descr',
            'formType'    => ActionAddUtmTagsType::class,
            'formTheme'   => '@MauticLead/FormTheme/FormActionAddUtmTags/_formaction_properties_row.html.twig',
            'eventName'   => FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        ]);

        $event->addSubmitAction('lead.remove_do_not_contact', [
            'group'       => 'mautic.lead.lead.submitaction',
            'label'       => 'mautic.lead.lead.events.removedonotcontact',
            'description' => 'mautic.lead.lead.events.removedonotcontact_descr',
            'formType'    => ActionRemoveDoNotContact::class,
            'eventName'   => FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        ]);

        $event->addSubmitAction('lead.scorecontactscompanies', [
            'group'       => 'mautic.lead.lead.submitaction',
            'label'       => 'mautic.lead.lead.events.changecompanyscore',
            'description' => 'mautic.lead.lead.events.changecompanyscore_descr',
            'formType'    => CompanyChangeScoreActionType::class,
            'eventName'   => FormEvents::ON_EXECUTE_SUBMIT_ACTION,
            'template'    => '@MauticLead/Action/points.html.twig',
        ]);

        $event->addSubmitAction('lead.updatelead', [
            'group'       => 'mautic.lead.lead.submitaction',
            'label'       => 'mautic.lead.lead.events.updatelead',
            'description' => 'mautic.lead.lead.events.updatelead_descr',
            'formType'    => UpdateLeadActionType::class,
            'formTheme'   => '@MauticLead/FormTheme/FormActionUpdateLead/_formaction_properties_row.html.twig',
            'eventName'   => FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        ]);
    }

    #[AsEventListener(
        event: ObjectCollectEvent::class,
    )]
    public function onObjectCollect(ObjectCollectEvent $event): void
    {
        $event->appendObject(new ObjectCrate('contact', 'mautic.lead.contact'));
        $event->appendObject(new ObjectCrate('company', 'mautic.core.company'));
    }

    #[AsEventListener(
        event: FieldCollectEvent::class,
    )]
    public function onFieldCollect(FieldCollectEvent $event): void
    {
        $object = 'contact' === $event->getObject() ? 'lead' : $event->getObject(); // BC conversion.
        $fields = $this->leadFieldRepository->getFieldsForObject($object);

        foreach ($fields as $field) {
            $event->appendField(
                new FieldCrate(
                    $field->getAlias(),
                    $field->getLabel(),
                    $field->getType(),
                    $field->getProperties()
                )
            );
        }

        // Add the owner and stage fields to the form
        if ('lead' === $object) {
            $event->appendField(new FieldCrate('ownerbyemail', 'mautic.lead.field.ownerbyemail', 'email', []));
            $event->appendField(new FieldCrate('ownerbyid', 'mautic.lead.field.ownerbyid', 'text', []));
            $event->appendField(new FieldCrate('stagebyname', 'mautic.lead.field.stagebyname', 'text', []));
        }
    }

    #[AsEventListener(
        event: FormEvents::ON_EXECUTE_SUBMIT_ACTION,
    )]
    public function onFormSubmitActionChangePoints(SubmissionEvent $event): void
    {
        if (false === $event->checkContext('lead.pointschange')) {
            return;
        }

        if (!$contact = $this->getSubmissionContact($event)) {
            return;
        }

        $form = $event->getSubmission()->getForm();

        $pointsChangeLog = new PointsChangeLog();
        $pointsChangeLog->setType('form');
        $pointsChangeLog->setEventName($form->getId().':'.$form->getName());
        $pointsChangeLog->setActionName($event->getAction()->getName());
        $pointsChangeLog->setIpAddress($event->getSubmission()->getIpAddress());
        $pointsChangeLog->setDateAdded(new DateTime());
        $pointsChangeLog->setLead($contact);

        $oldPoints  = $contact->getPoints();
        $properties = $event->getActionConfig();

        $operator     = $properties['operator'];
        $pointGroupId = $properties['group'] ?? null;
        $pointGroup   = $pointGroupId ? $this->groupModel->getEntity($pointGroupId) : null;
        $points       = $properties['points'];

        if ($pointGroup instanceof Group) {
            $this->groupModel->adjustPoints($contact, $pointGroup, $points, $operator);
        } else {
            $contact->adjustPoints($points, $operator);
        }

        $newPoints = $contact->getPoints();

        $pointsChangeLog->setDelta($newPoints - $oldPoints);
        $contact->addPointsChangeLog($pointsChangeLog);

        $this->leadModel->saveEntity($contact, false);

        $event->getSubmission()->getLead()->setPoints($contact->getPoints());
    }

    #[AsEventListener(
        event: FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        priority: 1
    )]
    public function onFormSubmitActionChangeList(SubmissionEvent $event): void
    {
        if (false === $event->checkContext('lead.changelist')) {
            return;
        }

        if (!$contact = $this->getSubmissionContact($event)) {
            return;
        }

        $properties = $event->getAction()->getProperties();
        $addTo      = $properties['addToLists'] ?? null;
        $removeFrom = $properties['removeFromLists'] ?? null;

        if (!empty($addTo)) {
            $this->leadModel->addToLists($contact, $addTo);
        }

        if (!empty($removeFrom)) {
            $this->leadModel->removeFromLists($contact, $removeFrom);
        }
    }

    #[AsEventListener(
        event: FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        priority: 2
    )]
    public function onFormSubmitActionChangeTags(SubmissionEvent $event): void
    {
        if (false === $event->checkContext('lead.changetags')) {
            return;
        }

        if (!$contact = $this->getSubmissionContact($event)) {
            return;
        }

        $properties = $event->getAction()->getProperties();
        $addTags    = $properties['add_tags'] ?: [];
        $removeTags = $properties['remove_tags'] ?: [];

        $this->leadModel->modifyTags($contact, $addTags, $removeTags);
    }

    #[AsEventListener(
        event: FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        priority: 3
    )]
    public function onFormSubmitActionAddUtmTags(SubmissionEvent $event): void
    {
        if (false === $event->checkContext('lead.addutmtags')) {
            return;
        }

        if (!$contact = $this->getSubmissionContact($event)) {
            return;
        }

        $queryReferer = [];
        $queryArray   = [];
        $request      = $event->getRequest();

        // An untracked submitter keeps only the campaign UTM tags and the page addresses, as the rest of the request can identify them
        $untracked = $this->ipLookupHelper->isVisitorUntracked();

        parse_str((string) $request->server->get('QUERY_STRING'), $queryArray);
        $httpReferer      = $request->server->get('HTTP_REFERER');
        $refererURL       = $untracked ? $event->getSubmission()->getReferer() : $httpReferer;
        $refererParsedUrl = parse_url((string) $refererURL);

        // The tags come from the page the form was submitted from, as the submission's referer can be the form's return URL instead
        parse_str((string) parse_url((string) $httpReferer, PHP_URL_QUERY), $queryReferer);

        $query = $request->query->all();
        $url   = $request->server->get('REQUEST_URI');

        if ($untracked) {
            $queryArray   = UtmTag::filterCampaignParameters($queryArray);
            $queryReferer = UtmTag::filterCampaignParameters($queryReferer);
            $query        = UtmTag::filterCampaignParameters($query);
            $url          = explode('?', (string) $url, 2)[0];
        }

        $utmValues = new UtmTag();
        $utmValues->setLead($contact);
        $utmValues->setQuery($query);
        $utmValues->setReferer($refererURL);
        $utmValues->setUrl($url);
        $utmValues->setDateAdded(new DateTime());
        $utmValues->setRemoteHost($refererParsedUrl['host'] ?? null);
        $utmValues->setUserAgent($untracked ? null : $request->server->get('HTTP_USER_AGENT'));
        $utmValues->setUtmCampaign($queryArray['utm_campaign'] ?? $queryReferer['utm_campaign'] ?? null);
        $utmValues->setUtmContent($queryArray['utm_content'] ?? $queryReferer['utm_content'] ?? null);
        $utmValues->setUtmMedium($queryArray['utm_medium'] ?? $queryReferer['utm_medium'] ?? null);
        $utmValues->setUtmSource($queryArray['utm_source'] ?? $queryReferer['utm_source'] ?? null);
        $utmValues->setUtmTerm($queryArray['utm_term'] ?? $queryReferer['utm_term'] ?? null);

        if ($utmValues->hasUtmTags()) {
            $this->utmTagRepository->saveEntity($utmValues);
            $this->leadModel->setUtmTags($utmValues->getLead(), $utmValues);
        }
    }

    #[AsEventListener(
        event: FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        priority: 4
    )]
    public function onFormSubmitActionScoreContactsCompanies(SubmissionEvent $event): void
    {
        if (false === $event->checkContext('lead.scorecontactscompanies')) {
            return;
        }

        if (!$contact = $this->getSubmissionContact($event)) {
            return;
        }

        $properties = $event->getActionConfig();

        if (!empty($properties['score'])) {
            $this->leadModel->scoreContactsCompany($contact, $properties['score']);
        }
    }

    #[AsEventListener(
        event: FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        priority: 5
    )]
    public function onFormSubmitActionRemoveFromDoNotContact(SubmissionEvent $event): void
    {
        if (false === $event->checkContext('lead.remove_do_not_contact')) {
            return;
        }

        if ($event->getLead()) {
            $this->doNotContact->removeDncForContact($event->getLead()->getId(), 'email');
        }
    }

    #[AsEventListener(
        event: LeadEvents::LEAD_ON_SEGMENTS_CHANGE,
    )]
    public function onLeadSegmentsChange(SubmissionEvent $event): void
    {
        $properties = $event->getActionConfig();

        $lead       = $this->contactTracker->getContact();
        $addTo      = $properties['addToLists'];
        $removeFrom = $properties['removeFromLists'];

        if (!empty($addTo)) {
            $this->leadModel->addToLists($lead, $addTo);
        }

        if (!empty($removeFrom)) {
            $this->leadModel->removeFromLists($lead, $removeFrom);
        }
    }

    #[AsEventListener(
        event: FormEvents::ON_EXECUTE_SUBMIT_ACTION,
        priority: 5
    )]
    public function onFormSubmitActionUpdateLead(SubmissionEvent $event): void
    {
        if (false === $event->checkContext('lead.updatelead')) {
            return;
        }

        if (!$lead = $this->getSubmissionContact($event)) {
            return;
        }

        $actionValues         = $event->getActionConfig();
        $contactFieldMatches  = $event->getContactFieldMatches();
        $fields               = $lead->getFields(true);

        $mergedValues = array_merge($actionValues, array_filter(
            $contactFieldMatches,
            static fn ($value): bool => '' !== $value && null !== $value
        ));

        $processedValues = [];
        foreach ($mergedValues as $alias => $value) {
            if (isset($fields[$alias]) && 'boolean' === $fields[$alias]['type'] && 0 === $value) {
                // 0 is interpreted as 'don't change the bool field' instead of setting it to false, so we change the field manually in this step
                $lead->addUpdatedField($alias, 0);
            }
            if (is_string($value)) {
                $processedValue = TokenHelper::findLeadTokens($value, $lead->getProfileFields(), true);
                $fieldEntity    = $this->leadFieldModel->getEntityByAlias($alias);

                if ($fieldEntity && ($charLimit = $fieldEntity->getCharLengthLimit()) && mb_strlen($processedValue) > $charLimit) {
                    $processedValue = mb_substr($processedValue, 0, $charLimit);
                }
                $processedValues[$alias] = $processedValue;
            } else {
                $processedValues[$alias] = $value;
            }
        }

        $this->leadModel->setFieldValues($lead, CustomFieldHelper::fieldsValuesTransformer($fields, $processedValues), false);
        $this->leadModel->saveEntity($lead);
    }

    /**
     * A kiosk mode submission without contact fields has no contact, so the actions must not fall back to the contact the device cookie points to.
     */
    private function getSubmissionContact(SubmissionEvent $event): ?Lead
    {
        if (!$event->getSubmission()->getLead()) {
            return null;
        }

        return $this->contactTracker->getContact();
    }
}
