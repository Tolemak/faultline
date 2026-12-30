<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261229140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store event breadcrumbs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE event ADD breadcrumbs JSONB DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE event DROP breadcrumbs');
    }
}
