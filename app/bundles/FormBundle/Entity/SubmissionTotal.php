<?php

declare(strict_types=1);

namespace Mautic\FormBundle\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * How many times a form was submitted in an hour. These totals are aggregate analytics: they only ever grow,
 * they stay when the submissions themselves are deleted, and they are not linked to any contact.
 *
 * Not final because Doctrine generates a proxy for every entity.
 */
#[ORM\Entity(repositoryClass: SubmissionTotalRepository::class)]
#[ORM\Table(name: self::TABLE_NAME)]
#[ORM\UniqueConstraint(name: 'form_submission_totals_form_hour', columns: ['form_id', 'hour'])]
class SubmissionTotal
{
    public const string TABLE_NAME = 'form_submission_totals';

    #[ORM\Id]
    #[ORM\Column(type: Types::INTEGER, options: ['unsigned' => true])]
    #[ORM\GeneratedValue]
    private ?int $id = null;

    #[ORM\Column(name: 'total', type: Types::INTEGER)]
    private int $total = 0;

    public function __construct(
        #[ORM\ManyToOne(targetEntity: Form::class)]
        #[ORM\JoinColumn(name: 'form_id', nullable: false, onDelete: 'CASCADE')]
        private readonly Form $form,
        #[ORM\Column(name: 'hour', type: Types::DATETIME_IMMUTABLE)]
        private readonly \DateTimeImmutable $hour
    )
    {
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getForm(): Form
    {
        return $this->form;
    }

    /**
     * The start of the hour the submissions fall in, in UTC.
     */
    public function getHour(): \DateTimeImmutable
    {
        return $this->hour;
    }

    public function getTotal(): int
    {
        return $this->total;
    }
}
