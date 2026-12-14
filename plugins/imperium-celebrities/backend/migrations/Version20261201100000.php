<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261201100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.celebrities : célébrités suivies par les membres.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS plugin_imperium_celebrities_follow (id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, tmdb_id INT NOT NULL, name VARCHAR(200) NOT NULL, profile_path VARCHAR(80) DEFAULT NULL, department VARCHAR(40) NOT NULL, user_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IF NOT EXISTS IDX_PLUGIN_CELEBRITIES_FOLLOW_USER ON plugin_imperium_celebrities_follow (user_id)');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS plugin_imperium_celebrities_follow_unique ON plugin_imperium_celebrities_follow (user_id, tmdb_id)');
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_follow DROP CONSTRAINT IF EXISTS FK_PLUGIN_CELEBRITIES_FOLLOW_USER');
        $this->addSql('ALTER TABLE plugin_imperium_celebrities_follow ADD CONSTRAINT FK_PLUGIN_CELEBRITIES_FOLLOW_USER FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE plugin_imperium_celebrities_follow');
    }
}
