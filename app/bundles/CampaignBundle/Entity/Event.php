<?php

namespace Mautic\CampaignBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\CoreBundle\Doctrine\Mapping\ClassMetadataBuilder;
use Mautic\CoreBundle\Entity\DateAddedTrait;
use Mautic\CoreBundle\Entity\UuidInterface;
use Mautic\CoreBundle\Entity\UuidTrait;
use Mautic\CoreBundle\Validator\ColumnLimits;
use Mautic\CoreBundle\Validator\EntityEvent;
use Mautic\LeadBundle\Entity\Lead as Contact;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Mapping\ClassMetadata;

#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('campaign:campaigns:viewown')"),
        new Post(security: "is_granted('campaign:campaigns:create')"),
        new Get(security: "is_granted('campaign:campaigns:viewown', object)"),
        new Put(security: "is_granted('campaign:campaigns:editown', object)"),
        new Patch(security: "is_granted('campaign:campaigns:editother', object)"),
        new Delete(security: "is_granted('campaign:campaigns:deleteown', object)"),
    ],
    normalizationContext: [
        'groups'                  => ['event:read'],
        'swagger_definition_name' => 'Read',
    ],
    denormalizationContext: [
        'groups'                  => ['event:write'],
        'swagger_definition_name' => 'Write',
    ]
)]
class Event implements ChannelInterface, UuidInterface
{
    use UuidTrait;
    use DateAddedTrait;

    public const TABLE_NAME = 'campaign_events';

    public const ENTITY_NAME = 'campaign_event';

    public const TYPE_DECISION  = 'decision';

    public const TYPE_ACTION    = 'action';

    public const TYPE_CONDITION = 'condition';

    public const PATH_INACTION = 'no';

    public const PATH_ACTION   = 'yes';

    public const TRIGGER_MODE_DATE      = 'date';

    public const TRIGGER_MODE_INTERVAL  = 'interval';

    public const TRIGGER_MODE_IMMEDIATE = 'immediate';

    public const TRIGGER_MODE_OPTIMIZED = 'optimized';

    public const CHANNEL_EMAIL = 'email';

    /**
     * @var int
     */
    #[Groups(['event:read', 'campaign:read'])]
    private $id;

    /**
     * @var string
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $name;

    /**
     * @var string|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $description;

    /**
     * @var string
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $type;

    /**
     * @var string
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $eventType;

    /**
     * @var int
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $order = 0;

    /**
     * @var array
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $properties = [];

    /**
     * @var \DateTimeInterface|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $triggerDate;

    /**
     * @var int|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $triggerInterval = 0;

    /**
     * @var string|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $triggerIntervalUnit;

    /**
     * @var \DateTimeInterface|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $triggerHour;

    /**
     * @var \DateTimeInterface|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $triggerRestrictedStartHour;

    /**
     * @var \DateTimeInterface|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $triggerRestrictedStopHour;

    /**
     * @var array|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $triggerRestrictedDaysOfWeek = [];

    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private ?int $triggerWindow = null;

    /**
     * @var string|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $triggerMode;

    /**
     * @var Campaign
     */
    #[Groups(['event:write'])]
    private $campaign;

    /**
     * @var ArrayCollection<int, Event>
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $children;

    /**
     * @var Event|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $parent;

    /**
     * @var string|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $decisionPath;

    /**
     * @var string|null
     */
    private $tempId;

    /**
     * @var ArrayCollection<int, LeadEventLog>
     */
    private $log;

    /**
     * Used by API to house contact specific logs.
     *
     * @var array
     */
    #[Groups(['event:read', 'event:write'])]
    private $contactLog = [];

    /**
     * @var string|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $channel;

    /**
     * @var string|null
     */
    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private $channelId;

    private array $changes = [];

    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private ?\DateTimeInterface $deleted = null;

    private int $failedCount = 0;

    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private ?Event $redirectEvent = null;

    #[Groups(['event:read', 'event:write', 'campaign:read'])]
    private ?\DateTime $dateLinked = null;

    /**
     * Collection of events that redirect to this event.
     *
     * @var ArrayCollection<int, Event>
     */
    private Collection $redirectingEvents;

