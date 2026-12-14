<?php

declare(strict_types=1);

namespace Plugin\Imperium\Media\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.media 1.2 : dossier lisible par œuvre, chemins relatifs des images.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plugin_imperium_media_item ADD COLUMN IF NOT EXISTS folder VARCHAR(200) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS plugin_imperium_media_item_folder ON plugin_imperium_media_item (folder)');
        $this->addSql('ALTER TABLE plugin_imperium_media_item ALTER COLUMN poster TYPE VARCHAR(400)');
        $this->addSql('ALTER TABLE plugin_imperium_media_item ALTER COLUMN backdrop TYPE VARCHAR(400)');
        $this->addSql('ALTER TABLE plugin_imperium_media_image ALTER COLUMN file TYPE VARCHAR(400)');
        $this->addSql('ALTER TABLE plugin_imperium_media_image ALTER COLUMN thumb TYPE VARCHAR(400)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS plugin_imperium_media_item_folder');
        $this->addSql('ALTER TABLE plugin_imperium_media_item DROP COLUMN IF EXISTS folder');
    }
}
