<?php

declare(strict_types=1);

namespace Mautic\AssetBundle\ApiPlatform;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Post;
use ApiPlatform\State\ProcessorInterface;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\CoreBundle\Helper\CoreParametersHelper;
use Symfony\Component\HttpFoundation\Exception\JsonException;
use Symfony\Component\HttpFoundation\Request;

/**
 * @implements ProcessorInterface<Asset, Asset>
 */
final readonly class AssetProcessor implements ProcessorInterface
{
    private const TRACK_DOWNLOADS_FIELD = 'trackDownloads';

    private const JSON_API_FORMAT = 'jsonapi';

    public function __construct(
        private ProcessorInterface $persistProcessor,
        private CoreParametersHelper $coreParametersHelper,
    ) {
    }

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): mixed
    {
        if ($data instanceof Asset && $operation instanceof Post && !$this->requestSetsTrackDownloads($context)) {
            // A new asset starts from the global setting, as in AssetModel::getEntity(), and keeps its own value after that
            $data->setTrackDownloads((bool) $this->coreParametersHelper->get('track_asset_downloads', true));
        }

        return $this->persistProcessor->process($data, $operation, $uriVariables, $context);
    }

    /**
     * The entity alone can't tell a value that was sent from its default, so the request is asked.
     *
     * @param array<string, mixed> $context
     */
    private function requestSetsTrackDownloads(array $context): bool
    {
        $request = $context['request'] ?? null;

        if (!$request instanceof Request) {
            return false;
        }

        try {
            $payload = $request->toArray();
        } catch (JsonException) {
            return false;
        }

        // JSON:API sends the fields under data.attributes, JSON and JSON-LD at the top
        if (self::JSON_API_FORMAT === $request->getContentTypeFormat()) {
            $payload = $payload['data']['attributes'] ?? null;
        }

        return is_array($payload) && array_key_exists(self::TRACK_DOWNLOADS_FIELD, $payload);
    }
}