    public function __construct(?\DateTime $dateAdded = null)
    {
        $this->log               = new ArrayCollection();
        $this->children          = new ArrayCollection();
        $this->redirectingEvents = new ArrayCollection();

        if ($dateAdded) {
            $this->setDateAdded($dateAdded);
            $this->setDateLinked($dateAdded);
        } else {
            $this->setDateAdded(new \DateTime());
        }
    }

    public function __clone()
    {
        $this->tempId            = null;
        $this->campaign          = null;
        $this->channel           = null;
        $this->channelId         = null;
        $this->redirectEvent     = null;
        $this->redirectingEvents = new ArrayCollection();
    }

    public static function loadMetadata(ORM\ClassMetadata $metadata): void
    {
        $builder = new ClassMetadataBuilder($metadata);

        $builder->setTable(self::TABLE_NAME)
            ->setCustomRepositoryClass(EventRepository::class)
            ->addIndex(['type', 'event_type'], 'campaign_event_search')
            ->addIndex(['event_type'], 'campaign_event_type')
            ->addIndex(['channel', 'channel_id'], 'campaign_event_channel');

        $builder->addIdColumns();

        $builder->createField('type', 'string')
            ->length(50)
            ->build();

        $builder->createField('eventType', 'string')
            ->columnName('event_type')
            ->length(50)
            ->build();

        $builder->createField('order', 'integer')
            ->columnName('event_order')
            ->build();

        $builder->addField('properties', 'array');

        $builder->addNullableField('deleted', 'datetime');

        $builder->createManyToOne('redirectEvent', 'Event')
            ->cascadePersist()
            ->addJoinColumn('redirect_event_id', 'id', true, false, 'SET NULL')
            ->build();

        $builder->createOneToMany('redirectingEvents', 'Event')
            ->mappedBy('redirectEvent')
            ->fetchExtraLazy()
            ->build();

        $builder->createField('triggerDate', 'datetime')
            ->columnName('trigger_date')
            ->nullable()
            ->build();

        $builder->createField('triggerInterval', 'integer')
            ->columnName('trigger_interval')
            ->nullable()
            ->build();

        $builder->createField('triggerIntervalUnit', 'string')
            ->columnName('trigger_interval_unit')
            ->length(1)
            ->nullable()
            ->build();

        $builder->createField('triggerHour', 'time')
            ->columnName('trigger_hour')
            ->nullable()
            ->build();

        $builder->createField('triggerRestrictedStartHour', 'time')
            ->columnName('trigger_restricted_start_hour')
            ->nullable()
            ->build();

        $builder->createField('triggerRestrictedStopHour', 'time')
            ->columnName('trigger_restricted_stop_hour')
            ->nullable()
            ->build();

        $builder->createField('triggerRestrictedDaysOfWeek', 'array')
            ->columnName('trigger_restricted_dow')
            ->nullable()
            ->build();

        $builder->createField('triggerWindow', 'integer')
            ->columnName('trigger_window')
            ->nullable()
            ->build();

        $builder->createField('triggerMode', 'string')
            ->columnName('trigger_mode')
            ->length(10)
            ->nullable()
            ->build();

        $builder->createManyToOne('campaign', 'Campaign')
            ->inversedBy('events')
            ->addJoinColumn('campaign_id', 'id', false, false, 'CASCADE')
            ->isOwnershipParent()
            ->build();

        $builder->createOneToMany('children', 'Event')
            ->setIndexBy('id')
            ->setOrderBy(['order' => 'ASC'])
            ->mappedBy('parent')
            ->build();

        $builder->createManyToOne('parent', 'Event')
            ->inversedBy('children')
            ->cascadePersist()
            ->addJoinColumn('parent_id', 'id')
            ->build();

        $builder->createField('decisionPath', 'string')
            ->columnName('decision_path')
            ->nullable()
            ->build();

        $builder->createField('tempId', 'string')
            ->columnName('temp_id')
            ->nullable()
            ->build();

        $builder->createOneToMany('log', 'LeadEventLog')
            ->mappedBy('event')
            ->cascadePersist()
            ->fetchExtraLazy()
            ->build();

        $builder->createField('channel', 'string')
            ->nullable()
            ->build();

        $builder->createField('channelId', Types::STRING)
            ->columnName('channel_id')
            ->length(64)
            ->nullable()
            ->build();

        $builder->createField('failedCount', 'integer')
            ->columnName('failed_count')
            ->build();

        static::addUuidField($builder);

        $builder->createField('dateAdded', Types::DATETIME_MUTABLE)
            ->columnName('date_added')
            ->option('default', '1970-01-01 00:00:00')
            ->build();

        $builder->createField('dateLinked', Types::DATETIME_MUTABLE)
            ->columnName('date_linked')
            ->nullable()
            ->build();
    }

