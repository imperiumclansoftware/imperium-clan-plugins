<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.celebrities 2.7 : empreinte visuelle des images (nettoyage des doublons).';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_image ADD COLUMN IF NOT EXISTS fingerprint VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_image DROP COLUMN IF EXISTS fingerprint');
    }
}
