<?php

namespace Mautic\EmailBundle\Entity;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\AssetBundle\Entity\Asset;
use Mautic\CategoryBundle\Entity\Category;
use Mautic\CoreBundle\Doctrine\Type\ArrayType;
use Mautic\CoreBundle\Entity\DynamicContentEntityTrait;
use Mautic\CoreBundle\Entity\FormEntity;
use Mautic\CoreBundle\Entity\IdentifierInterface;
use Mautic\CoreBundle\Entity\OptimisticLockInterface;
use Mautic\CoreBundle\Entity\OptimisticLockTrait;
use Mautic\CoreBundle\Entity\TranslationEntityInterface;
use Mautic\CoreBundle\Entity\TranslationEntityTrait;
use Mautic\CoreBundle\Entity\UuidInterface;
use Mautic\CoreBundle\Entity\UuidTrait;
use Mautic\CoreBundle\Entity\VariantEntityInterface;
use Mautic\CoreBundle\Entity\VariantEntityTrait;
use Mautic\CoreBundle\Helper\UrlHelper;
use Mautic\CoreBundle\Validator\EntityEvent;
use Mautic\EmailBundle\Validator\EmailLists;
use Mautic\EmailBundle\Validator\EmailOrEmailTokenList;
use Mautic\EmailBundle\Validator\ScheduleDateRange;
use Mautic\EmailBundle\Validator\TextOnlyDynamicContent;
use Mautic\EmailBundle\Validator\ValidEmailLinks;
use Mautic\FormBundle\Entity\Form;
use Mautic\LeadBundle\Entity\LeadList;
use Mautic\PageBundle\Entity\Page;
use Mautic\ProjectBundle\Entity\ProjectTrait;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Mapping\ClassMetadata;

#[ORM\Entity(repositoryClass: EmailRepository::class)]
#[ORM\Table(name: self::TABLE_NAME)]
#[ORM\Index(name: 'email_archived_at', columns: ['archived_at'])]
#[ORM\HasLifecycleCallbacks]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ApiResource(
    operations: [
        new GetCollection(security: "is_granted('email:emails:viewown')"),
        new Post(security: "is_granted('email:emails:create')"),
        new Get(security: "is_granted('email:emails:viewown', object)"),
        new Put(security: "is_granted('email:emails:editown', object) and not object.isArchived()"),
        new Patch(security: "is_granted('email:emails:editother', object) and not object.isArchived()"),
        new Delete(security: "is_granted('email:emails:deleteown', object) and not object.isArchived()"),
    ],
    normalizationContext: [
        'groups'                  => ['email:read'],
        'swagger_definition_name' => 'Read',
        'api_included'            => ['category', 'asset', 'page', 'translationChildren', 'unsubscribeForm', 'fields', 'actions', 'lists', 'excludedLists', 'preferenceCenter', 'assetAttachments', 'variantChildren'],
    ],
    denormalizationContext: [
        'groups'                  => ['email:write'],
        'swagger_definition_name' => 'Write',
    ]
)]
#[EmailLists]
#[EntityEvent]
#[ScheduleDateRange]
#[ValidEmailLinks]
#[ORM\AssociationOverrides([new ORM\AssociationOverride(
    name: 'projects',
    joinColumns: [new ORM\JoinColumn(name: 'email_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')],
    inverseJoinColumns: [new ORM\JoinColumn(name: 'project_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')],
    joinTable: new ORM\JoinTable(name: 'email_projects_xref'),
)])]
class Email extends FormEntity implements VariantEntityInterface, TranslationEntityInterface, UuidInterface, OptimisticLockInterface, IdentifierInterface
{
    /** @use VariantEntityTrait<Email> */
    use VariantEntityTrait;

    /** @use TranslationEntityTrait<Email> */
    use TranslationEntityTrait;

    use DynamicContentEntityTrait;
    use UuidTrait;
    use ProjectTrait;
    use OptimisticLockTrait;

    public const string ENTITY_NAME = 'email';

    public const int MAX_NAME_SUBJECT_LENGTH = 190;

    public const string TABLE_NAME = 'emails';

    private const string SETTINGS_PREFIX = 'settings_';

    /**
     * @var int|null
     */
    #[Groups(['email:read', 'download:read'])]
    #[ORM\Id]
    #[ORM\Column(type: 'integer', options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    private $id;

