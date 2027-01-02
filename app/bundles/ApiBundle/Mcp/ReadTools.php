<?php

declare(strict_types=1);

namespace Mautic\ApiBundle\Mcp;

use ApiPlatform\Doctrine\Orm\Filter\FreeTextQueryFilter;
use ApiPlatform\Doctrine\Orm\Filter\OrFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Mautic\CampaignBundle\Entity\Campaign;
use Mautic\EmailBundle\Entity\Email;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final readonly class ReadTools
{
    private const array CONTACT = ['id', 'firstname', 'lastname', 'email', 'company', 'points'];

    private const array PAGINATION = [
        'page'  => ['minimum' => 1, 'maximum' => 1_000_000],
        'limit' => ['minimum' => 1, 'maximum' => 50],
    ];

    public function __construct(
        private HttpKernelInterface $kernel,
        private ResourceMetadataCollectionFactoryInterface $metadata,
        private RouterInterface $router,
        private RequestStack $requestStack,
    ) {
    }

    #[McpTool(
        name: 'search_contacts',
        description: 'Find contacts by part of a first name, last name or email. Omit query to browse.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[Schema(properties: self::PAGINATION, additionalProperties: false)]
    public function searchContacts(
        #[Schema(maxLength: 200)]
        string $query = '',
        int $page = 1,
        int $limit = 20,
    ): string {
        return $this->read(Lead::class, self::CONTACT, $page, $limit, trim($query));
    }

    #[McpTool(
        name: 'get_contact',
        description: 'Read one contact by ID, including phone, location and points.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[Schema(additionalProperties: false)]
    public function getContact(#[Schema(minimum: 1)] int $id): string
    {
        return $this->read(Lead::class, [...self::CONTACT, 'phone', 'mobile', 'position', 'city', 'country'], id: $id);
    }

    #[McpTool(
        name: 'list_segments',
        description: 'List contact segments with their IDs, names and aliases.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[Schema(properties: self::PAGINATION, additionalProperties: false)]
    public function listSegments(int $page = 1, int $limit = 20): string
    {
        return $this->read(LeadList::class, ['id', 'name', 'alias', 'isPublished'], $page, $limit);
    }

    #[McpTool(
        name: 'list_campaigns',
        description: 'List campaigns with their publication dates.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[Schema(properties: self::PAGINATION, additionalProperties: false)]
    public function listCampaigns(int $page = 1, int $limit = 20): string
    {
        return $this->read(Campaign::class, ['id', 'name', 'isPublished', 'publishUp', 'publishDown'], $page, $limit);
    }

    #[McpTool(
        name: 'list_emails',
        description: 'List emails with subjects, send counts and read counts.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    #[Schema(properties: self::PAGINATION, additionalProperties: false)]
    public function listEmails(int $page = 1, int $limit = 20): string
    {
        return $this->read(Email::class, ['id', 'name', 'subject', 'sentCount', 'readCount'], $page, $limit);
    }

    /**
     * @param class-string $resource
     * @param list<string> $fields
     */
    private function read(string $resource, array $fields, int $page = 1, int $limit = 20, string $query = '', ?int $id = null): string
    {
        $operation = $this->metadata->create($resource)->getOperation(forceCollection: null === $id, httpOperation: true);
        if ((!$operation instanceof Get && !$operation instanceof GetCollection) || !$operation->getSecurity()) {
            throw new ToolCallException('Read operation unavailable.');
        }

        // Decorate only this request's operation, leaving the public API unchanged.
        $params = [];
        if ($operation instanceof GetCollection) {
            $params['page'] = $page;
            $operation = $operation->withPaginationEnabled(true)->withPaginationItemsPerPage($limit);
            if ('' !== $query) {
                $params['query'] = $query;
                $search = new QueryParameter(
                    key: 'query',
                    filter: new FreeTextQueryFilter(new OrFilter(new PartialSearchFilter())),
                    properties: ['firstname', 'lastname', 'email'],
                );
                $operation = $operation->withParameters(($operation->getParameters() ?? new Parameters())->with('query', $search));
            }
        }

        $url = $this->router->generate((string) $operation->getName(), null === $id ? [] : ['id' => $id]);
        // The router matches paths relative to the installation directory.
        $context = $this->router->getContext();
        $path = substr($url, strlen($context->getBaseUrl()));
        $request = Request::create($path, Request::METHOD_GET, $params, server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_HOST'   => $context->getHost(), // The "trusted_hosts" setting refuses other hosts.
        ]);
        $request->attributes->set('_api_operation', $operation);
        $request->setSession($this->requestStack->getSession());

        try {
            $response = $this->kernel->handle($request, HttpKernelInterface::SUB_REQUEST, false);
        } catch (AccessDeniedException) {
            throw new ToolCallException('Access denied.');
        } catch (NotFoundHttpException) {
            throw new ToolCallException('Not found.');
        }

        if (!$response->isOk()) {
            throw new ToolCallException('Unable to read data.');
        }

        $data = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        $keys = array_flip($fields);
        $select = static fn (array $item): array => array_intersect_key($item, $keys);

        $result = null === $id ? array_map($select, $data) : $select($data);

        return json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
