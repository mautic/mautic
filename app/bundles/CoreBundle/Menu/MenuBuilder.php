<?php

namespace Mautic\CoreBundle\Menu;

use Knp\Menu\FactoryInterface;
use Knp\Menu\ItemInterface;
use Knp\Menu\Loader\ArrayLoader;
use Knp\Menu\Matcher\MatcherInterface;
use Mautic\CoreBundle\Event\MenuEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class MenuBuilder
{
    /**
     * @var array<string, ItemInterface>
     */
    private array $menus = [];

    public function __construct(
        private readonly FactoryInterface $factory,
        private readonly MatcherInterface $matcher,
        private readonly EventDispatcherInterface $dispatcher,
        private readonly MenuHelper $menuHelper,
    ) {
    }

    /**
     * @param mixed[] $arguments
     *
     * @return mixed
     */
    public function __call(string $name, array $arguments)
    {
        $name = str_replace('Menu', '', $name);

        return $this->buildMenu($name);
    }

    /**
     * Used by breadcrumbs to determine active link.
     *
     * @param string $forRouteUri
     * @param string $forRouteName
     */
    public function getCurrentMenuItem(ItemInterface $menu, $forRouteUri, $forRouteName): ?ItemInterface
    {
        try {
            /** @var ItemInterface $item */
            foreach ($menu as $item) {
                if ('current' == $forRouteUri && $this->matcher->isCurrent($item)) {
                    // current match
                    return $item;
                }
                if ('current' != $forRouteUri && $item->getUri() == $forRouteUri) {
                    // route uri match
                    return $item;
                }
                if (!empty($forRouteName) && $forRouteName == $item->getExtra('routeName')) {
                    // route name match
                    return $item;
                }

                if ($item->getChildren() && $current_child = $this->getCurrentMenuItem($item, $forRouteUri, $forRouteName)) {
                    return $current_child;
                }
            }
        } catch (\Exception) {
            // do nothing
        }

        return null;
    }

    /**
     * @return mixed
     */
    private function buildMenu(string $name)
    {
        if (!isset($this->menus[$name])) {
            $loader = new ArrayLoader($this->factory);

            // dispatch the MENU_BUILD event to retrieve bundle menu items
            $event = new MenuEvent($this->menuHelper, $name);
            $this->dispatcher->dispatch($event);

            $menuItems    = $event->getMenuItems();

            //  Clean menu items: remove dropdown menu entry if empty (need to do it after all events are dispatched)
            foreach ($menuItems['children'] as $key => $item) {
                if (empty($item['route']) && empty($item['uri']) && empty($item['children'])) {
                    unset($menuItems['children'][$key]);
                }
            }

            // KNP Menu explicitly requires a menu name since v3
            if (empty($menuItems['name'])) {
                $menuItems['name'] = $name;
            }
            $this->menus[$name] = $loader->load($menuItems);
        }

        return $this->menus[$name];
    }
}
