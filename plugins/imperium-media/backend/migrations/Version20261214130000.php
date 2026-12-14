<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.media 1.1 : images TMDB copiées localement, vidéos des fiches.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plugin_imperium_media_item ADD COLUMN IF NOT EXISTS videos JSON DEFAULT \'[]\' NOT NULL');
        $this->addSql('ALTER TABLE plugin_imperium_media_item ALTER COLUMN videos DROP DEFAULT');
        $this->addSql('CREATE TABLE IF NOT EXISTS plugin_imperium_media_image (id UUID NOT NULL, status VARCHAR(10) NOT NULL, file VARCHAR(64) DEFAULT NULL, thumb VARCHAR(64) DEFAULT NULL, width INT DEFAULT NULL, height INT DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, type VARCHAR(10) NOT NULL, tmdb_path VARCHAR(80) NOT NULL, language VARCHAR(8) DEFAULT NULL, position SMALLINT NOT NULL, item_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS plugin_imperium_media_image_path ON plugin_imperium_media_image (item_id, tmdb_path)');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_media_image_order ON plugin_imperium_media_image (item_id, type, position)');
        $this->addSql('DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'fk_plugin_imperium_media_image_item\') THEN ALTER TABLE plugin_imperium_media_image ADD CONSTRAINT fk_plugin_imperium_media_image_item FOREIGN KEY (item_id) REFERENCES plugin_imperium_media_item (id) ON DELETE CASCADE NOT DEFERRABLE; END IF; END $$');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE plugin_imperium_media_image');
        $this->addSql('ALTER TABLE plugin_imperium_media_item DROP COLUMN videos');
    }
}