    /**
     * @var string
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[NotBlank(message: 'mautic.core.name.required')]
    #[Length(max: self::MAX_NAME_SUBJECT_LENGTH, maxMessage: 'mautic.email.name.length')]
    #[ORM\Column(type: 'string', length: 191)]
    private $name;

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(type: 'text', nullable: true)]
    private $description;

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[NotBlank(message: 'mautic.core.subject.required')]
    #[Length(max: self::MAX_NAME_SUBJECT_LENGTH, maxMessage: 'mautic.email.subject.length')]
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private $subject;

    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'use_owner_as_mailer', type: Types::BOOLEAN, nullable: true)]
    private ?bool $useOwnerAsMailer = null;

    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'send_to_dnc', type: Types::BOOLEAN, options: ['default' => 0])]
    private bool $sendToDnc = false;

    /**
     * With tracking off, the email gets no open pixel and its links aren't turned into tracked links. With it on,
     * the tracking settings in the configuration apply.
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'tracking_enabled', type: Types::BOOLEAN, options: ['default' => true])]
    private bool $trackingEnabled = true;

    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[Length(max: 130, maxMessage: 'mautic.email.preheader_text.length')]
    #[ORM\Column(name: 'preheader_text', type: Types::STRING, length: 191, nullable: true)]
    private ?string $preheaderText = null;

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'from_address', type: Types::STRING, length: 191, nullable: true)]
    private $fromAddress;

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'from_name', type: Types::STRING, length: 191, nullable: true)]
    private $fromName;

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[\Symfony\Component\Validator\Constraints\Email(message: 'mautic.core.email.required')]
    #[ORM\Column(name: 'reply_to_address', type: Types::STRING, length: 191, nullable: true)]
    private $replyToAddress;

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[\Symfony\Component\Validator\Constraints\Email(message: 'mautic.core.email.required')]
    #[ORM\Column(name: 'bcc_address', type: Types::STRING, length: 191, nullable: true)]
    private $bccAddress;

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(type: Types::STRING, length: 191, nullable: true)]
    private $template;

    /**
     * @var array
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(type: ArrayType::ARRAY, nullable: true)]
    private $content = [];

    /**
     * @var array
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'utm_tags', type: ArrayType::ARRAY, nullable: true)]
    private $utmTags = [];

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'plain_text', type: Types::TEXT, nullable: true)]
    private $plainText;

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'custom_html', type: Types::TEXT, nullable: true)]
    private $customHtml;

    /**
     * @var string|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'email_type', type: Types::TEXT, nullable: true)]
    private $emailType = 'template';

    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'publish_up', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $publishUp = null;

    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'publish_down', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $publishDown = null;

    #[ORM\Column(name: 'archived_at', type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $archivedAt = null;

    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'public_preview', type: Types::BOOLEAN, nullable: true)]
    private ?bool $publicPreview = false;

    /**
     * @var int
     */
    #[Groups(['email:read', 'download:read'])]
    #[ORM\Column(name: 'read_count', type: Types::INTEGER)]
    private $readCount = 0;

    /**
     * @var int
     */
    #[Groups(['email:read', 'download:read'])]
    #[ORM\Column(name: 'sent_count', type: Types::INTEGER)]
    private $sentCount = 0;

    /**
     * @var int
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(type: Types::INTEGER)]
    private $revision = 1;

    #[Groups(['email:read', 'email:write'])]
    #[ORM\ManyToOne(targetEntity: Category::class, cascade: ['detach'])]
    #[ORM\JoinColumn(name: 'category_id', onDelete: 'SET NULL')]
    private ?Category $category = null;

    /**
     * @var ArrayCollection<LeadList>
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\ManyToMany(targetEntity: LeadList::class, fetch: 'EXTRA_LAZY', indexBy: 'id')]
    #[ORM\JoinTable(name: 'email_list_xref')]
    #[ORM\JoinColumn(name: 'email_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'leadlist_id', nullable: false, onDelete: 'CASCADE')]
    private $lists;

    /**
     * @var ArrayCollection<LeadList>
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\ManyToMany(targetEntity: LeadList::class, fetch: 'EXTRA_LAZY', indexBy: 'id')]
    #[ORM\JoinTable(name: 'email_list_excluded')]
    #[ORM\JoinColumn(name: 'email_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'leadlist_id', nullable: false, onDelete: 'CASCADE')]
    private $excludedLists;

    /**
     * @var ArrayCollection<Stat>
     */
    #[ORM\OneToMany(targetEntity: Stat::class, mappedBy: 'email', cascade: ['persist'], fetch: 'EXTRA_LAZY', indexBy: 'id')]
    private $stats;

