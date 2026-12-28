<?php

namespace Mautic\LeadBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Entity\FormEntity;
use Mautic\CoreBundle\Entity\IdentifierInterface;
use Mautic\CoreBundle\Entity\UuidInterface;
use Mautic\CoreBundle\Entity\UuidTrait;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Form\Validator\Constraints\SegmentInUse;
use Mautic\LeadBundle\Form\Validator\Constraints\UniqueUserAlias;
use Mautic\LeadBundle\Validator\Constraints\RebuildIntervalFitsBuildTime;
use Mautic\LeadBundle\Validator\Constraints\SegmentUsedInCampaigns;
use Mautic\ProjectBundle\Entity\ProjectTrait;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: LeadListRepository::class)]
#[ORM\Table(name: self::TABLE_NAME)]
#[ORM\Index(name: 'lead_list_alias', columns: ['alias'])]
#[ORM\Index(name: 'segment_deleted', columns: ['deleted'])]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ApiResource(
    shortName: 'Segments',
    operations: [
        new GetCollection(uriTemplate: '/segments', security: "is_granted('lead:lists:viewown')"),
        new Post(uriTemplate: '/segments', security: "is_granted('lead:lists:create')"),
        new Get(uriTemplate: '/segments/{id}', security: "is_granted('lead:lists:viewown', object)"),
        new Put(uriTemplate: '/segments/{id}', security: "is_granted('lead:lists:editown', object)"),
        new Patch(uriTemplate: '/segments/{id}', security: "is_granted('lead:lists:editother', object)"),
        new Delete(uriTemplate: '/segments/{id}', security: "is_granted('lead:lists:deleteown', object)"),
    ],
    normalizationContext: [
        'groups'                  => ['segment:read'],
        'swagger_definition_name' => 'Read',
        'api_included'            => ['category'],
    ],
    denormalizationContext: [
        'groups'                  => ['segment:write'],
        'swagger_definition_name' => 'Write',
    ]
)]
#[UniqueUserAlias(field: 'alias', message: 'mautic.lead.list.alias.unique')]
#[SegmentUsedInCampaigns]
#[SegmentInUse]
#[RebuildIntervalFitsBuildTime]
#[ORM\AssociationOverrides([new ORM\AssociationOverride(
    name: 'projects',
    joinColumns: [new ORM\JoinColumn(name: 'leadlist_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')],
    inverseJoinColumns: [new ORM\JoinColumn(name: 'project_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')],
    joinTable: new ORM\JoinTable(name: 'lead_list_projects_xref'),
)])]
class LeadList extends FormEntity implements UuidInterface, IdentifierInterface
{
    use UuidTrait;

    use ProjectTrait;

    public const string TABLE_NAME = 'lead_lists';

    public const string ENTITY_NAME = 'lists';

    public const int MIN_REBUILD_INTERVAL_MINUTES = 15;

    public const int MAX_REBUILD_INTERVAL_MINUTES = 1440;

    public const int REBUILD_INTERVAL_TO_BUILD_TIME_RATIO = 10;

    /**
     * @var int|null
     */
    #[Groups(['segment:read', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Id]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    private $id;

    /**
     * @var string
     */
    #[Groups(['segment:read', 'segment:write', 'campaign:read', 'email:read', 'sms:read'])]
    #[Assert\NotBlank(message: 'mautic.core.name.required')]
    #[ORM\Column(type: 'string', length: 191)]
    private $name;

    /**
     * @var string
     */
    #[Groups(['segment:read', 'segment:write', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Column(name: 'public_name', type: 'string', length: 191)]
    private $publicName;

    #[Groups(['segment:read', 'segment:write', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\ManyToOne(targetEntity: Category::class, cascade: ['detach'])]
    #[ORM\JoinColumn(name: 'category_id', onDelete: 'SET NULL')]
    private ?Category $category = null;

    /**
     * @var string|null
     */
    #[Groups(['segment:read', 'segment:write', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Column(type: 'text', nullable: true)]
    private $description;

    /**
     * @var string
     */
    #[Groups(['segment:read', 'segment:write', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Column(type: 'string', length: 191)]
    private $alias;

    /**
     * @var array
     */
    #[Groups(['segment:read', 'segment:write', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Column(type: 'array')]
    private $filters = [];

    /**
     * @var bool
     */
    #[Groups(['segment:read', 'segment:write', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Column(name: 'is_global', type: 'boolean')]
    private $isGlobal = true;

    /**
     * @var bool
     */
    #[Groups(['segment:read', 'segment:write', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Column(name: 'is_preference_center', type: 'boolean')]
    private $isPreferenceCenter = false;

    /**
     * @var ArrayCollection<ListLead>
     */
    #[ORM\OneToMany(targetEntity: ListLead::class, mappedBy: 'list', fetch: 'EXTRA_LAZY')]
    private $leads;

