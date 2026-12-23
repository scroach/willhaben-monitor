<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'added proxy_refresh_run table for persisted refresh run history';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE proxy_refresh_run (id INT AUTO_INCREMENT NOT NULL, started_at DATETIME NOT NULL, finished_at DATETIME DEFAULT NULL, status VARCHAR(16) NOT NULL, fetched_count INT DEFAULT 0 NOT NULL, checked_count INT DEFAULT 0 NOT NULL, verified_count INT DEFAULT 0 NOT NULL, error VARCHAR(1000) DEFAULT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE proxy_refresh_run');
    }
}