    /**
     * Prepares the metadata for API usage.
     */
    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('campaignEvent')
            ->addListProperties(
                [
                    'id',
                    'name',
                    'description',
                    'type',
                    'eventType',
                    'channel',
                    'channelId',
                ]
            )
            ->addProperties(
                [
                    'order',
                    'properties',
                    'triggerDate',
                    'triggerInterval',
                    'triggerIntervalUnit',
                    'triggerHour',
                    'triggerRestrictedStartHour',
                    'triggerRestrictedStopHour',
                    'triggerRestrictedDaysOfWeek',
                    'triggerMode',
                    'decisionPath',
                    'channel',
                    'channelId',
                    'parent',
                    'children',
                ]
            )
            ->setMaxDepth(1, 'parent')
            ->setMaxDepth(1, 'children')

            // Add standalone groups
            ->setGroupPrefix('campaignEventStandalone')
             ->addListProperties(
                 [
                     'id',
                     'name',
                     'description',
                     'type',
                     'eventType',
                     'channel',
                     'channelId',
                 ]
             )
             ->addProperties(
                 [
                     'campaign',
                     'order',
                     'properties',
                     'triggerDate',
                     'triggerInterval',
                     'triggerIntervalUnit',
                     'triggerHour',
                     'triggerRestrictedStartHour',
                     'triggerRestrictedStopHour',
                     'triggerRestrictedDaysOfWeek',
                     'triggerMode',
                     'children',
                     'parent',
                     'decisionPath',
                 ]
             )

