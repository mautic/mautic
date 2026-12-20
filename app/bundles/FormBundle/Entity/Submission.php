<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Entity;

use Doctrine\ORM\Mapping as ORM;
use Mautic\ApiBundle\Serializer\Driver\ApiMetadataDriver;
use Mautic\CoreBundle\Entity\IpAddress;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\PageBundle\Entity\Page;

#[ORM\Entity(repositoryClass: SubmissionRepository::class)]
#[ORM\Table(name: self::TABLE_NAME)]
#[ORM\Index(name: 'form_submission_tracking_search', columns: ['tracking_id'])]
#[ORM\Index(name: 'form_date_submitted', columns: ['date_submitted'])]
#[ORM\Index(name: 'form_submission_deleted_lead', columns: ['deleted_lead_id'])]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
class Submission
{
    public const string TABLE_NAME = 'form_submissions';

    /**
     * Set by FormModel::deleteEntity() so post_delete listeners can still read the id.
     */
    public ?int $deletedId = null;

    /**
     * @var int|string
     */
    #[ORM\Id]
    #[ORM\Column(type: 'bigint', options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    private $id;

    /**
     * @var Form
     */
    #[ORM\ManyToOne(targetEntity: Form::class, inversedBy: 'submissions')]
    #[ORM\JoinColumn(name: 'form_id', nullable: false, onDelete: 'CASCADE')]
    private $form;

    #[ORM\ManyToOne(targetEntity: IpAddress::class, cascade: ['persist', 'detach'])]
    #[ORM\JoinColumn(name: 'ip_id', onDelete: 'SET NULL')]
    private ?IpAddress $ipAddress = null;

    #[ORM\ManyToOne(targetEntity: Lead::class)]
    #[ORM\JoinColumn(name: 'lead_id', onDelete: 'SET NULL')]
    private ?Lead $lead = null;

    /**
     * @var string|null
     */
    #[ORM\Column(name: 'tracking_id', type: 'string', length: 191, nullable: true)]
    private $trackingId;

    /**
     * The ID of the contact, recorded before Mautic deletes the contact and the foreign key sets lead_id to NULL.
     *
     * @var int|string|null
     */
    #[ORM\Column(name: 'deleted_lead_id', type: 'bigint', nullable: true, options: ['unsigned' => true])]
    private $deletedLeadId;

    /**
     * @var \DateTimeInterface
     */
    #[ORM\Column(name: 'date_submitted', type: 'datetime')]
    private $dateSubmitted;

    /**
     * @var string
     */
    #[ORM\Column(type: 'text')]
    private $referer;

    #[ORM\ManyToOne(targetEntity: Page::class, fetch: 'EXTRA_LAZY')]
    #[ORM\JoinColumn(name: 'page_id', onDelete: 'SET NULL')]
    private ?Page $page = null;

    private array $results = [];

    /**
     * Prepares the metadata for API usage.
     */
    public static function loadApiMetadata(ApiMetadataDriver $metadata): void
    {
        $metadata->setGroupPrefix('submission')
            ->addProperties(
                [
                    'id',
                    'ipAddress',
                    'form',
                    'lead',
                    'trackingId',
                    'dateSubmitted',
                    'referer',
                    'page',
                    'results',
                ]
            )
            ->setGroupPrefix('submissionEvent')
            ->addProperties(
                [
                    'id',
                    'ipAddress',
                    'form',
                    'trackingId',
                    'dateSubmitted',
                    'referer',
                    'page',
                    'results',
                ]
            )
            ->build();
    }

    public function getId(): int
    {
        return (int) $this->id;
    }

    /**
     * @param \DateTime $dateSubmitted
     */
    public function setDateSubmitted($dateSubmitted): static
    {
        $this->dateSubmitted = $dateSubmitted;

        return $this;
    }

    /**
     * @return \DateTimeInterface|null
     */
    public function getDateSubmitted()
    {
        return $this->dateSubmitted;
    }

    public function setReferer(string $referer): static
    {
        $this->referer = $referer;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getReferer()
    {
        return $this->referer;
    }

    public function setForm(Form $form): static
    {
        $this->form = $form;

        return $this;
    }

    /**
     * @return Form|null
     */
    public function getForm()
    {
        return $this->form;
    }

    public function setIpAddress(?IpAddress $ipAddress = null): static
    {
        $this->ipAddress = $ipAddress;

        return $this;
    }

    public function getIpAddress(): ?IpAddress
    {
        return $this->ipAddress;
    }

    public function getResults(): array
    {
        return $this->results;
    }

    public function setResults(array $results): static
    {
        $this->results = $results;

        return $this;
    }

    public function setPage(?Page $page = null): static
    {
        $this->page = $page;

        return $this;
    }

    public function getPage(): ?Page
    {
        return $this->page;
    }

    public function getLead(): ?Lead
    {
        return $this->lead;
    }

    public function setLead(?Lead $lead = null): static
    {
        $this->lead = $lead;

        return $this;
    }

    public function getDeletedLeadId(): ?int
    {
        return null === $this->deletedLeadId ? null : (int) $this->deletedLeadId;
    }

    public function setDeletedLeadId(?int $deletedLeadId): self
    {
        $this->deletedLeadId = $deletedLeadId;

        return $this;
    }

    /**
     * @return string|null
     */
    public function getTrackingId()
    {
        return $this->trackingId;
    }

    public function setTrackingId(?string $trackingId): static
    {
        $this->trackingId = $trackingId;

        return $this;
    }

    /**
     * This method is used by standard entity algorithms to check if the current
     * user has permission to view/edit/delete this item. Provide the form creator for it.
     *
     * @return mixed
     */
    public function getCreatedBy()
    {
        return $this->form->getCreatedBy();
    }

    /**
     * @param string $alias
     *
     * @return Field|null
     */
    public function getFieldByAlias($alias)
    {
        foreach ($this->form->getFields() as $field) {
            if ($field->getAlias() === $alias) {
                return $field;
            }
        }

        return null;
    }
}