    /**
     * Get's incremented every time an email is sent the same as the sentCount.
     * But unlike sentCount it will be incremented only when the email is a variant.
     * And unlike sentCount it will be cleared when a variant is updated.
     */
    #[Groups(['email:read', 'download:read'])]
    #[ORM\Column(name: 'variant_sent_count', type: Types::INTEGER)]
    private int $variantSentCount = 0;

    /**
     * Get's incremented every time an email is read the same as the readCount.
     * But unlike readCount it will be incremented only when the email is a variant.
     * And unlike readCount it will be cleared when a variant is updated.
     */
    #[Groups(['email:read', 'download:read'])]
    #[ORM\Column(name: 'variant_read_count', type: Types::INTEGER)]
    private int $variantReadCount = 0;

    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\ManyToOne(targetEntity: Form::class)]
    #[ORM\JoinColumn(name: 'unsubscribeform_id', onDelete: 'SET NULL')]
    private ?Form $unsubscribeForm = null;

    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\ManyToOne(targetEntity: Page::class)]
    #[ORM\JoinColumn(name: 'preference_center_id', onDelete: 'SET NULL')]
    private ?Page $preferenceCenter = null;

    /**
     * @var ArrayCollection<Asset>
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\ManyToMany(targetEntity: Asset::class, fetch: 'EXTRA_LAZY')]
    #[ORM\JoinTable(name: 'email_assets_xref')]
    #[ORM\JoinColumn(name: 'email_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'asset_id', nullable: false, onDelete: 'CASCADE')]
    private $assetAttachments;

    /**
     * Used to identify the page for the builder.
     */
    private string|int|null $sessionId = null;

    /**
     * @var array
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(type: Types::JSON)]
    private $headers = [];

    /**
     * @var int
     */
    private $pendingCount = 0;

    /**
     * @var int
     */
    #[Groups(['email:read', 'download:read'])]
    private $queuedCount = 0;

    #[ORM\OneToOne(targetEntity: EmailDraft::class, mappedBy: 'email', cascade: ['all'], fetch: 'EXTRA_LAZY')]
    private ?EmailDraft $draft = null;

    private bool $isCloned = false;

    /**
     * In some use cases, we need to get the original email ID after it's been cloned.
     *
     * @var int
     */
    private $clonedId;

    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(name: 'continue_sending', type: Types::BOOLEAN, options: ['default' => false])]
    private bool $continueSending = false;

    #[Groups(['email:read', 'email:write', 'download:read'])]
    private bool $isDuplicate = false;

    /**
     * @var mixed[]|null
     */
    #[Groups(['email:read', 'email:write', 'download:read'])]
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $settings = null;

    public function __clone()
    {
        $this->isCloned          = true;
        $this->clonedId          = $this->id;
        $this->id                = null;
        $this->sentCount         = 0;
        $this->readCount         = 0;
        $this->revision          = 0;
        $this->variantSentCount  = 0;
        $this->variantReadCount  = 0;
        $this->variantStartDate  = null;
        $this->emailType         = null;
        $this->sessionId         = 'new_'.hash('sha1', uniqid((string) mt_rand()));
        $this->plainText         = null;
        $this->publishUp         = null;
        $this->publishDown       = null;
        $this->archivedAt        = null;
        $this->continueSending   = false;
        $this->clearTranslations();
        $this->clearVariants();
        $this->clearStats();
        $this->setDraft(null);

        parent::__clone();
    }

    public function __construct()
    {
        $this->lists               = new ArrayCollection();
        $this->excludedLists       = new ArrayCollection();
        $this->stats               = new ArrayCollection();
        $this->translationChildren = new ArrayCollection();
        $this->variantChildren     = new ArrayCollection();
        $this->assetAttachments    = new ArrayCollection();
        $this->setDateAdded(new \DateTime());
        $this->setDateModified(new \DateTime());
        $this->initializeProjects();
    }

    public function getArchivedAt(): ?\DateTimeImmutable
    {
        return $this->archivedAt;
    }

    public function setArchivedAt(?\DateTimeImmutable $archivedAt): self
    {
        if (null !== $archivedAt && $this->getIsPublished()) {
            throw new \LogicException('A published email cannot be archived.');
        }

        $previous = $this->archivedAt?->format(\DateTimeInterface::ATOM);
        $next     = $archivedAt?->format(\DateTimeInterface::ATOM);
        if ($previous !== $next) {
            $this->addChange('archivedAt', [$previous, $next]);
        }
        $this->archivedAt = $archivedAt;

        return $this;
    }

    public function isArchived(): bool
    {
        return null !== $this->archivedAt;
    }

    public function setIsPublished($isPublished): static
    {
        if ((bool) $isPublished && $this->isArchived()) {
            throw new \LogicException('An archived email cannot be published.');
        }

        return parent::setIsPublished($isPublished);
    }

    public function clearStats(): void
    {
        $this->stats = new ArrayCollection();
    }

    public static function loadValidatorMetadata(ClassMetadata $metadata): void
    {
        $metadata->addPropertyConstraint(
            'fromAddress',
            new EmailOrEmailTokenList(allowMultiple: false),
        );

        $metadata->addPropertyConstraint('subject', new TextOnlyDynamicContent());

        $metadata->addConstraint(new Callback(
            function (Email $email, ExecutionContextInterface $context): void {
                if ($email->isVariant()) {
                    // Get a summation of weights
                    $parent   = $email->getVariantParent();
                    $children = $parent ? $parent->getVariantChildren() : $email->getVariantChildren();

                    $total = 0;
                    foreach ($children as $child) {
                        $settings = $child->getVariantSettings();
                        $total += (int) $settings['weight'];
                    }

                    if ($total > 100) {
                        $context->buildViolation('mautic.core.variant_weights_invalid')
                            ->atPath('variantSettings[weight]')
                            ->addViolation();
                    }
                }
            },
        ));
    }

    /**
     * Prepares the metadata for API usage.
     */
    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('email')
            ->addListProperties(
                [
                    'id',
                    'name',
                    'subject',
                    'language',
                    'category',
                ]
            )
            ->addProperties(
                [
                    'fromAddress',
                    'fromName',
                    'replyToAddress',
                    'bccAddress',
                    'useOwnerAsMailer',
                    'sendToDnc',
                    'trackingEnabled',
                    'utmTags',
                    'preheaderText',
                    'customHtml',
                    'plainText',
                    'template',
                    'emailType',
                    'publishUp',
                    'publishDown',
                    'publicPreview',
                    'readCount',
                    'sentCount',
                    'revision',
                    'assetAttachments',
                    'variantStartDate',
                    'variantSentCount',
                    'variantReadCount',
                    'variantParent',
                    'variantChildren',
                    'translationParent',
                    'translationChildren',
                    'preferenceCenter',
                    'unsubscribeForm',
                    'dynamicContent',
                    'lists',
                    'headers',
                    'settings',
                ]
            )
            ->build();

        self::addProjectsInLoadApiMetadata($metadata, 'email');
    }

    protected function isChanged($prop, mixed $val): void
    {
        $getter  = 'get'.ucfirst($prop);
        $current = $this->{$getter}();

        if ('variantSettings' == $prop) {
            $tmpValue = [];
            foreach ($this->getSettingsKeys() as $key) {
                if (array_key_exists($key, $val)) {
                    $tmpValue[$key] = $val[$key];
                }
            }
            $val = $tmpValue;
        }

        if ('variantParent' == $prop || 'translationParent' == $prop || 'category' == $prop || 'list' == $prop) {
            /** @var VariantEntityInterface|TranslationEntityInterface|Category|null $current */
            /** @var VariantEntityInterface|TranslationEntityInterface|Category|null $val */
            $currentId = ($current) ? $current->getId() : '';
            $newId     = ($val) ? $val->getId() : null;
            if ($currentId != $newId) {
                $this->changes[$prop] = [$currentId, $newId];
            }
        } else {
            parent::isChanged($prop, $val);
        }
    }

    /**
     * @return string
     */
    public function getName()
    {
        return $this->name;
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
    public function getDescription()
    {
        return $this->description;
    }

    public function setDescription(?string $description): static
    {
        $this->isChanged('description', $description);
        $this->description = $description;

        return $this;
    }

    public function setId(int $id): self
    {
        $this->id = $id;

        return $this;
    }

    /**
     * @return int|null
     */
    public function getId()
    {
        return $this->id;
    }

    public function getCategory(): ?Category
    {
        return $this->category;
    }

    public function setCategory(?Category $category): static
    {
        $this->isChanged('category', $category);
        $this->category = $category;

        return $this;
    }

    public function getContent(): array|string
    {
        return $this->content;
    }

    public function setContent(array|string $content): static
    {
        $this->isChanged('content', $content);
        $this->content = $content;

        return $this;
    }

    public function getUtmTags(): array
    {
        return $this->utmTags;
    }

    public function setUtmTags(array $utmTags): static
    {
        $this->isChanged('utmTags', $utmTags);
        $this->utmTags = $utmTags;

        return $this;
    }

    /**
     * @return int
     */
    public function getReadCount(bool $includeVariants = false)
    {
        return ($includeVariants) ? $this->getAccumulativeVariantCount('getReadCount') : $this->readCount;
    }

    public function setReadCount(?int $readCount): static
    {
        $this->readCount = $readCount;

        return $this;
    }

    public function getIsClone(): bool
    {
        return $this->isCloned;
    }

    public function setIsClone(bool $isCloned): self
    {
        $this->isCloned = $isCloned;

        return $this;
    }

    /**
     * @return int
     */
    public function getRevision()
    {
        return $this->revision;
    }

    public function setRevision(int $revision): static
    {
        $this->revision = $revision;

        return $this;
    }

    public function getSessionId(): string|int|null
    {
        return $this->sessionId;
    }

    public function setSessionId(int|string|null $sessionId): static
    {
        $this->sessionId = $sessionId;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getSubject()
    {
        return $this->subject;
    }

    public function setSubject(?string $subject): static
    {
        $this->isChanged('subject', $subject);
        $this->subject = $subject;

        return $this;
    }

    public function getUseOwnerAsMailer(): ?bool
    {
        return $this->useOwnerAsMailer;
    }

    public function setUseOwnerAsMailer(?bool $useOwnerAsMailer): static
    {
        $this->useOwnerAsMailer = $useOwnerAsMailer;

        return $this;
    }

    public function getSendToDnc(): bool
    {
        return $this->sendToDnc;
    }

    public function getTrackingEnabled(): bool
    {
        return $this->trackingEnabled;
    }

    public function setTrackingEnabled(bool $trackingEnabled): self
    {
        $this->isChanged('trackingEnabled', $trackingEnabled);
        $this->trackingEnabled = $trackingEnabled;

        return $this;
    }

    /**
     * Whether copies of this email are tracked. A translation and an A/B test variant are emails with their own option,
     * but they are sent in place of their parent, so tracking that is off on the parent is off for them too.
     */
    public function allowsTracking(): bool
    {
        $seen    = [];
        $pending = [$this];

        while ($email = array_pop($pending)) {
            if (in_array($email, $seen, true)) {
                continue;
            }

            if (!$email->getTrackingEnabled()) {
                return false;
            }

            $seen[] = $email;

            foreach ([$email->getTranslationParent(), $email->getVariantParent()] as $parent) {
                if ($parent instanceof self) {
                    $pending[] = $parent;
                }
            }
        }

        return true;
    }

    public function setSendToDnc(bool $sendToDnc): self
    {
        $this->isChanged('sendToDnc', $sendToDnc);
        $this->sendToDnc = $sendToDnc;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getFromAddress()
    {
        return $this->fromAddress;
    }

    public function setFromAddress(?string $fromAddress): static
    {
        $this->isChanged('fromAddress', $fromAddress);
        $this->fromAddress = $fromAddress;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getFromName()
    {
        return $this->fromName;
    }

    public function setFromName(?string $fromName): static
    {
        $this->isChanged('fromName', $fromName);
        $this->fromName = $fromName;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getReplyToAddress()
    {
        return $this->replyToAddress;
    }

    public function setReplyToAddress(?string $replyToAddress): static
    {
        $this->isChanged('replyToAddress', $replyToAddress);
        $this->replyToAddress = $replyToAddress;

        return $this;
    }

    public function getPreheaderText(): ?string
    {
        return $this->preheaderText;
    }

    public function setPreheaderText(?string $preheaderText): self
    {
        $this->isChanged('preheaderText', $preheaderText);
        $this->preheaderText = $preheaderText;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getBccAddress()
    {
        return $this->bccAddress;
    }

    public function setBccAddress(?string $bccAddress): static
    {
        $this->isChanged('bccAddress', $bccAddress);
        $this->bccAddress = $bccAddress;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getTemplate()
    {
        return $this->template;
    }

    public function setTemplate(?string $template): static
    {
        $this->isChanged('template', $template);
        $this->template = $template;

        return $this;
    }

    public function getPublishDown(): ?\DateTimeInterface
    {
        if ($this->isSegmentEmail() && !$this->continueSending) {
            return null;
        }

        return $this->publishDown;
    }

    public function setPublishDown(?\DateTimeInterface $publishDown): static
    {
        $this->isChanged('publishDown', $publishDown);
        $this->publishDown = $publishDown;

        return $this;
    }

    public function getPublishUp(): ?\DateTimeInterface
    {
        return $this->publishUp;
    }

    public function setPublishUp(?\DateTimeInterface $publishUp): static
    {
        $this->isChanged('publishUp', $publishUp);
        $this->publishUp = $publishUp;

        return $this;
    }

    /**
     * @return int
     */
    public function getSentCount(bool $includeVariants = false)
    {
        return ($includeVariants) ? $this->getAccumulativeVariantCount('getSentCount') : $this->sentCount;
    }

    public function setSentCount(?int $sentCount): static
    {
        $this->sentCount = $sentCount;

        return $this;
    }

    public function increaseSentCount(): void
    {
        ++$this->sentCount;
    }

    /**
     * @return int
     */
    public function getVariantSentCount(bool $includeVariants = false)
    {
        return ($includeVariants) ? $this->getAccumulativeVariantCount('getVariantSentCount') : $this->variantSentCount;
    }

    public function increaseVariantSentCount(): void
    {
        ++$this->variantSentCount;
    }

    public function setVariantSentCount(int $variantSentCount): static
    {
        $this->variantSentCount = $variantSentCount;

        return $this;
    }

    /**
     * @return Collection<int, LeadList>
     */
    public function getLists(): Collection
    {
        return $this->lists;
    }

    public function addList(LeadList $list): static
    {
        $this->listsChangedAdd('lists', $list->getId());
        $this->lists[] = $list;

        return $this;
    }

    /**
     * Set the lists for this translation.
     */
    public function setLists(array $lists = []): static
    {
        $lists = new ArrayCollection($lists);
        $this->listsChangedSet('lists', $this->getListKeys($lists));
        $this->lists = $lists;

        return $this;
    }

    public function removeList(LeadList $list): void
    {
        $this->listsChangedRemove('lists', $list->getId());
        $this->lists->removeElement($list);
    }

    /**
     * @return Collection<int, LeadList>
     */
    public function getExcludedLists(): Collection
    {
        return $this->excludedLists;
    }

    public function addExcludedList(LeadList $excludedList): void
    {
        $this->listsChangedAdd('excludedLists', $excludedList->getId());
        $this->excludedLists->add($excludedList);
    }

    public function removeExcludedList(LeadList $excludedList): void
    {
        $this->listsChangedRemove('excludedLists', $excludedList->getId());
        $this->excludedLists->removeElement($excludedList);
    }

    /**
     * @return string|null
     */
    public function getPlainText()
    {
        return $this->plainText;
    }

    public function setPlainText(?string $plainText): static
    {
        $this->plainText = $plainText;

        return $this;
    }

    public function isContinueSending(): bool
    {
        return $this->continueSending;
    }

    public function getContinueSending(): bool
    {
        return $this->continueSending;
    }

    public function setContinueSending(bool $continueSending): self
    {
        $this->isChanged('continueSending', $continueSending);
        $this->continueSending = $continueSending;

        return $this;
    }

    public function getVariantReadCount(): int
    {
        return $this->variantReadCount;
    }

    public function setVariantReadCount(int $variantReadCount): static
    {
        $this->variantReadCount = $variantReadCount;

        return $this;
    }

    /**
     * @return Collection<int, Stat>
     */
    public function getStats(): Collection
    {
        return $this->stats;
    }

    /**
     * @return string|null
     */
    public function getCustomHtml()
    {
        return $this->customHtml;
    }

    public function setCustomHtml(?string $customHtml): static
    {
        $this->customHtml = $customHtml;

        return $this;
    }

    public function getUnsubscribeForm(): ?Form
    {
        return $this->unsubscribeForm;
    }

    public function setUnsubscribeForm(?Form $unsubscribeForm = null): static
    {
        $this->unsubscribeForm = $unsubscribeForm;

        return $this;
    }

    public function getPreferenceCenter(): ?Page
    {
        return $this->preferenceCenter;
    }

    public function setPreferenceCenter(?Page $preferenceCenter = null): static
    {
        $this->isChanged('preferenceCenter', $preferenceCenter);
        $this->preferenceCenter = $preferenceCenter;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getEmailType()
    {
        return $this->emailType;
    }

    public function setEmailType(?string $emailType): static
    {
        $this->emailType = $emailType;

        return $this;
    }

    /**
     * Add asset.
     */
    public function addAssetAttachment(Asset $asset): static
    {
        $this->assetAttachments[] = $asset;

        return $this;
    }

    /**
     * Remove asset.
     */
    public function removeAssetAttachment(Asset $asset): void
    {
        $this->assetAttachments->removeElement($asset);
    }

    /**
     * @return Collection<int, Asset>
     */
    public function getAssetAttachments(): Collection
    {
        return $this->assetAttachments;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function setHeaders(array $headers): static
    {
        $this->headers = $headers;

        return $this;
    }

    /**
     * Lifecycle callback to clean URLs in the content.
     */
    #[ORM\PreUpdate]
    #[ORM\PrePersist]
    public function cleanUrlsInContent(): void
    {
        if (is_string($this->plainText)) {
            $this->decodeAmpersands($this->plainText);
        }

        if (is_string($this->customHtml)) {
            $this->decodeAmpersands($this->customHtml);
        }
    }

    /**
     * Check all links in content and decode ampersands.
     */
    private function decodeAmpersands(string &$content): void
    {
        if (preg_match_all('/((https?|ftps?):\/\/)([a-zA-Z0-9-\.{}]*[a-zA-Z0-9=}]*)(\??)([^\s\"\]]+)?/i', $content, $matches)) {
            foreach ($matches[0] as $url) {
                $content = str_replace($url, UrlHelper::decodeAmpersands($url), $content);
            }
        }
    }

    /**
     * Calculate Read Percentage for each Email.
     */
    public function getReadPercentage(bool $includevariants = false): float|int
    {
        if ($this->getSentCount($includevariants) > 0) {
            return round($this->getReadCount($includevariants) / $this->getSentCount($includevariants) * 100, 2);
        }

        return 0;
    }

    public function getPublicPreview(): ?bool
    {
        return $this->publicPreview;
    }

    public function isPublicPreview(): ?bool
    {
        return $this->publicPreview;
    }

    public function setPublicPreview(?bool $publicPreview): static
    {
        $this->isChanged('publicPreview', $publicPreview);
        $this->publicPreview = $publicPreview;

        return $this;
    }

    /**
     * @param int $count
     */
    public function setQueuedCount($count): static
    {
        $this->queuedCount = $count;

        return $this;
    }

    /**
     * @return int
     */
    public function getQueuedCount()
    {
        return $this->queuedCount;
    }

    /**
     * @param int $count
     */
    public function setPendingCount($count): static
    {
        $this->pendingCount = $count;

        return $this;
    }

    /**
     * @return int
     */
    public function getPendingCount()
    {
        return $this->pendingCount;
    }

    public function getClonedId(): ?int
    {
        return $this->clonedId;
    }

    public function isBackgroundSending(): bool
    {
        return $this->isPublished() && $this->publishUp instanceof \DateTimeInterface && ($this->publishUp < new \DateTime());
    }

    public function isSegmentEmail(): bool
    {
        return 'list' === $this->emailType;
    }

    private function listsChangedAdd(string $property, ?int $id): void
    {
        $this->initListChanges($property);
        $this->recordListChanges($property, array_unique(array_merge($this->changes[$property][1], [$id])));
    }

    private function listsChangedRemove(string $property, ?int $id): void
    {
        $this->initListChanges($property);
        $this->recordListChanges($property, array_diff($this->changes[$property][1], [$id]));
    }

    public function getDraft(): ?EmailDraft
    {
        return $this->draft;
    }

    public function setDraft(?EmailDraft $draft): void
    {
        $this->draft = $draft;
    }

    public function hasDraft(): bool
    {
        return null !== $this->draft;
    }

    public function getDraftContent(): ?string
    {
        return $this->draft?->getHtml();
    }

    /**
     * @param mixed[] $ids
     */
    private function listsChangedSet(string $property, array $ids): void
    {
        $this->initListChanges($property);
        $this->recordListChanges($property, $ids);
    }

    private function initListChanges(string $property): void
    {
        if (!isset($this->changes[$property])) {
            $list                     = $this->{$property};
            $current                  = $this->getListKeys($list);
            $this->changes[$property] = [$current, $current];
        }
    }

    /**
     * @param iterable<mixed> $list
     *
     * @return mixed[]
     */
    private function getListKeys(iterable $list): array
    {
        $keys = [];

        foreach ($list as $key => $value) {
            $keys[] = $key;
        }

        return $keys;
    }

    public function waitingToSendTestsEmails(int $totalLeadCountForVariants): bool
    {
        return $this->getVariantSentCount(true) < $totalLeadCountForVariants && !$this->isWinner();
    }

    public function waitingToDetermineWinner(int $totalLeadCountForVariants): bool
    {
        $variantSentCount = $this->getVariantSentCount(true);

        $isWinner = $this->isWinner();

        return $variantSentCount >= $totalLeadCountForVariants && !$isWinner;
    }

    public function increaseVariantCount(): bool
    {
        return $this->isVariant() && !$this->isWinner();
    }

    public function isWinner(): bool
    {
        $variantSettings = $this->getVariantParent() ? $this->getVariantParent()->getVariantSettings() : $this->getVariantSettings();

        return (bool) ($variantSettings['enableAbTest'] ?? false) && 100 === (int) ($variantSettings['totalWeight'] ?? null);
    }

    public function getSendingStatus(): string
    {
        $publishStatus = $this->getPublishStatus();

        switch ($publishStatus) {
            case 'published':
            case 'unpublished':
                if ($this->isSegmentEmail() && $this->getIsPublished()) {
                    if (!$this->continueSending && !$this->pendingCount && $this->getSentCount(true)) {
                        return 'sent';
                    }

                    if ($this->pendingCount) {
                        if (null === $this->getPublishUp()) {
                            return 'ready_to_send';
                        }

                        return 'sending';
                    }
                }
                break;
        }

        return $publishStatus;
    }

    public function shouldCheckForUnpublishEmail(): bool
    {
        if ($this->continueSending) {
            return false;
        }

        if ($this->isEnableAbTest() && !$this->isWinner()) {
            return false;
        }

        return !empty($this->getSentCount(true));
    }

    public function isDuplicate(): bool
    {
        return $this->isDuplicate;
    }

    public function setIsDuplicate(bool $isDuplicate): void
    {
        $this->isDuplicate = $isDuplicate;
    }

    /**
     * @return mixed[]
     */
    public function getSettings(): array
    {
        return $this->settings ?? [];
    }

    /**
     * @param array<mixed> $settings
     */
    public function setSettings(array $settings): self
    {
        $this->isChanged('settings', $settings);
        $this->settings = $settings;

        return $this;
    }

    public function __get(string $name): mixed
    {
        if (!$this->isSettingsKey($name)) {
            return null;
        }

        return $this->getSettings()[$this->translateSettingsKey($name)] ?? null;
    }

    public function __set(string $name, mixed $value): void
    {
        if (!$this->isSettingsKey($name)) {
            return;
        }

        $settings         = $this->getSettings();
        $field            = $this->translateSettingsKey($name);
        $settings[$field] = $value;

        $this->setSettings($settings);
    }

    private function isSettingsKey(string $name): bool
    {
        return str_starts_with($name, self::SETTINGS_PREFIX);
    }

    private function translateSettingsKey(string $name): string
    {
        return str_replace(self::SETTINGS_PREFIX, '', $name);
    }

    /**
     * @param array<int> $ids
     */
    private function recordListChanges(string $property, array $ids): void
    {
        $oldList = array_unique($this->changes[$property][0]);
        sort($oldList);

        $currentList = array_unique($ids);
        sort($currentList);

        if ($oldList !== $currentList) {
            $this->changes[$property][1] = $ids;
        } else {
            unset($this->changes[$property]);
        }
    }
}
