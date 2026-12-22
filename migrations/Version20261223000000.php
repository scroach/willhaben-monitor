<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'added proxy state, attempt, premium usage and premium proxy tables';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE premium_proxy (id INT AUTO_INCREMENT NOT NULL, label VARCHAR(100) DEFAULT NULL, host_port VARCHAR(255) NOT NULL, encrypted_url LONGTEXT NOT NULL, enabled TINYINT DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE premium_usage (id BIGINT AUTO_INCREMENT NOT NULL, target VARCHAR(32) NOT NULL, bytes BIGINT NOT NULL, proxy_host VARCHAR(255) NOT NULL, created_at DATETIME NOT NULL, INDEX idx_premium_usage_created_at (created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE proxy_attempt (id BIGINT AUTO_INCREMENT NOT NULL, proxy_host VARCHAR(255) NOT NULL, target VARCHAR(32) NOT NULL, outcome VARCHAR(32) NOT NULL, latency_ms INT DEFAULT NULL, bytes BIGINT DEFAULT NULL, created_at DATETIME NOT NULL, INDEX idx_proxy_attempt_proxy_host (proxy_host), INDEX idx_proxy_attempt_created_at (created_at), INDEX idx_proxy_attempt_proxy_host_created_at (proxy_host, created_at), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
        $this->addSql('CREATE TABLE proxy_state (id INT AUTO_INCREMENT NOT NULL, proxy_url VARCHAR(255) NOT NULL, tier VARCHAR(255) DEFAULT \'free\' NOT NULL, source VARCHAR(64) DEFAULT NULL, state VARCHAR(255) DEFAULT \'healthy\' NOT NULL, consecutive_failures INT DEFAULT 0 NOT NULL, block_count INT DEFAULT 0 NOT NULL, cooldown_until DATETIME DEFAULT NULL, success_count INT DEFAULT 0 NOT NULL, fail_count INT DEFAULT 0 NOT NULL, ewma_latency_ms DOUBLE PRECISION DEFAULT NULL, last_used_at DATETIME DEFAULT NULL, created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL, UNIQUE INDEX uniq_proxy_state_proxy_url (proxy_url), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_unicode_ci`');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE premium_proxy');
        $this->addSql('DROP TABLE premium_usage');
        $this->addSql('DROP TABLE proxy_attempt');
        $this->addSql('DROP TABLE proxy_state');
    }
}
