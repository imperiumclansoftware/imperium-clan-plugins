<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.celebrities 2.2 : dossier lisible par fiche, chemins relatifs des images.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_celebrity ADD COLUMN IF NOT EXISTS folder VARCHAR(120) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS plugin_imperium_celebrities_celebrity_folder ON plugin_imperium_celebrities_celebrity (folder)');
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_image ALTER COLUMN file TYPE VARCHAR(400)');
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_image ALTER COLUMN thumb TYPE VARCHAR(400)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IF EXISTS plugin_imperium_celebrities_celebrity_folder');
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_celebrity DROP COLUMN IF EXISTS folder');
    }
}
