<?php

namespace MauticPlugin\MauticFocusBundle\Model;

use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\EntityManagerInterface;
use MatthiasMullie\Minify;
use Mautic\CoreBundle\Event\TokenReplacementEvent;
use Mautic\CoreBundle\Helper\Chart\ChartQuery;
use Mautic\CoreBundle\Helper\Chart\LineChart;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\FormModel;
use Mautic\CoreBundle\Model\GlobalSearchInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\ProgressiveProfiling\DisplayManager;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Helper\TokenHelper as LeadTokenHelper;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\PageBundle\Model\TrackableModel;
use MauticPlugin\MauticFocusBundle\Entity\Focus;
use MauticPlugin\MauticFocusBundle\Entity\FocusRepository;
use MauticPlugin\MauticFocusBundle\Entity\Stat;
use MauticPlugin\MauticFocusBundle\Entity\StatRepository;
use MauticPlugin\MauticFocusBundle\Enum\FocusJsScope;
use MauticPlugin\MauticFocusBundle\Event\FocusEvent;
use MauticPlugin\MauticFocusBundle\FocusEvents;
use MauticPlugin\MauticFocusBundle\Form\Type\FocusType;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\EventDispatcher\Event;
use Twig\Environment;
use Twig\Runtime\EscaperRuntime;

/**
 * @extends FormModel<Focus>
 */
class FocusModel extends FormModel implements GlobalSearchInterface
{
    private const ANONYMOUS_CONTACT_TOKEN_MODIFIERS = ['true', 'datetime', 'date', 'time', 'label'];

    public function __construct(
        protected \Mautic\FormBundle\Model\FormModel $formModel,
        protected TrackableModel $trackableModel,
        protected Environment $twig,
        protected FieldModel $leadFieldModel,
        protected ContactTracker $contactTracker,
        EntityManagerInterface $em,
        CorePermissions $security,
        EventDispatcherInterface $dispatcher,
        UrlGeneratorInterface $router,
        Translator $translator,
        UserHelper $userHelper,
        LoggerInterface $mauticLogger,
        CoreParametersHelper $coreParametersHelper,
        private readonly FocusRepository $focusRepository,
        private readonly StatRepository $statRepository,
    ) {
        $this->dispatcher     = $dispatcher;

        parent::__construct($em, $security, $dispatcher, $router, $translator, $userHelper, $mauticLogger, $coreParametersHelper);
    }

    public function getActionRouteBase(): string
    {
        return 'focus';
    }

    public function getPermissionBase(): string
    {
        return 'focus:items';
    }