            // Include logs
            ->setGroupPrefix('campaignEventWithLogs')
            ->addListProperties(
                [
                    'id',
                    'name',
                    'description',
                    'type',
                    'eventType',
                    'contactLog',
                    'triggerDate',
                    'triggerInterval',
                    'triggerIntervalUnit',
                    'triggerHour',
                    'triggerRestrictedStartHour',
                    'triggerRestrictedStopHour',
                    'triggerRestrictedDaysOfWeek',
                    'triggerMode',
                    'decisionPath',
                    'order',
                    'parent',
                    'channel',
                    'channelId',
                ]
            )
            ->addProperties(
                [
                    'campaign',
                ]
            )
             ->build();
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addConstraint(new EntityEvent());
        $metadata->addConstraint(new ColumnLimits());
    }

    /**
     * @param mixed $val
     */
    private function isChanged(string $prop, $val): bool
    {
        $getter  = 'get'.ucfirst($prop);
        $current = $this->{$getter}();
        if ('category' === $prop || 'parent' === $prop || 'redirectEvent' === $prop) {
            $currentId = ($current) ? $current->getId() : '';
            $newId     = ($val) ? $val->getId() : null;
            if ($currentId != $newId) {
                $this->changes[$prop] = [$currentId, $newId];

                return true;
            }
        } elseif ($this->{$prop} != $val) {
            $this->changes[$prop] = [$this->{$prop}, $val];

            return true;
        }

        return false;
    }

    public function getChanges(): array
    {
        return $this->changes;
    }

    /**
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    public function nullId(): void
    {
        $this->id = null;
    }

    /**
     * @param int $order
     */
    public function setOrder($order): static
    {
        $this->isChanged('order', $order);

        $this->order = $order;

        return $this;
    }

    /**
     * @return int
     */
    public function getOrder()
    {
        return $this->order;
    }

    /**
     * @param array $properties
     */
    public function setProperties($properties): static
    {
        $this->isChanged('properties', $properties);

        $this->properties = $properties;

        return $this;
    }

    /**
     * @return array
     */
    public function getProperties()
    {
        return $this->properties;
    }

    public function setCampaign(Campaign $campaign): static
    {
        $this->campaign = $campaign;

        return $this;
    }

    /**
     * @return Campaign
     */
    public function getCampaign()
    {
        return $this->campaign;
    }

    /**
     * @param string $type
     */
    public function setType($type): static
    {
        $this->isChanged('type', $type);
        $this->type = $type;

        return $this;
    }

    /**
     * @return string
     */
    public function getType()
    {
        return $this->type;
    }

    public function convertToArray(): array
    {
        return get_object_vars($this);
    }

    /**
     * @param string $description
     */
    public function setDescription($description): static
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

    /**
     * @param string $name
     */
    public function setName($name): static
    {
        $this->isChanged('name', $name);
        $this->name = $name;

        return $this;
    }

    /**
     * @return string
     */
    public function getName()
    {
        return $this->name;
    }

    public function addLog(LeadEventLog $log): static
    {
        $this->log[] = $log;

        return $this;
    }

    public function removeLog(LeadEventLog $log): void
    {
        $this->log->removeElement($log);
    }

    /**
     * @return Collection
     */
    public function getLog()
    {
        return $this->log;
    }

    /**
     * Get log for a contact and a rotation.
     *
     * @return LeadEventLog|null
     */
    public function getLogByContactAndRotation(Contact $contact, $rotation)
    {
        $criteria = Criteria::create()
            ->where(Criteria::expr()->eq('lead', $contact))
            ->andWhere(Criteria::expr()->eq('rotation', $rotation))
            ->setMaxResults(1);

        $log = $this->log->matching($criteria);

        if (count($log)) {
            return $log->first();
        }

        return null;
    }

    /**
     * Add children.
     */
    public function addChild(self $children): static
    {
        $this->children[] = $children;

        return $this;
    }

    /**
     * Remove children.
     */
    public function removeChild(self $children): void
    {
        $this->children->removeElement($children);
    }

    /**
     * @return ArrayCollection<int,Event>|Collection<(int|string), mixed>
     */
    public function getChildren()
    {
        $criteria = Criteria::create()->where(Criteria::expr()->isNull('deleted'));

        return $this->children->matching($criteria);
    }

    /**
     * @return ArrayCollection<int,Event>
     */
    public function getPositiveChildren()
    {
        $criteria = Criteria::create()->where(Criteria::expr()->eq('decisionPath', self::PATH_ACTION));

        return $this->getChildren()->matching($criteria);
    }

    /**
     * @return ArrayCollection<int,Event>
     */
    public function getNegativeChildren()
    {
        $criteria = Criteria::create()->where(Criteria::expr()->eq('decisionPath', self::PATH_INACTION));

        return $this->getChildren()->matching($criteria);
    }

    /**
     * @param string $type
     *
     * @return ArrayCollection<int,Event>
     */
    public function getChildrenByType($type)
    {
        $criteria = Criteria::create()->where(Criteria::expr()->eq('type', $type));

        return $this->getChildren()->matching($criteria);
    }

    /**
     * @param string $type
     *
     * @return ArrayCollection<int,Event>
     */
    public function getChildrenByEventType($type)
    {
        $criteria = Criteria::create()->where(Criteria::expr()->eq('eventType', $type));

        return $this->getChildren()->matching($criteria);
    }

    public function setParent(?self $parent = null): static
    {
        $isChanged = $this->isChanged('parent', $parent);
        if ($isChanged) {
            $this->setDateLinked(new \DateTime());
        }
        $this->parent = $parent;

        return $this;
    }

    public function removeParent(): void
    {
        $this->isChanged('parent', '');
        $this->setDateLinked(new \DateTime());
        $this->parent = null;
    }

    /**
     * @return ?Event
     */
    public function getParent()
    {
        return $this->parent;
    }

    /**
     * @return \DateTimeInterface|null
     */
    public function getTriggerDate()
    {
        return $this->triggerDate;
    }

    public function setTriggerDate(mixed $triggerDate = 'now'): void
    {
        $triggerDate = $this->convertToDateTime($triggerDate);

        $this->isChanged('triggerDate', $triggerDate);
        $this->triggerDate = $triggerDate;
    }

    /**
     * @return int|null
     */
    public function getTriggerInterval()
    {
        return $this->triggerInterval;
    }

    /**
     * @param int $triggerInterval
     */
    public function setTriggerInterval($triggerInterval): void
    {
        $this->isChanged('triggerInterval', $triggerInterval);
        $this->triggerInterval = $triggerInterval;
    }

    /**
     * @return \DateTimeInterface|null
     */
    public function getTriggerHour()
    {
        return $this->triggerHour;
    }

    /**
     * @param \DateTime|string|array<string,string> $triggerHour
     */
    public function setTriggerHour($triggerHour): static
    {
        $triggerHour = $this->convertToDateTime($triggerHour);
        $this->isChanged('triggerHour', $triggerHour ? $triggerHour->format('H:i') : $triggerHour);
        $this->triggerHour = $triggerHour;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getTriggerIntervalUnit()
    {
        return $this->triggerIntervalUnit;
    }

    /**
     * @param mixed $triggerIntervalUnit
     */
    public function setTriggerIntervalUnit($triggerIntervalUnit): void
    {
        $this->isChanged('triggerIntervalUnit', $triggerIntervalUnit);
        $this->triggerIntervalUnit = $triggerIntervalUnit;
    }

    /**
     * @return string
     */
    public function getEventType()
    {
        return $this->eventType;
    }

    public function setEventType($eventType): static
    {
        $this->isChanged('eventType', $eventType);
        $this->eventType = $eventType;

        return $this;
    }

    public function getTriggerWindow(): ?int
    {
        return $this->triggerWindow;
    }

    public function setTriggerWindow(?int $triggerWindow): self
    {
        $this->triggerWindow = $triggerWindow;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getTriggerMode()
    {
        return $this->triggerMode;
    }

    /**
     * @param mixed $triggerMode
     */
    public function setTriggerMode($triggerMode): void
    {
        $this->isChanged('triggerMode', $triggerMode);
        $this->triggerMode = $triggerMode;
    }

    /**
     * @return string|null
     */
    public function getDecisionPath()
    {
        return $this->decisionPath;
    }

    /**
     * @param mixed $decisionPath
     */
    public function setDecisionPath($decisionPath): void
    {
        $this->isChanged('decisionPath', $decisionPath);
        $this->decisionPath = $decisionPath;
    }

    /**
     * @return string|null
     */
    public function getTempId()
    {
        return $this->tempId;
    }

    /**
     * @param mixed $tempId
     */
    public function setTempId($tempId): void
    {
        $this->isChanged('tempId', $tempId);
        $this->tempId = $tempId;
    }

    /**
     * @return string|null
     */
    public function getChannel()
    {
        return $this->channel;
    }

    /**
     * @param mixed $channel
     */
    public function setChannel($channel): void
    {
        $this->isChanged('channel', $channel);
        $this->channel = $channel;
    }

    /**
     * @return string|null
     */
    public function getChannelId()
    {
        return $this->channelId;
    }

    /**
     * @param string|int $channelId
     */
    public function setChannelId($channelId): void
    {
        $this->isChanged('channelId', $channelId);
        $this->channelId = (string) $channelId;
    }

    /**
     * Used by the API.
     *
     * @return LeadEventLog[]|Collection|static
     */
    public function getContactLog(?Contact $contact = null)
    {
        if ($this->contactLog) {
            return $this->contactLog;
        }

        return $this->log->matching(
            Criteria::create()
                    ->where(
                        Criteria::expr()->eq('lead', $contact)
                    )
        );
    }

    /**
     * Used by the API.
     *
     * @param array $contactLog
     */
    public function setContactLog($contactLog): static
    {
        $this->contactLog = $contactLog;

        return $this;
    }

    /**
     * Used by the API.
     */
    public function addContactLog($contactLog): static
    {
        $this->contactLog[] = $contactLog;

        return $this;
    }

    /**
     * Get the value of triggerRestrictedStartHour.
     *
     * @return \DateTimeInterface|null
     */
    public function getTriggerRestrictedStartHour()
    {
        return $this->triggerRestrictedStartHour;
    }

    /**
     * Set the value of triggerRestrictedStartHour.
     *
     * @param \DateTime|string|array<string,string>|null $triggerRestrictedStartHour
     */
    public function setTriggerRestrictedStartHour($triggerRestrictedStartHour): static
    {
        $triggerRestrictedStartHour = $this->convertToDateTime($triggerRestrictedStartHour);

        $this->isChanged('triggerRestrictedStartHour', $triggerRestrictedStartHour ? $triggerRestrictedStartHour->format('H:i') : $triggerRestrictedStartHour);

        $this->triggerRestrictedStartHour = $triggerRestrictedStartHour;

        return $this;
    }

    /**
     * Get the value of triggerRestrictedStopHour.
     *
     * @return \DateTimeInterface|null
     */
    public function getTriggerRestrictedStopHour()
    {
        return $this->triggerRestrictedStopHour;
    }

    /**
     * Set the value of triggerRestrictedStopHour.
     *
     * @param \DateTime|string|array<string,string>|null $triggerRestrictedStopHour
     */
    public function setTriggerRestrictedStopHour($triggerRestrictedStopHour): static
    {
        $triggerRestrictedStopHour = $this->convertToDateTime($triggerRestrictedStopHour);

        $this->isChanged('triggerRestrictedStopHour', $triggerRestrictedStopHour ? $triggerRestrictedStopHour->format('H:i') : $triggerRestrictedStopHour);

        $this->triggerRestrictedStopHour = $triggerRestrictedStopHour;

        return $this;
    }

    /**
     * Get the value of triggerRestrictedDaysOfWeek.
     */
    public function getTriggerRestrictedDaysOfWeek(): array
    {
        return (array) $this->triggerRestrictedDaysOfWeek;
    }

    /**
     * Set the value of triggerRestrictedDaysOfWeek.
     */
    public function setTriggerRestrictedDaysOfWeek(?array $triggerRestrictedDaysOfWeek = null): static
    {
        $this->triggerRestrictedDaysOfWeek = $triggerRestrictedDaysOfWeek;
        $this->isChanged('triggerRestrictedDaysOfWeek', $triggerRestrictedDaysOfWeek);

        return $this;
    }

    public function setDeleted(mixed $deleted = 'now'): self
    {
        if (is_array($deleted) && array_key_exists('date', $deleted)) {
            $deleted = new \DateTime($deleted['date']);
        } elseif (is_string($deleted)) {
            $deleted = new \DateTime($deleted);
        }

        $this->isChanged('deleted', $deleted);
        $this->deleted = $deleted;

        return $this;
    }

    public function getDeleted(): ?\DateTimeInterface
    {
        return $this->deleted;
    }

    public function isDeleted(): bool
    {
        return null !== $this->deleted;
    }

    public function getFailedCount(): int
    {
        return $this->failedCount;
    }

    private function convertToDateTime(mixed $triggerDate): mixed
    {
        if (empty($triggerDate)) {
            return null;
        }

        if ($triggerDate instanceof \DateTimeInterface) {
            return $triggerDate instanceof \DateTimeImmutable
                ? \DateTime::createFromInterface($triggerDate)
                : clone $triggerDate;
        }

        if (is_array($triggerDate) && array_key_exists('date', $triggerDate)) {
            $timezone = !empty($triggerDate['timezone'])
                ? new \DateTimeZone($triggerDate['timezone'])
                : null;

            return new \DateTime($triggerDate['date'], $timezone);
        }

        if (is_string($triggerDate)) {
            return new \DateTime($triggerDate);
        }

        return $triggerDate;
    }

    public function getDateLinked(): ?\DateTime
    {
        return $this->dateLinked;
    }

    public function setDateLinked(?\DateTime $dateLinked): void
    {
        $this->isChanged('dateLinked', $dateLinked);
        $this->dateLinked = $dateLinked;
    }

    public function setRedirectEvent(?self $redirectEvent = null): self
    {
        $this->isChanged('redirectEvent', $redirectEvent);
        $this->redirectEvent = $redirectEvent;

        return $this;
    }

    public function getRedirectEvent(): ?self
    {
        return $this->redirectEvent;
    }

    public function shouldBeRedirected(): bool
    {
        return $this->isDeleted() && null !== $this->redirectEvent;
    }

    /**
     * Check if this event is used as a redirect target by any other event.
     */
    #[Groups(['event:read', 'campaign:read'])]
    public function isRedirectTarget(): bool
    {
        return $this->redirectingEvents->count() > 0;
    }

    public function getPermissionUser(): mixed
    {
        return $this->campaign->getCreatedBy();
    }
}
