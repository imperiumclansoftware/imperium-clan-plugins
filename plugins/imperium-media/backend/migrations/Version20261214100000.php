<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.media : fiches de films et de séries.';
    }

    public function up(Schema $schema): void
    {
        // IF NOT EXISTS : les tables d'un plugin désinstallé sont conservées, une réinstallation les retrouve.
        $this->addSql('CREATE TABLE IF NOT EXISTS plugin_imperium_media_item (id UUID NOT NULL, tmdb_id INT DEFAULT NULL, imdb_id VARCHAR(16) DEFAULT NULL, sort_title VARCHAR(300) NOT NULL, original_title VARCHAR(300) DEFAULT NULL, tagline VARCHAR(300) DEFAULT NULL, overview TEXT DEFAULT NULL, release_date VARCHAR(10) DEFAULT NULL, end_date VARCHAR(10) DEFAULT NULL, runtime SMALLINT DEFAULT NULL, seasons SMALLINT DEFAULT NULL, episodes INT DEFAULT NULL, status VARCHAR(40) DEFAULT NULL, genres JSON NOT NULL, countries JSON NOT NULL, companies JSON NOT NULL, crew JSON NOT NULL, cast_members JSON NOT NULL, vote DOUBLE PRECISION DEFAULT NULL, poster VARCHAR(64) DEFAULT NULL, backdrop VARCHAR(64) DEFAULT NULL, locked_fields JSON NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, synced_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, kind VARCHAR(8) NOT NULL, title VARCHAR(300) NOT NULL, created_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS plugin_imperium_media_item_tmdb ON plugin_imperium_media_item (kind, tmdb_id)');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_media_item_title ON plugin_imperium_media_item (kind, sort_title)');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_media_item_created_by ON plugin_imperium_media_item (created_by_id)');
        $this->addSql('DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'fk_plugin_imperium_media_item_created_by\') THEN ALTER TABLE plugin_imperium_media_item ADD CONSTRAINT fk_plugin_imperium_media_item_created_by FOREIGN KEY (created_by_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE; END IF; END $$');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE plugin_imperium_media_item');
    }
}
