<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\MonitorWatchRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The only row says when a worker last looked at the monitors and since when this has gone on without a break.
 */
#[ORM\Entity(repositoryClass: MonitorWatchRepository::class, readOnly: true)]
#[ORM\Table(name: 'monitor_watch')]
class MonitorWatch
{
    public const int ID = 1;

    #[ORM\Id]
    #[ORM\Column(type: Types::SMALLINT)]
    private int $id = self::ID;

    #[ORM\Column]
    private \DateTimeImmutable $tickedAt;

    #[ORM\Column]
    private \DateTimeImmutable $watchedSince;
}