    /**
     * @param object      $entity
     * @param string|null $action
     * @param array       $options
     *
     * @throws NotFoundHttpException
     */
    public function createForm($entity, FormFactoryInterface $formFactory, $action = null, $options = []): FormInterface
    {
        if (!$entity instanceof Focus) {
            throw new MethodNotAllowedHttpException(['Focus']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $formFactory->create(FocusType::class, $entity, $options);
    }

    public function getRepository(): FocusRepository
    {
        return $this->focusRepository;
    }

    public function getStatRepository(): StatRepository
    {
        return $this->statRepository;
    }

    /**
     * @param int|null $id
     */
    public function getEntity($id = null): ?Focus
    {
        if (null === $id) {
            return new Focus();
        }

        return parent::getEntity($id);
    }

    /**
     * @param Focus $entity
     * @param bool  $unlock
     */
    public function saveEntity($entity, $unlock = true): void
    {
        parent::saveEntity($entity, $unlock);
        $this->generateTrackableUrl($entity);
    }

    /**
     * Without the tracking scope, the item shows without tracking and loads it once Mautic tracking is enabled on the page.
     *
     * @param bool           $isPreview
     * @param FocusJsScope[] $acceptedScopes
     */
    public function generateJavascript(Focus $focus, $isPreview = false, array $acceptedScopes = [
        FocusJsScope::RUNTIME,
        FocusJsScope::DISPLAY,
    ]): string
    {
        // The tracking scope is only asked for on its own, once Mautic tracking is enabled on the page
        $trackingEnabled = in_array(FocusJsScope::TRACKING, $acceptedScopes, true);
        $lead            = $trackingEnabled ? $this->contactTracker->getContact() : null;
        $focusArray      = $focus->toArray();
        $url             = $this->getAnonymousClickUrl($focusArray['properties']['content']['link_url'] ?? '');
        $trackableUrl    = $trackingEnabled ? $this->generateTrackableUrl($focus, $lead) : null;
        $content         = $this->getDisplayContent($focus, $focusArray, (bool) $isPreview, $url);

        $javascript = $this->twig->render(
            '@MauticFocus/Builder/generate.js.twig',
            [
                'focus'            => $focus,
                'preview'          => $isPreview,
                'clickUrl'         => $url,
                'acceptedScopes'   => $acceptedScopes,
                'runtimeEnabled'   => in_array(FocusJsScope::RUNTIME, $acceptedScopes, true),
                'displayEnabled'   => in_array(FocusJsScope::DISPLAY, $acceptedScopes, true),
                'trackingEnabled'  => $trackingEnabled,
                'trackingClickUrl' => $trackableUrl,
                'trackingLinks'    => $trackingEnabled ? $this->getTrackedContentLinks($focus, $content['focus'], $lead) : [],
                'personalizationUrl' => $trackingEnabled && !$isPreview ? $this->router->generate(
                    'mautic_focus_personalization',
                    ['id' => $focus->getId()],
                    UrlGeneratorInterface::ABSOLUTE_URL
                ) : '',
                'trackingPixelUrl' => $this->router->generate(
                    'mautic_focus_pixel',
                    ['id' => $focus->getId()],
                    UrlGeneratorInterface::ABSOLUTE_URL
                ),
                'trackingUrl'     => $this->router->generate(
                    'mautic_focus_generate_tracking',
                    ['id' => $focus->getId()],
                    UrlGeneratorInterface::ABSOLUTE_URL
                ),
            ]
        );

        $javascript = (new Minify\JS($javascript))->minify();

        if ($trackingEnabled) {
            return $javascript;
        }

        $focusContent = $this->twig->getRuntime(EscaperRuntime::class)->escape($this->assembleContent($content), 'js');

        return str_replace('{focus_content}', $focusContent, $javascript);
    }

    public function getPersonalizedContent(Focus $focus, Lead $contact): string
    {
        $focusArray = $focus->toArray();
        $url        = $this->getAnonymousClickUrl($focusArray['properties']['content']['link_url'] ?? '');
        $content    = $this->getDisplayContent($focus, $focusArray, false, $url, $contact);
        $form       = 'form' === $focus->getType() && !empty($focusArray['form']) ? $this->formModel->getEntity($focusArray['form']) : null;
        if ($form instanceof \Mautic\FormBundle\Entity\Form && !$form->getInKioskMode()) {
            $formName = $form->generateFormName("{$form->getName()}_focus", ['_']);
            $this->formModel->populateAutofillForContact($form, $content['form'], $formName, $contact);
        }

        return $this->assembleContent($content);
    }

    /** @param array{focus: string, form: string} $content */
    private function assembleContent(array $content): string
    {
        $html = str_replace('{focus_form}', $content['form'], $content['focus'], $formReplaced);

        return $formReplaced ? $html : $html.$content['form'];
    }

    /**
     * The display markup without tracking pixels or tracked links.
     *
     * @param mixed[] $focusArray
     *
     * @return array{focus: string, form: string}
     */
    private function getDisplayContent(Focus $focus, array $focusArray, bool $isPreview, string $url, ?Lead $contact = null): array
    {
        $content    = $this->getContent($focusArray, $isPreview, $url, false);
        $tokenEvent = new TokenReplacementEvent(
            $this->replaceDisplayContactTokens(InputHelper::minifyHTML($content['focus']), $contact),
            null,
            ['focus_id' => $focus->getId()]
        );
        $this->dispatcher->dispatch($tokenEvent, FocusEvents::TOKEN_REPLACEMENT);

        return [
            'focus' => $tokenEvent->getContent(),
            'form'  => $this->replaceDisplayContactTokens(InputHelper::minifyHTML($content['form']), $contact),
        ];
    }

    /**
     * The links in the content, which the tracking script swaps for their tracked URL once tracking is enabled.
     *
     * @return array<string, string> The URL as it shows in the content => its tracked URL
     */
    private function getTrackedContentLinks(Focus $focus, string $content, ?Lead $lead): array
    {
        [, $trackables] = $this->trackableModel->parseContentForTrackables($content, [], 'focus', $focus->getId());
        $links          = [];

        foreach ($trackables as $trackable) {
            if (!$trackable instanceof Trackable) {
                continue;
            }

            $links[$trackable->getRedirect()->getUrl()] = $this->trackableModel->generateTrackableUrl(
                $trackable,
                [
                    'channel' => ['focus', $focus->getId()],
                    'lead'    => $lead?->getId(),
                ],
                false,
                $focus->getUtmTags()
            );
        }

        return $links;
    }

    /**
     * @param bool   $isPreview
     * @param string $url
     *
     * @return array
     */
    public function getContent(array $focus, $isPreview = false, $url = '#', bool $trackingEnabled = true)
    {
        $form = (!empty($focus['form']) && 'form' === $focus['type']) ? $this->formModel->getEntity($focus['form']) : null;

        if (isset($focus['html_mode'])) {
            $htmlMode = $focus['htmlMode'] = $focus['html_mode'];
        } elseif (isset($focus['htmlMode'])) {
            $htmlMode = $focus['htmlMode'];
        } else {
            $htmlMode = 'basic';
        }

        if (isset($focus[$htmlMode])) {
            $focus[$htmlMode] = htmlspecialchars_decode($focus[$htmlMode]);
        }

        $content = $this->twig->render(
            '@MauticFocus/Builder/content.html.twig',
            [
                'focus'    => $focus,
                'preview'  => $isPreview,
                'htmlMode' => $htmlMode,
                'clickUrl' => $url,
                'trackingEnabled' => $trackingEnabled,
            ]
        );

        // Form has to be generated outside of the content or else the form src
        // will be converted to clickables
        $fields             = $form ? $form->getFields()->toArray() : [];
        [$pages, $lastPage] = $this->formModel->getPages($fields);
        $displayManager     = $viewOnlyFields = null;
        if ($form) {
            $viewOnlyFields = $this->formModel->getCustomComponents()['viewOnlyFields'];
            $displayManager = new DisplayManager($form, !empty($viewOnlyFields) ? $viewOnlyFields : []);
        }
        $formContent        = ($form instanceof \Mautic\FormBundle\Entity\Form) ? $this->twig->render(
            '@MauticFocus/Builder/form.html.twig',
            [
                'form'           => $form,
                'pages'          => $pages,
                'lastPage'       => $lastPage,
                'style'          => $focus['style'],
                'focusId'        => $focus['id'],
                'preview'        => $isPreview,
                'contactFields'  => $this->leadFieldModel->getFieldListWithProperties(),
                'companyFields'  => $this->leadFieldModel->getFieldListWithProperties('company'),
                'viewOnlyFields' => $viewOnlyFields,
                'displayManager' => $displayManager,
                'trackingEnabled' => $trackingEnabled,
            ]
        ) : '';

        if ($form && $trackingEnabled) {
            $formName = $form->generateFormName("{$form->getName()}_focus", ['_']);
            $this->formModel->populateValuesWithLead($form, $formContent, $formName);
        }

        if ($isPreview) {
            $content = str_replace('{focus_form}', $formContent, $content, $formReplaced);
            if (!$formReplaced && !empty($formContent)) {
                $content .= $formContent;
            }

            return $content;
        }

        return [
            'focus' => $content,
            'form'  => $formContent,
        ];
    }

    /**
     * Get whether the color is light or dark.
     */
    public static function isLightColor($hex, $level = 200): bool
    {
        $hex = str_replace('#', '', $hex);
        $r   = hexdec(substr($hex, 0, 2));
        $g   = hexdec(substr($hex, 2, 2));
        $b   = hexdec(substr($hex, 4, 2));

        $compareWith = ((($r * 299) + ($g * 587) + ($b * 114)) / 1000);

        return $compareWith >= $level;
    }

    /**
     * Add a stat entry.
     *
     * @param mixed                                                    $type
     * @param mixed                                                    $data
     * @param array<int|string|array<int|string>>|Lead|Submission|null $lead
     */
    public function addStat(Focus $focus, $type, $data = null, $lead = null): ?Stat
    {
        if (empty($lead)) {
            return null;
        }

        if ($lead instanceof Lead && !$lead->getId()) {
            return null;
        }

        if (is_array($lead)) {
            if (empty($lead['id'])) {
                return null;
            }

            $lead = $this->em->getReference(Lead::class, $lead['id']);
        }

        switch ($type) {
            case Stat::TYPE_FORM:
            case Stat::TYPE_CLICK:
                /** @var \Mautic\PageBundle\Entity\Hit|Submission $data */
                $typeId = $data->getId();
                break;
            case Stat::TYPE_NOTIFICATION:
                $typeId = null;
                break;
        }

        $stat = new Stat();
        $stat->setFocus($focus)
            ->setDateAdded(new \DateTime())
            ->setType($type)
            ->setTypeId($typeId)
            ->setLead($lead);

        $this->statRepository->saveEntity($stat);

        return $stat;
    }

    /**
     * @throws MethodNotAllowedHttpException
     */
    protected function dispatchEvent($action, &$entity, $isNew = false, ?Event $event = null): ?Event
    {
        if (!$entity instanceof Focus) {
            throw new MethodNotAllowedHttpException(['Focus']);
        }

        switch ($action) {
            case 'pre_save':
                $name = FocusEvents::PRE_SAVE;
                break;
            case 'post_save':
                $name = FocusEvents::POST_SAVE;
                break;
            case 'pre_delete':
                $name = FocusEvents::PRE_DELETE;
                break;
            case 'post_delete':
                $name = FocusEvents::POST_DELETE;
                break;
            default:
                return null;
        }

        if ($this->dispatcher->hasListeners($name)) {
            if (!$event instanceof Event) {
                $event = new FocusEvent($entity, $isNew);
                $event->setEntityManager($this->em);
            }

            $this->dispatcher->dispatch($event, $name);

            return $event;
        }

        return null;
    }

    /**
     * @param bool $canViewOthers
     */
    public function getStats(Focus $focus, $unit, \DateTime $dateFrom, \DateTime $dateTo, $dateFormat = null, $canViewOthers = true): array
    {
        $chart = new LineChart($unit, $dateFrom, $dateTo, $dateFormat);
        $query = new ChartQuery($this->em->getConnection(), $dateFrom, $dateTo, $unit);

        $q = $query->prepareTimeDataQuery('focus_stats', 'date_added', ['type' => Stat::TYPE_NOTIFICATION, 'focus_id' => $focus->getId()]);
        if (!$canViewOthers) {
            $this->limitQueryToCreator($q);
        }
        $data = $query->loadAndBuildTimeData($q);
        $chart->setDataset($this->translator->trans('mautic.focus.graph.views'), $data);

        if ('notification' != $focus->getType()) {
            if ('link' == $focus->getType()) {
                $q = $query->prepareTimeDataQuery('focus_stats', 'date_added', ['type' => Stat::TYPE_CLICK, 'focus_id' => $focus->getId()]);
                if (!$canViewOthers) {
                    $this->limitQueryToCreator($q);
                }
                $data = $query->loadAndBuildTimeData($q);
                $chart->setDataset($this->translator->trans('mautic.focus.graph.clicks'), $data);
            } else {
                $q = $query->prepareTimeDataQuery('focus_stats', 'date_added', ['type' => Stat::TYPE_FORM, 'focus_id' => $focus->getId()]);
                if (!$canViewOthers) {
                    $this->limitQueryToCreator($q);
                }
                $data = $query->loadAndBuildTimeData($q);
                $chart->setDataset($this->translator->trans('mautic.focus.graph.submissions'), $data);
            }
        }

        return $chart->render();
    }

    /**
     * Joins the email table and limits created_by to currently logged in user.
     */
    public function limitQueryToCreator(QueryBuilder $q): void
    {
        $q->join('t', MAUTIC_TABLE_PREFIX.'focus', 'm', 'e.id = t.focus_id')
            ->andWhere('m.created_by = :userId')
            ->setParameter('userId', $this->userHelper->getUser()->getId());
    }

    public function getViewsCount(Focus $focus): int
    {
        return $this->statRepository->getViewsCount($focus->getId());
    }

    public function getUniqueViewsCount(Focus $focus): int
    {
        return $this->statRepository->getUniqueViewsCount($focus->getId());
    }

    public function getClickThroughCount(Focus $focus): int
    {
        return $this->statRepository->getClickThroughCount($focus->getId());
    }

    private function generateTrackableUrl(Focus $focus, ?Lead $lead = null): ?string
    {
        $focusArray = $focus->toArray();

        if ('link' != $focusArray['type'] || !($linkUrl = $focusArray['properties']['content']['link_url'])) {
            return null;
        }

        return $this->trackableModel->generateTrackableUrl(
            $this->trackableModel->getTrackableByUrl($linkUrl, 'focus', $focus->getId()),
            [
                'channel' => ['focus', $focus->getId()],
                'lead'    => $lead ? $lead->getId() : null,
            ],
            false,
            $focus->getUtmTags()
        );
    }

    private function getAnonymousClickUrl(string $url): string
    {
        if (preg_match_all(LeadTokenHelper::REGEX, $url, $matches)) {
            foreach ($matches[3] as $token) {
                $default = self::getAnonymousContactTokenValue($token);
                if ('' === $default) {
                    return '#';
                }
            }
        }

        return $this->replaceContactTokensWithDefaults($url);
    }

    private function replaceContactTokensWithDefaults(string $content): string
    {
        return preg_replace_callback(
            LeadTokenHelper::REGEX,
            static fn (array $matches): string => self::getAnonymousContactTokenValue($matches[3]),
            $content
        );
    }

    private function replaceDisplayContactTokens(string $content, ?Lead $contact): string
    {
        if (null === $contact) {
            return $this->replaceContactTokensWithDefaults($content);
        }

        $tokens = LeadTokenHelper::findLeadTokens($content, $contact->getProfileFields());

        return preg_replace_callback(
            LeadTokenHelper::REGEX,
            static function (array $matches) use ($tokens): string {
                $value = $tokens[$matches[0]] ?? '';
                if (!is_scalar($value) || '' === $value) {
                    return self::getAnonymousContactTokenValue($matches[3]);
                }

                return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            },
            $content
        );
    }

    private static function getAnonymousContactTokenValue(string $token): string
    {
        $default = explode('|', $token)[1] ?? '';

        return in_array($default, self::ANONYMOUS_CONTACT_TOKEN_MODIFIERS, true) ? '' : $default;
    }
}
