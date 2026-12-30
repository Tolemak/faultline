<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The oldest stored event tells when an issue was first received only while none of its events has been purged. Otherwise first_seen is closer.
 * The default of first_received_at fills the rows that a worker with the old code still inserts after the migration.
 *
 * Nobody knows when the already resolved issues were resolved, only that it was after their last event was received, because a later one would have reopened them.
 * The time of the migration would hide regressions from between the two, and last_seen comes from the client's clock.
 */
final class Version20261229150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Track when issues were first received and resolved, and which event still waits for its alert';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issue ADD first_received_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT CURRENT_TIMESTAMP NOT NULL');
        $this->addSql('ALTER TABLE issue ADD resolved_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE issue ADD pending_event_id VARCHAR(32) DEFAULT NULL');
        $this->addSql(<<<'SQL'
            UPDATE issue
            SET first_received_at = COALESCE(
              (SELECT MIN(e.received_at) FROM event e WHERE e.issue_id = issue.id HAVING COUNT(*) = issue.event_count),
              first_seen
            )
        SQL);
        $this->addSql(<<<'SQL'
            UPDATE issue
            SET resolved_at = COALESCE(
              (SELECT MAX(e.received_at) FROM event e WHERE e.issue_id = issue.id),
              last_seen
            )
            WHERE status = 'resolved'
        SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issue DROP first_received_at');
        $this->addSql('ALTER TABLE issue DROP resolved_at');
        $this->addSql('ALTER TABLE issue DROP pending_event_id');
    }
}
