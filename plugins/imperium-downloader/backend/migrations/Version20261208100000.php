<?php

declare(strict_types=1);

namespace Plugin\Imperium\Downloader\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261208100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.downloader : téléchargements de médias.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS plugin_imperium_downloader_download (id UUID NOT NULL, owner_id UUID NOT NULL, url VARCHAR(2048) NOT NULL, platform VARCHAR(16) NOT NULL, mode VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, progress SMALLINT DEFAULT NULL, title VARCHAR(300) DEFAULT NULL, author VARCHAR(200) DEFAULT NULL, error VARCHAR(300) DEFAULT NULL, error_detail VARCHAR(1000) DEFAULT NULL, files JSON NOT NULL, total_size BIGINT NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, started_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, finished_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_downloader_download_owner ON plugin_imperium_downloader_download (owner_id, created_at)');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_downloader_download_status ON plugin_imperium_downloader_download (status, finished_at)');
        $this->addSql('DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'fk_plugin_imperium_downloader_owner\') THEN ALTER TABLE plugin_imperium_downloader_download ADD CONSTRAINT fk_plugin_imperium_downloader_owner FOREIGN KEY (owner_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE; END IF; END $$');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE plugin_imperium_downloader_download');
    }
}
