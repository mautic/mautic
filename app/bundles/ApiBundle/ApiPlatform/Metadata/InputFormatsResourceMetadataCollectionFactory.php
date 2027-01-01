<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\ApiPlatform\Metadata;

use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;

/**
 * Removes HTML from the formats that the v2 API reads. API Platform takes every configured format for requests and for
 * answers, but it can only answer in HTML, with the page of the documentation.
 */
#[AsDecorator(decorates: 'api_platform.metadata.resource.metadata_collection_factory')]
final readonly class InputFormatsResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public function __construct(
        private ResourceMetadataCollectionFactoryInterface $metadataCollectionFactory,
    ) {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $resources = $this->metadataCollectionFactory->create($resourceClass);

        foreach ($resources as $resource) {
            $operations = $resource->getOperations();
            foreach ($operations ?? [] as $operationName => $operation) {
                $operations->add($operationName, $operation->withInputFormats(array_diff_key($operation->getInputFormats() ?? [], ['html' => true])));
            }
        }

        return $resources;
    }
}
