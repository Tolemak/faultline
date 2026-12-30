<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the lease and the unknown results of alert sends, index the waiting alerts';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issue ADD alert_claimed_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE issue ADD alert_claimed_event VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE issue ADD alert_unconfirmed SMALLINT DEFAULT 0 NOT NULL');
        $this->addSql("CREATE INDEX issue_waiting_alert ON issue (id) WHERE pending_event_id IS NOT NULL AND status = 'unresolved'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX issue_waiting_alert');
        $this->addSql('ALTER TABLE issue DROP alert_claimed_until');
        $this->addSql('ALTER TABLE issue DROP alert_claimed_event');
        $this->addSql('ALTER TABLE issue DROP alert_unconfirmed');
    }
}
