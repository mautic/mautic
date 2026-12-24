<?php

namespace Mautic\EmailBundle\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Entity\LeadList;

#[ORM\Entity(repositoryClass: StatRepository::class)]
#[ORM\Table(name: self::TABLE_NAME)]
#[ORM\Index(name: 'stat_email_search', columns: ['email_id', 'lead_id'])]
#[ORM\Index(name: 'stat_email_search2', columns: ['lead_id', 'email_id'])]
#[ORM\Index(name: 'stat_email_failed_search', columns: ['is_failed'])]
#[ORM\Index(name: 'is_read_date_sent', columns: ['is_read', 'date_sent'])]
#[ORM\Index(name: 'stat_email_hash_search', columns: ['tracking_hash'])]
#[ORM\Index(name: 'stat_email_source_search', columns: ['source', 'source_id'])]
#[ORM\Index(name: 'email_date_sent', columns: ['date_sent'])]
#[ORM\Index(name: 'email_date_read_lead', columns: ['date_read', 'lead_id'])]
#[ORM\Index(name: 'stat_email_lead_id_date_sent', columns: ['lead_id', 'date_sent'])]
#[ORM\Index(name: 'stat_email_email_id_is_read', columns: ['email_id', 'is_read'])]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
class Stat
{
    /**
     * @var int Limit number of stored 'openDetails'
     */
    public const int MAX_OPEN_DETAILS = 1000;

    public const string TABLE_NAME = 'email_stats';

    public const string UNTRACKED_HASH_PREFIX = 'untracked-';

    #[ORM\Id]
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    private int|string|null $id = null;

    #[ORM\ManyToOne(targetEntity: Email::class, inversedBy: 'stats')]
    #[ORM\JoinColumn(name: 'email_id', onDelete: 'SET NULL')]
    private ?Email $email = null;

    #[ORM\ManyToOne(targetEntity: Lead::class)]
    #[ORM\JoinColumn(name: 'lead_id', onDelete: 'SET NULL')]
    private ?Lead $lead = null;

    /**
     * @var string
     */
    #[ORM\Column(name: 'email_address', type: 'string', length: 191)]
    private $emailAddress;

    #[ORM\ManyToOne(targetEntity: LeadList::class)]
    #[ORM\JoinColumn(name: 'list_id', onDelete: 'SET NULL')]
    private ?LeadList $list = null;

    #[ORM\ManyToOne(targetEntity: IpAddress::class, cascade: ['persist', 'detach'])]
    #[ORM\JoinColumn(name: 'ip_id', onDelete: 'SET NULL')]
    private ?IpAddress $ipAddress = null;

