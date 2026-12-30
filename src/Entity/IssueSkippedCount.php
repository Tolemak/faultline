<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Events over the daily limit, which have no row in the event table. Add them to every number counted from that table.
 */
#[ORM\Entity]
#[ORM\Table(name: 'issue_skipped_count')]
#[ORM\UniqueConstraint(name: 'issue_skipped_count_issue_hour', columns: ['issue_id', 'hour'])]
#[ORM\Index(name: 'issue_skipped_count_issue', columns: ['issue_id'])]
class IssueSkippedCount
{
    #[ORM\Column]
    private \DateTimeImmutable $hour;

    #[ORM\Column]
    private int $count;

    #[ORM\Column]
    private \DateTimeImmutable $lastReceivedAt;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private Issue $issue;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    public function __construct(Issue $issue, \DateTimeImmutable $hour, int $count, \DateTimeImmutable $lastReceivedAt)
    {
        $this->issue = $issue;
        $this->hour = $hour;
        $this->count = $count;
        $this->lastReceivedAt = $lastReceivedAt;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getIssue(): Issue
    {
        return $this->issue;
    }

    public function getHour(): \DateTimeImmutable
    {
        return $this->hour;
    }

    public function getCount(): int
    {
        return $this->count;
    }

    public function getLastReceivedAt(): \DateTimeImmutable
    {
        return $this->lastReceivedAt;
    }
}
