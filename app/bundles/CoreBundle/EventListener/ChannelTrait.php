<?php

namespace Mautic\CoreBundle\EventListener;

use Mautic\CoreBundle\Factory\ModelFactory;
use Mautic\CoreBundle\Model\AbstractCommonModel;

trait ChannelTrait
{
    /**
     * @var ModelFactory<object>
     */
    protected $modelFactory;

    /**
     * @param ModelFactory<object> $modelFactory
     */
    public function setModelFactory(ModelFactory $modelFactory): void
    {
        $this->modelFactory = $modelFactory;
    }

    protected function getChannelModel(string $channel): ?AbstractCommonModel
    {
        if ($this->modelFactory->hasModel($channel)) {
            return $this->modelFactory->getModel($channel);
        }

        return null;
    }

    protected function getChannelEntity(string $channel, int|string|null $channelId): ?object
    {
        if ($channelModel = $this->getChannelModel($channel)) {
            try {
                return $channelModel->getEntity($channelId);
            } catch (\Exception) {
                // Not found
            }
        }

        return null;
    }

    /**
     * Get the name and/or view URL for a channel entity.
     *
     * @return array{name: mixed, url: string|null}|string|false
     */
    protected function getChannelEntityName(string $channel, int|string|null $channelId, bool $returnWithViewUrl = false): false|array|string
    {
        if (($channelEntity = $this->getChannelEntity($channel, $channelId)) && $channelModel = $this->getChannelModel($channel)) {
            $name = false;
            if (method_exists($channelModel, 'getNameGetter') && method_exists($channelEntity, $channelModel->getNameGetter())) {
                $name = $channelEntity->{$channelModel->getNameGetter()}();
            }

            if ($name && $returnWithViewUrl) {
                $url           = null;
                $baseRouteName = str_replace('.', '_', $channel);
                if (method_exists($channelModel, 'getActionRouteBase')) {
                    $baseRouteName = $channelModel->getActionRouteBase();
                }
                $routeSourceName = 'mautic_'.$baseRouteName.'_action';

                if (null !== $this->router->getRouteCollection()->get($routeSourceName)) {
                    $url = $this->router->generate(
                        $routeSourceName,
                        [
                            'objectAction' => 'view',
                            'objectId'     => $channelId,
                        ]
                    );
                }

                return [
                    'name' => $name,
                    'url'  => $url,
                ];
            }

            return $name;
        }

        return false;
    }
}
