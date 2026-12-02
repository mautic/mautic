<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Mautic\UserBundle\Entity\User;

#[ORM\Entity(repositoryClass: FormExportSchedulerRepository::class)]
#[ORM\Table(name: 'form_export_scheduler')]
class FormExportScheduler
{
    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', nullable: false, onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\ManyToOne(targetEntity: Form::class)]
    #[ORM\JoinColumn(name: 'form_id', nullable: false, onDelete: 'CASCADE')]
    private ?Form $form = null;

    #[ORM\Column(name: 'scheduled_datetime', type: Types::DATETIME_IMMUTABLE)]
    private ?\DateTimeImmutable $scheduledDateTime = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON)]
    private ?array $data = [];

    /**
     * @var array<string, mixed>
     */
    private array $changes = [];

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(User $user): self
    {
        $this->user = $user;
        $this->changes['user'] = $user->getId();

        return $this;
    }

    public function getForm(): ?Form
    {
        return $this->form;
    }

    public function setForm(Form $form): self
    {
        $this->form = $form;
        $this->changes['form'] = $form->getId();

        return $this;
    }

    public function getScheduledDateTime(): ?\DateTimeImmutable
    {
        return $this->scheduledDateTime;
    }

    public function setScheduledDateTime(\DateTimeImmutable $scheduledDateTime): self
    {
        $this->scheduledDateTime = $scheduledDateTime;
        $this->changes['scheduledDateTime'] = $scheduledDateTime;

        return $this;
    }

    /**
     * Results query arguments captured when the export was requested: filter, orderBy and orderByDir.
     *
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data ?? [];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function setData(array $data): self
    {
        $this->data = $data;
        $this->changes['data'] = $data;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getChanges(): array
    {
        return $this->changes;
    }
}
