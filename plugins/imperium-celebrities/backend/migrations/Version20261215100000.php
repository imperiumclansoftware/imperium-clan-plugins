<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.celebrities 2.6 : album Immich rattaché à la fiche, révision des images importées.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_celebrity ADD COLUMN IF NOT EXISTS immich_album_id VARCHAR(36) DEFAULT NULL');
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_image ADD COLUMN IF NOT EXISTS source_revision VARCHAR(64) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_image DROP COLUMN IF EXISTS source_revision');
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_celebrity DROP COLUMN IF EXISTS immich_album_id');
    }
}
