<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230140100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index the waiting alerts without blocking writes to issues';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        // A build that failed leaves an invalid index behind.
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS issue_waiting_alert');
        $this->addSql("CREATE INDEX CONCURRENTLY issue_waiting_alert ON issue (id) WHERE pending_event_id IS NOT NULL AND status = 'unresolved'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX CONCURRENTLY IF EXISTS issue_waiting_alert');
    }
}
