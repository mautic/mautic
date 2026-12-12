<?php

namespace Mautic\CoreBundle\Twig\Helper;

use Mautic\CoreBundle\Event\CustomButtonEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class ButtonHelper
{
    /**
     * List dropdown actions.
     */
    public const string LOCATION_LIST_ACTIONS = 'list_actions';

    /**
     * Toolbar actions.
     */
    public const string LOCATION_TOOLBAR_ACTIONS = 'toolbar_actions';

    /**
     * Toolbar actions.
     */
    public const string LOCATION_TOOLBAR_BULK_ACTIONS = 'toolbar_bulk_actions';

    /**
     * Page actions.
     */
    public const string LOCATION_PAGE_ACTIONS = 'page_actions';

    /**
     * Navbar actions.
     */
    public const string LOCATION_NAVBAR = 'navbar_actions';

    /**
     * Bulk actions.
     */
    public const string LOCATION_BULK_ACTIONS = 'bulk_actions';

    /**
     * Buttons are displayed in group and/or dropdown depending on button count.
     */
    public const string TYPE_BUTTON_DROPDOWN = 'button-dropdown';

    /**
     * Buttons are displayed in dropdown depending on button count.
     */
    public const string TYPE_DROPDOWN = 'dropdown';

    /**
     * Buttons are grouped together.
     */
    public const string TYPE_GROUP = 'group';

    /**
     * Location of the buttons.
     *
     * @var string
     */
    private $location;

    /**
     * @var string|null
     */
    private $wrapOpeningTag;

    /**
     * @var string|null
     */
    private $wrapClosingTag;

    private string $groupType = self::TYPE_GROUP;

    /**
     * @var string|null
     */
    private $menuLink;

    /**
     * @var array<array<string,mixed>>
     */
    private array $buttons = [];

    private int $buttonCount = 0;

    private bool $buttonsFetched = false;

    private ?Request $request = null;

    /**
     * @var mixed
     */
    private $item;

    private int $listMarker = 3;

    public function __construct(
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
        private readonly EventDispatcherInterface $dispatcher,
    ) {
    }

    /**
     * @param array<array<string,mixed>> $buttons
     */
    public function addButtons(array $buttons): self
    {
        $this->buttonCount += count($buttons);
        $this->buttons = array_merge($this->buttons, $buttons);

        return $this;
    }

    /**
     * @param array<string,mixed> $button
     */
    public function addButton(array $button): self
    {
        $this->buttons[] = $button;
        ++$this->buttonCount;

        return $this;
    }

    /**
     * @param string|null $wrapOpeningTag
     * @param string|null $wrapClosingTag
     */
    public function setWrappingTags($wrapOpeningTag, $wrapClosingTag): self
    {
        $this->wrapOpeningTag = $wrapOpeningTag;
        $this->wrapClosingTag = $wrapClosingTag;

        return $this;
    }

    public function setGroupType(string $groupType): self
    {
        $this->groupType = $groupType;

        return $this;
    }

    /**
     * @param string|null $menuLink
     */
    public function setMenuLink($menuLink): self
    {
        $this->menuLink = $menuLink;

        return $this;
    }

    public function getButtonCount(): int
    {
        return $this->buttonCount;
    }

    public function renderButtons(string $dropdownHtml = '', string $closingDropdownHtml = ''): string
    {
        $this->fetchCustomButtons();
        $this->orderButtons();

        $content              = '';
        $dropdownHtmlAppended = false;
        if ($this->buttons !== []) {
            $buttonCount = 0;

            foreach ($this->buttons as $button) {
                ++$buttonCount;

                $content .= $this->buildButton($button, $buttonCount);

                $nextButton = $buttonCount + 1;
                if (self::TYPE_BUTTON_DROPDOWN === $this->groupType && $nextButton === $this->listMarker && $buttonCount !== $this->buttonCount) {
                    $content .= $dropdownHtml;
                    $dropdownHtmlAppended = true;
                }
            }
        }

        if ($dropdownHtmlAppended) {
            $content .= $closingDropdownHtml;
        }

        return $content;
    }

    /**
     * @return mixed
     */
    public function getLocation()
    {
        return $this->location;
    }

    public function setLocation(?string $location): self
    {
        $this->location = $location;

        return $this;
    }

    /**
     * Reset the buttons.
     *
     * @param string $buttonCount
     */
    public function reset(Request $request, $buttonCount, string $groupType = self::TYPE_GROUP, $item = null): self
    {
        // @escopecz: I think there is a possible bug here
        $this->location       = $buttonCount;
        $this->groupType      = $groupType;
        $this->buttonCount    = 0;
        $this->buttons        = [];
        $this->buttonsFetched = false;
        $this->request        = $request;
        $this->item           = $item;
        $this->listMarker     = 3;
        $this->wrapOpeningTag = null;
        $this->wrapClosingTag = null;

        return $this;
    }

    public function getName(): string
    {
        return 'buttons';
    }

    /**
     * @param array<string,mixed> $button
     */
    private function buildButton(array $button, int $buttonCount = 0): string
    {
        $buttons = '';

        // Wrap links in a <li> tag for dropdowns
        if (self::TYPE_DROPDOWN === $this->groupType || (self::TYPE_BUTTON_DROPDOWN === $this->groupType && $buttonCount >= $this->listMarker)) {
            $this->wrapOpeningTag = "<li>\n";
            $this->wrapClosingTag = "</li>\n";
        }

        $button['attr'] ??= [];

        // Add or remove button classes based on group type
        if (self::TYPE_GROUP === $this->groupType || (self::TYPE_BUTTON_DROPDOWN === $this->groupType && $buttonCount < $this->listMarker)) {
            $this->addButtonClasses($button);
        } elseif (in_array($this->groupType, [self::TYPE_BUTTON_DROPDOWN, self::TYPE_DROPDOWN])) {
            $this->removeButtonClasses($button);
        }

        // Render confirm dialog if required
        if (isset($button['confirm'])) {
            $button['confirm']['btnTextAttr'] = $this->generateTextAttributes($button);
            $buttons .= $this->wrapOpeningTag.$this->twig->render('@MauticCore/Helper/confirm.html.twig', $button['confirm']).
                "{$this->wrapClosingTag}\n";
        } else {
            // Default `data-toggle` for buttons
            if (!isset($button['attr']['data-toggle']) && !isset($button['attr']['data-bs-toggle'])) {
                $button['attr']['data-toggle'] = 'ajax';
            }

            // Generate tooltip and other attributes
            $btnTextAttr = $this->generateTextAttributes($button);
            $tooltip     = $this->generateTooltipAttributes($button);

            // Prepare attributes for the `<a>` tag
            $attr = $this->menuLink;
            foreach ($button['attr'] as $k => $v) {
                $attr .= " {$k}=".'"'.$v.'"';
            }

            // Add aria-label if btnText is set
            if (!empty($button['btnText'])) {
                $attr .= ' aria-label="'.$this->translator->trans($button['btnText']).'"';
            }

            // Create button content without extra wrapping span
            $buttonContent = '';

            // Add icon with aria-hidden and focusable attributes
            if (isset($button['iconClass'])) {
                $iconTooltip = empty($button['btnText']) ? $tooltip : ''; // Attach tooltip to icon only if btnText is absent
                $buttonContent .= '<i class="'.$button['iconClass'].'" aria-hidden="true" focusable="false"'.$iconTooltip.'></i> ';
            }

            // Add btnText if available, with tooltip if no icon exists or if btnText should carry it
            if (!empty($button['btnText'])) {
                $buttonContent .= '<span'.$btnTextAttr.$tooltip.'>'.$this->translator->trans($button['btnText']).'</span>';
            }

            // Build final button structure
            $buttons .= "{$this->wrapOpeningTag}<a{$attr}>{$buttonContent}</a>{$this->wrapClosingTag}\n";
        }

        return $buttons;
    }

    private function fetchCustomButtons(): self
    {
        if (!$this->buttonsFetched && $this->dispatcher->hasListeners(CustomButtonEvent::class)) {
            $event = $this->dispatcher->dispatch(new CustomButtonEvent($this->location, $this->request, $this->buttons, $this->item));
            $this->buttonsFetched = true;
            $this->buttons        = $event->getButtons();
            $this->buttonCount    = count($this->buttons);
        }

        return $this;
    }

    /**
     * Order buttons by priority.
     */
    private function orderButtons(): void
    {
        foreach ($this->buttons as $key => $button) {
            $this->validatePriority($this->buttons[$key]);
        }

        uasort(
            $this->buttons,
            function (array $a, array $b): int {
                $ap = (isset($a['priority']) ? (int) $a['priority'] : 0);
                $bp = (isset($b['priority']) ? (int) $b['priority'] : 0);

                if ($ap === $bp) {
                    $aText = $bText = '';

                    // Sort alphabetically
                    if (isset($a['confirm']) && isset($a['confirm']['btnText'])) {
                        $aText = $a['confirm']['btnText'];
                    } elseif (isset($a['btnText'])) {
                        $aText = $a['btnText'];
                    }

                    if (isset($b['confirm']) && isset($b['confirm']['btnText'])) {
                        $bText = $b['confirm']['btnText'];
                    } elseif (isset($b['btnText'])) {
                        $bText = $b['btnText'];
                    }

                    return strcasecmp($aText, $bText);
                }

                return ($ap > $bp) ? -1 : 1;
            }
        );

        if (self::TYPE_BUTTON_DROPDOWN === $this->groupType) {
            // Find the start of the non-primary buttons
            $counter = 0;
            foreach ($this->buttons as $button) {
                ++$counter;

                if (empty($button['primary'])) {
                    $this->listMarker = $counter;

                    break;
                }
            }

            if ($this->listMarker <= 1 && $this->buttonCount) {
                // Show at least one button
                $this->listMarker = 2;
            }
        }
    }

    /**
     * @param array<string,mixed> $button
     */
    private function validatePriority(array &$button): void
    {
        if (!empty($button['primary'])) {
            if (!isset($button['priority']) || $button['priority'] < 200) {
                $button['priority'] = 215;
            }
        } elseif (!isset($button['priority'])) {
            $button['priority'] = 0;
        }
    }

    /**
     * @param array<string,mixed> $button
     */
    private function generateTextAttributes(array &$button): string
    {
        $btnTextAttr = '';
        if (isset($button['btnTextAttr'])) {
            foreach ($button['btnTextAttr'] as $k => $v) {
                $btnTextAttr .= " {$k}=".'"'.$v.'"';
            }
        }

        if (isset($button['btnTextClass'])) {
            $btnTextAttr .= ' class="'.$button['btnTextClass'].'"';
            unset($button['btnTextClass']);
        }

        return $btnTextAttr;
    }

    /**
     * @param array<string,mixed> $button
     */
    private function generateTooltipAttributes(array $button): string
    {
        $tooltip = '';
        if (isset($button['tooltip'])) {
            $tooltip .= ' data-bs-toggle="tooltip"';
            if (is_array($button['tooltip'])) {
                foreach ($button['tooltip'] as $k => $v) {
                    if ('title' == $k) {
                        $v = $this->translator->trans($v);
                    }
                    $attribute = 'placement' == $k ? 'data-bs-placement' : $k;
                    $tooltip .= " {$attribute}=".'"'.$v.'"';
                }
            } else {
                $tooltip .= ' title="'.$this->translator->trans($button['tooltip']).'" data-bs-placement="left"';
            }
        }

        return $tooltip;
    }

    /**
     * @param array<string,mixed> $button
     */
    private function addMobileResponsiveClasses(array &$button): void
    {
        if (isset($button['confirm'])) {
            $change = &$button['confirm'];
        } else {
            $change = &$button;
        }

        // Default all text to hidden for mobile
        if (isset($change['btnTextClass'])) {
            $change['btnTextClass'] .= ' hidden-xs hidden-sm';
        } else {
            $change['btnTextClass'] = 'hidden-xs hidden-sm';
        }
    }

    /**
     * @param array<string,mixed> $button
     */
    private function addButtonClasses(array &$button): void
    {
        if (isset($button['confirm'])) {
            $addTo = &$button['confirm'];
        } else {
            $addTo = &$button;
        }

        if (!empty($addTo['btnClass'])) {
            $addTo['attr']['class'] = $addTo['btnClass'];
        } elseif (!isset($button['attr']['class'])) {
            // Conditional check for LOCATION_TOOLBAR_BULK_ACTIONS
            if (self::LOCATION_TOOLBAR_BULK_ACTIONS === $this->location) {
                $addTo['attr']['class'] = 'btn btn-primary rounded-0';
                $addTo['attr']['size']  = 'lg';
            } else {
                $addTo['attr']['class'] = 'btn btn-tertiary';
            }
        } elseif (!strstr($addTo['attr']['class'], 'btn-')) {
            $addTo['attr']['class'] .= ' btn btn-ghost';
        }

        if (self::LOCATION_PAGE_ACTIONS == $this->location) {
            $this->addMobileResponsiveClasses($addTo);
        }
    }

    /**
     * @param array<string,mixed> $button
     */
    private function removeButtonClasses(array &$button): void
    {
        if (isset($button['confirm'])) {
            $removeFrom = &$button['confirm'];
        } else {
            $removeFrom = &$button;
        }

        if (!empty($removeFrom['btnClass'])) {
            $removeFrom['attr']['class'] = &$removeFrom['btnClass'];
        } elseif (!isset($removeFrom['attr']['class'])) {
            $removeFrom['attr']['class'] = '';
            $removeFrom['btnClass']      = false;
        }

        $search = [
            'btn-ghost',
            'btn-primary',
            'btn-success',
            'btn-info',
            'btn-warning',
            'btn-danger',
            'btn',
        ];

        $classes = str_replace($search, '', $removeFrom['attr']['class']);

        if (isset($button['confirm'])) {
            $removeFrom['btnClass']      = trim($classes);
            $removeFrom['dropdownClass'] = 'dropdown-item';
            unset($removeFrom['attr']['class']);
        } else {
            $removeFrom['attr']['class'] = trim($classes.' dropdown-item');
        }
    }
}
