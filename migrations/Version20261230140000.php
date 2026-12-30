<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep the lease and the unknown results of alert sends';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issue ADD alert_claimed_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE issue ADD alert_claimed_event VARCHAR(32) DEFAULT NULL');
        $this->addSql('ALTER TABLE issue ADD alert_unconfirmed SMALLINT DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE issue DROP alert_claimed_until');
        $this->addSql('ALTER TABLE issue DROP alert_claimed_event');
        $this->addSql('ALTER TABLE issue DROP alert_unconfirmed');
    }
}
