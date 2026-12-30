<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The oldest stored event tells when an issue was first received only while none of its events has been purged. Otherwise first_seen is closer.
 */
final class Version20261229150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track when issues were first received and resolved';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issue ADD first_received_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE issue ADD resolved_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE issue
            SET first_received_at = COALESCE(
              (SELECT MIN(e.received_at) FROM event e WHERE e.issue_id = issue.id HAVING COUNT(*) = issue.event_count),
              first_seen
            )
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issue DROP first_received_at');
        $this->addSql('ALTER TABLE issue DROP resolved_at');
    }
}
