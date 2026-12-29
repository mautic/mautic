<?php

namespace MauticPlugin\MauticFocusBundle\Model;

use Doctrine\DBAL\Query\QueryBuilder;
use Doctrine\ORM\EntityManagerInterface;
use MatthiasMullie\Minify\JS;
use Mautic\CoreBundle\Helper\Chart\ChartQuery;
use Mautic\CoreBundle\Helper\Chart\LineChart;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Mautic\CoreBundle\Helper\InputHelper;
use Mautic\CoreBundle\Helper\UserHelper;
use Mautic\CoreBundle\Model\FormModel;
use Mautic\CoreBundle\Model\GlobalSearchInterface;
use Mautic\CoreBundle\Security\Permissions\CorePermissions;
use Mautic\CoreBundle\Translation\Translator;
use Mautic\FormBundle\Entity\Form;
use Mautic\FormBundle\Entity\Submission;
use Mautic\FormBundle\ProgressiveProfiling\DisplayManager;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Helper\TokenHelper as LeadTokenHelper;
use Mautic\LeadBundle\Model\FieldModel;
use Mautic\LeadBundle\Tracker\ContactTracker;
use Mautic\PageBundle\Entity\Hit;
use Mautic\PageBundle\Entity\Trackable;
use Mautic\PageBundle\Model\TrackableModel;
use MauticPlugin\MauticFocusBundle\Entity\Focus;
use MauticPlugin\MauticFocusBundle\Entity\FocusRepository;
use MauticPlugin\MauticFocusBundle\Entity\Stat;
use MauticPlugin\MauticFocusBundle\Entity\StatRepository;
use MauticPlugin\MauticFocusBundle\Enum\FocusJsScope;
use MauticPlugin\MauticFocusBundle\Event\FocusTokenReplacementEvent;
use MauticPlugin\MauticFocusBundle\Form\Type\FocusType;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;
use Twig\Runtime\EscaperRuntime;

/**
 * @extends FormModel<Focus>
 */
final class FocusModel extends FormModel implements GlobalSearchInterface
{
    private const array ANONYMOUS_CONTACT_TOKEN_MODIFIERS = ['true', 'datetime', 'date', 'time', 'label'];

    public static function getName(): string
    {
        return 'focus.focus';
    }

    public function __construct(
        private readonly \Mautic\FormBundle\Model\FormModel $formModel,
        private readonly TrackableModel $trackableModel,
        private readonly Environment $twig,
        private readonly FieldModel $leadFieldModel,
        private readonly ContactTracker $contactTracker,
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
     * @param Focus|array<string, mixed> $entity
     * @param string|null                $action
     *
     * @throws NotFoundHttpException
     */
    public function createForm(object|array $entity, $action = null, array $options = []): FormInterface
    {
        if (!$entity instanceof Focus) {
            throw new MethodNotAllowedHttpException(['Focus']);
        }

        if (!empty($action)) {
            $options['action'] = $action;
        }

        return $this->formFactory->create(FocusType::class, $entity, $options);
    }

    public function getRepository(): FocusRepository
    {
        return $this->focusRepository;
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
     */
    public function saveEntity(object $entity, bool $unlock = true): void
    {
        parent::saveEntity($entity, $unlock);
        $this->generateTrackableUrl($entity);
    }

    /**
     * Without the tracking scope, the item shows without tracking and loads it once Mautic tracking is enabled on the page.
     *
     * @param FocusJsScope[] $acceptedScopes
     */
    public function generateJavascript(Focus $focus, bool $isPreview = false, array $acceptedScopes = [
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
        $content         = $this->getContentShownWithoutTracking($focus, $focusArray, $isPreview, $url);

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

        $javascript = new JS($javascript)->minify();

        if ($trackingEnabled) {
            return $javascript;
        }

        $focusContent = str_replace('{focus_form}', $content['form'], $content['focus'], $formReplaced);
        if (!$formReplaced && !empty($content['form'])) {
            // Form token missing so just append the form
            $focusContent .= $content['form'];
        }

        $focusContent = $this->twig->getRuntime(EscaperRuntime::class)->escape($focusContent, 'js');

        return str_replace('{focus_content}', $focusContent, $javascript);
    }

    /**
     * The content as it shows before consent: no contact, but plugins still get the event to replace their own tokens.
     *
     * @param mixed[] $focusArray
     *
     * @return array{focus: string, form: string}
     */
    private function getContentShownWithoutTracking(Focus $focus, array $focusArray, bool $isPreview, string $url): array
    {
        $content    = $this->getContent($focusArray, $isPreview, $url, false);
        $tokenEvent = new FocusTokenReplacementEvent(
            $this->replaceContactTokensWithDefaults(InputHelper::minifyHTML($content['focus'])),
            null,
            ['focus_id' => $focus->getId()]
        );
        $this->dispatcher->dispatch($tokenEvent);

        return [
            'focus' => $tokenEvent->getContent(),
            'form'  => $this->replaceContactTokensWithDefaults(InputHelper::minifyHTML($content['form'])),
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
     * @return string|array{focus: string, form: string}
     */
    public function getContent(array $focus, bool $isPreview = false, string $url = '#', bool $trackingEnabled = true)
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
        $displayManager     = null;
        $viewOnlyFields = null;
        if ($form) {
            $viewOnlyFields = $this->formModel->getCustomComponents()['viewOnlyFields'];
            $displayManager = new DisplayManager($form, !empty($viewOnlyFields) ? $viewOnlyFields : []);
        }
        $formContent        = ($form instanceof Form) ? $this->twig->render(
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
    public static function isLightColor(string $hex, int $level = 200): bool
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
     * @param array<int|string|array<int|string>>|Lead|Submission|null $lead
     */
    public function addStat(Focus $focus, string $type, ?object $data = null, $lead = null): ?Stat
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
                /** @var Hit|Submission $data */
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

    public function getStats(Focus $focus, ?string $unit, \DateTime $dateFrom, \DateTime $dateTo, ?string $dateFormat = null, bool $canViewOthers = true): array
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

    private static function getAnonymousContactTokenValue(string $token): string
    {
        $default = explode('|', $token)[1] ?? '';

        return in_array($default, self::ANONYMOUS_CONTACT_TOKEN_MODIFIERS, true) ? '' : $default;
    }
}