    #[Groups(['segment:read', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Column(name: 'last_built_date', type: 'datetime', nullable: true)]
    private \DateTime|\DateTimeInterface|null $lastBuiltDate = null;

    #[Groups(['segment:read', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Column(name: 'last_built_time', type: 'float', nullable: true)]
    private ?float $lastBuiltTime = null;

    #[Groups(['segment:read', 'segment:write', 'campaign:read', 'email:read', 'sms:read'])]
    #[Assert\Range(notInRangeMessage: 'mautic.lead.list.rebuild_interval.out_of_range', min: self::MIN_REBUILD_INTERVAL_MINUTES, max: self::MAX_REBUILD_INTERVAL_MINUTES)]
    #[ORM\Column(name: 'rebuild_interval_minutes', type: 'smallint', nullable: true, options: ['unsigned' => true])]
    private ?int $rebuildIntervalMinutes = null;

    #[ORM\Column(name: 'last_rebuild_start_date', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $lastRebuildStartDate = null;

    #[Groups(['segment:read', 'campaign:read', 'email:read', 'sms:read'])]
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $deleted = null;

    public function __construct()
    {
        $this->leads = new ArrayCollection();
        $this->initializeProjects();
    }

    /**
     * Prepares the metadata for API usage.
     */
    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('leadList')
            ->addListProperties(
                [
                    'id',
                    'name',
                    'publicName',
                    'alias',
                    'description',
                    'category',
                ]
            )
            ->addProperties(
                [
                    'filters',
                    'isGlobal',
                    'isPreferenceCenter',
                    'rebuildIntervalMinutes',
                ]
            )
            ->build();