    #[ORM\Column(name: 'date_sent', type: 'datetime')]
    private ?\DateTimeInterface $dateSent = null;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'is_read', type: 'boolean')]
    private $isRead = false;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'is_failed', type: 'boolean')]
    private $isFailed = false;

    /**
     * @var bool
     */
    #[ORM\Column(name: 'viewed_in_browser', type: 'boolean')]
    private $viewedInBrowser = false;

    #[ORM\Column(name: 'date_read', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $dateRead = null;

    /**
     * @var string|null
     */
    #[ORM\Column(name: 'tracking_hash', type: 'string', length: 191, nullable: true)]
    private $trackingHash;

    /**
     * @var int|null
     */
    #[ORM\Column(name: 'retry_count', type: 'integer', nullable: true)]
    private $retryCount = 0;

    /**
     * @var string|null
     */
    #[ORM\Column(type: 'string', length: 191, nullable: true)]
    private $source;

    /**
     * @var int|null
     */
    #[ORM\Column(name: 'source_id', type: 'integer', nullable: true)]
    private $sourceId;

    /**
     * Legacy token storage: setTokens() leaves it null and the cleanup sets it to null.
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: 'array', nullable: true)]
    private $tokens = [];

    #[ORM\ManyToOne(targetEntity: Copy::class)]
    #[ORM\JoinColumn(name: 'copy_id', onDelete: 'SET NULL')]
    private ?Copy $storedCopy = null;

    /**
     * @var int|null
     */
    #[ORM\Column(name: 'open_count', type: 'integer', nullable: true)]
    private $openCount = 0;

    #[ORM\Column(name: 'last_opened', type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $lastOpened = null;

    /**
     * @var array
     */
    #[ORM\Column(name: 'open_details', type: 'array', nullable: true)]
    private $openDetails = [];

    /**
     * @var ArrayCollection|EmailReply[]
     */
    #[ORM\OneToMany(targetEntity: EmailReply::class, mappedBy: 'stat', cascade: ['all'], fetch: 'EXTRA_LAZY')]
    private $replies;

    // An inverse to-one cannot load lazily, so it is joined into the stat's own query
    #[ORM\OneToOne(targetEntity: StatData::class, mappedBy: 'stat', cascade: ['persist', 'detach'], fetch: 'EAGER')]
    private ?StatData $data = null;

    /**
     * @var array<string,mixed[]>
     */
    private array $changes = [];

    public function __construct()
    {
        $this->replies = new ArrayCollection();
    }

    /**
     * Prepares the metadata for API usage.
     */
    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('stat')
            ->addProperties(
                [
                    'id',
                    'emailAddress',
                    'ipAddress',
                    'dateSent',
                    'isRead',
                    'isFailed',
                    'dateRead',
                    'retryCount',
                    'source',
                    'openCount',
                    'lastOpened',
                    'sourceId',
                    'trackingHash',
                    'viewedInBrowser',
                    'lead',
                    'email',
                ]
            )
            ->build();
    }

    public function getDateRead(): ?\DateTimeInterface
    {
        return $this->dateRead;
    }

    public function setDateRead(?\DateTimeInterface $dateRead): void
    {
        $dateRead = $this->toDateTime($dateRead);
        $this->addChange('dateRead', $this->dateRead, $dateRead);
        $this->dateRead = $dateRead;
    }

    public function getDateSent(): ?\DateTimeInterface
    {
        return $this->dateSent;
    }

    public function setDateSent(?\DateTimeInterface $dateSent): void
    {
        $dateSent = $this->toDateTime($dateSent);
        $this->addChange('dateSent', $this->dateSent, $dateSent);
        $this->dateSent = $dateSent;

        // The data row's date_sent must match the stat's
        if ($this->data && $dateSent) {
            $this->data->setDateSent($dateSent);
        }
    }

    public function getEmail(): ?Email
    {
        return $this->email;
    }

    public function setEmail(?Email $email = null): void
    {
        $this->email = $email;
    }

    /**
     * The id is a bigint, so it comes back as int within PHP's integer range and as
     * string beyond it - the union DBAL's BigIntType itself returns. DBAL 3 always gave
     * a string; normalising back to one here would hide which of the two it is.
     */
    public function getId(): int|string|null
    {
        return $this->id;
    }

    public function getIpAddress(): ?IpAddress
    {
        return $this->ipAddress;
    }

    public function setIpAddress(?IpAddress $ip): void
    {
        $this->ipAddress = $ip;
    }

    /**
     * @return bool
     */
    public function getIsRead()
    {
        return $this->isRead;
    }

    /**
     * @return bool
     */
    public function isRead()
    {
        return $this->isRead;
    }

    public function setIsRead(bool $isRead): void
    {
        $this->addChange('isRead', $this->isRead, $isRead);
        $this->isRead = $isRead;
    }

    public function getLead(): ?Lead
    {
        return $this->lead;
    }

    public function setLead(?Lead $lead = null): void
    {
        $this->lead = $lead;
    }

    /**
     * @return string|null
     */
    public function getTrackingHash()
    {
        return $this->trackingHash;
    }

    public function setTrackingHash(?string $trackingHash): void
    {
        $this->trackingHash = $trackingHash;
    }

    public function getList(): ?LeadList
    {
        return $this->list;
    }

    public function setList(?LeadList $list): void
    {
        $this->list = $list;
    }

    /**
     * @return int
     */
    public function getRetryCount()
    {
        return $this->retryCount;
    }

    public function setRetryCount(?int $retryCount): void
    {
        $this->addChange('retryCount', $this->retryCount, $retryCount);
        $this->retryCount = $retryCount;
    }

    /**
     * Increase the retry count.
     */
    public function upRetryCount(): void
    {
        $this->addChange('retryCount', $this->retryCount, $this->retryCount + 1);
        ++$this->retryCount;
    }

    /**
     * @return bool
     */
    public function getIsFailed()
    {
        return $this->isFailed;
    }

    public function setIsFailed(bool $isFailed): void
    {
        $this->addChange('isFailed', $this->isFailed, $isFailed);
        $this->isFailed = $isFailed;
    }

    /**
     * @return bool
     */
    public function isFailed()
    {
        return $this->isFailed;
    }

    /**
     * @return string|null
     */
    public function getEmailAddress()
    {
        return $this->emailAddress;
    }

    public function setEmailAddress(?string $emailAddress): void
    {
        $this->addChange('emailAddress', $this->emailAddress, $emailAddress);
        $this->emailAddress = $emailAddress;
    }

    /**
     * @return bool
     */
    public function getViewedInBrowser()
    {
        return $this->viewedInBrowser;
    }

    public function setViewedInBrowser(bool $viewedInBrowser): void
    {
        $this->addChange('viewedInBrowser', $this->viewedInBrowser, $viewedInBrowser);
        $this->viewedInBrowser = $viewedInBrowser;
    }

    /**
     * A copy sent with tracking off has this prefix on its tracking hash, so it stays untracked if the email turns
     * tracking on later.
     */
    public static function markHashUntracked(string $trackingHash): string
    {
        return self::isHashUntracked($trackingHash) ? $trackingHash : self::UNTRACKED_HASH_PREFIX.$trackingHash;
    }

    public static function isHashUntracked(?string $trackingHash): bool
    {
        return null !== $trackingHash && str_starts_with($trackingHash, self::UNTRACKED_HASH_PREFIX);
    }

    /**
     * Opens are recorded only when both the email and this copy of it allow tracking, so a copy sent with tracking off
     * is not tracked after tracking is turned on.
     */
    public function allowsTracking(): bool
    {
        if (self::isHashUntracked($this->trackingHash)) {
            return false;
        }

        return !$this->email instanceof Email || $this->email->allowsTracking();
    }

    /**
     * @return string|null
     */
    public function getSource()
    {
        return $this->source;
    }

    public function setSource(?string $source): void
    {
        $this->addChange('source', $this->source, $source);
        $this->source = $source;
    }

    /**
     * @return int|null
     */
    public function getSourceId()
    {
        return $this->sourceId;
    }

    public function setSourceId(?int $sourceId): void
    {
        $this->addChange('sourceId', $this->sourceId, (int) $sourceId);
        $this->sourceId = (int) $sourceId;
    }

    /**
     * @return array<string, mixed>
     */
    public function getTokens(): array
    {
        // Tokens may be held in the legacy column, the data row, or both
        return array_merge(
            is_array($this->tokens) ? $this->tokens : [],
            $this->data?->getTokens() ?? [],
        );
    }

    /**
     * @param array<string, mixed> $tokens
     */
    public function setTokens(array $tokens): void
    {
        $this->data ??= new StatData($this);
        $this->data->setTokens($tokens);
        $this->tokens = null;
    }

    /**
     * Whether tokens are stored for this stat, in either the legacy column or the data row.
     */
    public function hasStoredTokens(): bool
    {
        return null !== $this->tokens || null !== $this->data;
    }

    /**
     * @return int
     */
    public function getOpenCount()
    {
        return $this->openCount;
    }

    public function setOpenCount(?int $openCount): static
    {
        $this->addChange('openCount', $this->openCount, $openCount);
        $this->openCount = $openCount;

        return $this;
    }

    public function addOpenDetails(array|string $details): void
    {
        if (self::MAX_OPEN_DETAILS > $this->openCount) {
            $this->openDetails[] = $details;
        }

        ++$this->openCount;
    }

    /**
     * Up the sent count.
     */
    public function upOpenCount(): static
    {
        $count = (int) $this->openCount + 1;
        $this->addChange('openCount', $this->openCount, $count);
        $this->openCount = $count;

        return $this;
    }

    public function getLastOpened(): ?\DateTimeInterface
    {
        return $this->lastOpened;
    }

    public function setLastOpened(?\DateTimeInterface $lastOpened): self
    {
        $lastOpened = $this->toDateTime($lastOpened);
        $this->addChange('lastOpened', $this->lastOpened, $lastOpened);
        $this->lastOpened = $lastOpened;

        return $this;
    }

    public function getOpenDetails(): array
    {
        return $this->openDetails;
    }

    public function setOpenDetails(array $openDetails): static
    {
        $this->openDetails = $openDetails;

        return $this;
    }

    public function getStoredCopy(): ?Copy
    {
        return $this->storedCopy;
    }

    public function setStoredCopy(Copy $storedCopy): static
    {
        $this->storedCopy = $storedCopy;

        return $this;
    }

    /**
     * @return Collection<int, EmailReply>
     */
    public function getReplies(): Collection
    {
        return $this->replies;
    }

    public function addReply(EmailReply $reply): void
    {
        $this->addChange('replyAdded', false, true);
        $this->replies[] = $reply;
    }

    /**
     * @return array<string,mixed[]>
     */
    public function getChanges(): array
    {
        return $this->changes;
    }

    private function addChange(string $property, \DateTimeInterface|bool|int|float|string|null $currentValue, \DateTime|bool|int|float|string|null $newValue): void
    {
        if ($currentValue === $newValue) {
            return;
        }

        $this->changes[$property] = [$currentValue, $newValue];
    }

    /**
     * @param \DateTime|\DateTimeImmutable|null $dateTime
     */
    private function toDateTime(?\DateTimeInterface $dateTime): ?\DateTime
    {
        return $dateTime instanceof \DateTimeImmutable ? \DateTime::createFromImmutable($dateTime) : $dateTime;
    }
}
