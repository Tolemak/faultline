<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229130100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Remember the releases of stored events';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            INSERT INTO project_release (project_id, version)
            SELECT seen.project_id, seen.version
            FROM (
              SELECT project_id, release AS version, received_at AS seen_at FROM event WHERE release IS NOT NULL
              UNION ALL
              SELECT project_id, last_release, last_seen FROM issue WHERE last_release IS NOT NULL
            ) seen
            WHERE seen.version ~ '^(?![^@]*:.*@)[A-Za-z0-9._+@~:()-]+$'
            GROUP BY seen.project_id, seen.version
            ORDER BY MIN(seen.seen_at)
            ON CONFLICT (project_id, version) DO NOTHING
        SQL);
    }

    public function down(Schema $schema): void
    {
    }
}