        self::addProjectsInLoadApiMetadata($metadata, 'leadList');
    }

    /**
     * @return int|null
     */
    public function getId()
    {
        return $this->id;
    }

    public function setId(?int $id): void
    {
        $this->id = $id;
    }

    public function setName(?string $name): static
    {
        $this->isChanged('name', $name);
        $this->name = $name;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getName()
    {
        return $this->name;
    }

    public function setDescription(?string $description): static
    {
        $this->isChanged('description', $description);
        $this->description = $description;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getDescription()
    {
        return $this->description;
    }

    public function setCategory(?Category $category = null): self
    {
        $this->isChanged('category', $category);
        $this->category = $category;

        return $this;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    /**
     * @return string|null
     */
    public function getPublicName()
    {
        return $this->publicName;
    }

    public function setPublicName(?string $publicName): static
    {
        $this->isChanged('publicName', $publicName);
        $this->publicName = $publicName;

        return $this;
    }

    /**
     * A change of the filters forgets when the last rebuild started, so the segment is due at once.
     */
    public function setFilters(array $filters): static
    {
        $this->isChanged('filters', $filters);

        if ($this->filters !== $filters) {
            $this->lastRebuildStartDate = null;
        }

        $this->filters = $filters;

        return $this;
    }

    public function getFilters(): array
    {
        if (is_array($this->filters)) {
            return $this->setFirstFilterGlueToAnd($this->addLegacyParams($this->filters)); // @phpstan-ignore method.deprecated
        }

        return $this->filters;
    }

    public function needsRebuild(): bool
    {
        // Manual or unpublished segments never require rebuild
        if (empty($this->getFilters()) || !$this->isPublished()) {
            return false;
        }

        // A segment with filters requires rebuild if it was changed since the last build date, or was never built
        if (null === $this->lastBuiltDate) {
            return true;
        }

        return null !== $this->getDateModified() && $this->getDateModified()->getTimestamp() >= $this->lastBuiltDate->getTimestamp();
    }

    /**
     * A segment without a rebuild interval is always due. One with an interval is due when its filters were changed since
     * its last rebuild started, see setFilters(), or when the interval has passed since then. A rebuild that did not
     * finish is tried again after the shortest interval, or after ten times the last build time when that is longer, so a
     * slow segment that never finishes does not run all day. The time is counted in clock minutes, so a cron run that
     * starts a few seconds earlier than the last one does not skip its turn.
     */
    public function isRebuildDue(\DateTimeInterface $now): bool
    {
        if (null === $this->rebuildIntervalMinutes || null === $this->lastRebuildStartDate) {
            return true;
        }

        $minutesToWait = $this->rebuildIntervalMinutes;

        if (!$this->isLastRebuildFinished()) {
            $minutesForBuildTime = (int) ceil(($this->lastBuiltTime ?? 0.0) * self::REBUILD_INTERVAL_TO_BUILD_TIME_RATIO / 60);
            $minutesToWait       = min($this->rebuildIntervalMinutes, max(self::MIN_REBUILD_INTERVAL_MINUTES, $minutesForBuildTime));
        }

        return intdiv($now->getTimestamp(), 60) - intdiv($this->lastRebuildStartDate->getTimestamp(), 60) >= $minutesToWait;
    }

    /**
     * Only a segment with a rebuild interval stores when its rebuild starts, so the last rebuild of any other segment
     * counts as finished. With an interval, no stored start means that no rebuild has read its current filters yet.
     */
    public function isLastRebuildFinished(): bool
    {
        if (null === $this->lastRebuildStartDate) {
            return null === $this->rebuildIntervalMinutes;
        }

        return null !== $this->lastBuiltDate && $this->lastBuiltDate->getTimestamp() >= $this->lastRebuildStartDate->getTimestamp();
    }

    public function hasFilterTypeOf(string $type): bool
    {
        return array_any($this->getFilters(), fn ($filter): bool => $filter['type'] === $type);
    }

    public function setIsGlobal(bool|int|string|null $isGlobal): static
    {
        $this->isChanged('isGlobal', (bool) $isGlobal);
        $this->isGlobal = (bool) $isGlobal;

        return $this;
    }

    /**
     * @return bool
     */
    public function getIsGlobal()
    {
        return $this->isGlobal;
    }

    /**
     * Proxy function to getIsGlobal().
     *
     * @return bool
     */
    public function isGlobal()
    {
        return $this->isGlobal;
    }

    public function setAlias(?string $alias): static
    {
        $this->isChanged('alias', $alias);
        $this->alias = $alias;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getAlias()
    {
        return $this->alias;
    }

    /**
     * @return Collection<int, ListLead>
     */
    public function getLeads(): Collection
    {
        return $this->leads;
    }

    /**
     * Clone entity with empty contact list.
     */
    public function __clone()
    {
        parent::__clone();

        $this->id    = null;
        $this->leads = new ArrayCollection();
        $this->setIsPublished(false);
        $this->setAlias('');
        $this->lastBuiltDate        = null;
        $this->lastRebuildStartDate = null;
    }

    /**
     * @return bool
     */
    public function getIsPreferenceCenter()
    {
        return $this->isPreferenceCenter;
    }

    public function setIsPreferenceCenter(bool|int|string|null $isPreferenceCenter): void
    {
        $this->isChanged('isPreferenceCenter', (bool) $isPreferenceCenter);
        $this->isPreferenceCenter = (bool) $isPreferenceCenter;
    }

    /**
     * @deprecated remove after several of years.
     *
     * This is needed go keep BC after we moved 'filter' and 'display' params
     * to the 'properties' array.
     *
     * @param mixed[][] $filters
     */
    private function addLegacyParams(array $filters): array
    {
        return array_map(
            function (array $filter): array {
                if (isset($filter['properties']) && $filter['properties'] && array_key_exists('filter', $filter['properties'])) {
                    $filter['filter'] = $filter['properties']['filter'];
                } else {
                    $filter['filter'] ??= null;
                }

                if (isset($filter['properties']) && $filter['properties'] && array_key_exists('display', $filter['properties'])) {
                    $filter['display'] = $filter['properties']['display'];
                } else {
                    $filter['display'] ??= null;
                }

                return $filter;
            },
            $filters
        );
    }

    public function getLastBuiltDate(): ?\DateTimeInterface
    {
        return $this->lastBuiltDate;
    }

    public function setLastBuiltDate(?\DateTime $lastBuiltDate): void
    {
        $this->lastBuiltDate = $lastBuiltDate;
    }

    public function setLastBuiltDateToCurrentDatetime(): void
    {
        $now = new DateTimeHelper()->getUtcDateTime();
        $this->setLastBuiltDate($now);
    }

    public function getLastBuiltTime(): ?float
    {
        return $this->lastBuiltTime;
    }

    public function setLastBuiltTime(?float $lastBuiltTime): void
    {
        $this->lastBuiltTime = $lastBuiltTime;
    }

    public function getRebuildIntervalMinutes(): ?int
    {
        return $this->rebuildIntervalMinutes;
    }

    public function setRebuildIntervalMinutes(?int $rebuildIntervalMinutes): void
    {
        $this->isChanged('rebuildIntervalMinutes', $rebuildIntervalMinutes);
        $this->rebuildIntervalMinutes = $rebuildIntervalMinutes;
    }

    public function getLastRebuildStartDate(): ?\DateTimeInterface
    {
        return $this->lastRebuildStartDate;
    }

    public function setLastRebuildStartDate(?\DateTimeInterface $lastRebuildStartDate): void
    {
        $this->lastRebuildStartDate = $lastRebuildStartDate;
    }

    public function setDeleted(?\DateTimeInterface $deletedDate): void
    {
        $this->deleted = $deletedDate;
    }

    public function getDeleted(): ?\DateTimeInterface
    {
        return $this->deleted;
    }

    /**
     * @param mixed[] $filters
     *
     * @return mixed[]
     */
    private function setFirstFilterGlueToAnd(array $filters): array
    {
        foreach ($filters as &$filter) {
            $filter['glue'] = 'and';
            break;
        }

        return $filters;
    }

    public function isDeleted(): bool
    {
        return null !== $this->deleted;
    }
}
