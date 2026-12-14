<?php

declare(strict_types=1);

namespace Plugin\Imperium\Celebrities\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.celebrities 2.0 : fiches locales, galeries d’images, filmographies.';
    }

    public function up(Schema $schema): void
    {
        // IF NOT EXISTS : les tables d'un plugin désinstallé sont conservées, une réinstallation les retrouve.
        $this->addSql('CREATE TABLE IF NOT EXISTS plugin_imperium_celebrities_celebrity (id UUID NOT NULL, sort_name VARCHAR(200) NOT NULL, birth_name VARCHAR(200) DEFAULT NULL, also_known_as JSON NOT NULL, biography TEXT DEFAULT NULL, biography_source VARCHAR(20) DEFAULT NULL, birth_date VARCHAR(10) DEFAULT NULL, death_date VARCHAR(10) DEFAULT NULL, birth_place VARCHAR(200) DEFAULT NULL, gender VARCHAR(20) DEFAULT NULL, nationalities JSON NOT NULL, occupations JSON NOT NULL, height_cm INT DEFAULT NULL, net_worth_usd BIGINT DEFAULT NULL, website VARCHAR(300) DEFAULT NULL, socials JSON NOT NULL, department VARCHAR(40) DEFAULT NULL, tmdb_id INT DEFAULT NULL, wikidata_id VARCHAR(20) DEFAULT NULL, imdb_id VARCHAR(20) DEFAULT NULL, wikipedia_url VARCHAR(300) DEFAULT NULL, commons_category VARCHAR(250) DEFAULT NULL, portrait_id UUID DEFAULT NULL, locked_fields JSON NOT NULL, sources JSON NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, synced_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, name VARCHAR(200) NOT NULL, created_by_id UUID DEFAULT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_celebrities_celebrity_sort ON plugin_imperium_celebrities_celebrity (sort_name)');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_celebrities_celebrity_created_by ON plugin_imperium_celebrities_celebrity (created_by_id)');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS plugin_imperium_celebrities_celebrity_tmdb ON plugin_imperium_celebrities_celebrity (tmdb_id)');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS plugin_imperium_celebrities_celebrity_wikidata ON plugin_imperium_celebrities_celebrity (wikidata_id)');

        $this->addSql('CREATE TABLE IF NOT EXISTS plugin_imperium_celebrities_image (id UUID NOT NULL, status VARCHAR(10) NOT NULL, source_url VARCHAR(300) DEFAULT NULL, author VARCHAR(300) DEFAULT NULL, license VARCHAR(80) DEFAULT NULL, license_url VARCHAR(300) DEFAULT NULL, caption VARCHAR(500) DEFAULT NULL, file VARCHAR(60) DEFAULT NULL, thumb VARCHAR(60) DEFAULT NULL, mime VARCHAR(20) DEFAULT NULL, width INT DEFAULT NULL, height INT DEFAULT NULL, size INT DEFAULT NULL, sha256 VARCHAR(64) DEFAULT NULL, error VARCHAR(200) DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, source VARCHAR(20) NOT NULL, source_ref VARCHAR(300) NOT NULL, added_by_id UUID DEFAULT NULL, celebrity_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_celebrities_image_celebrity ON plugin_imperium_celebrities_image (celebrity_id, created_at)');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_celebrities_image_added_by ON plugin_imperium_celebrities_image (added_by_id)');
        $this->addSql('CREATE UNIQUE INDEX IF NOT EXISTS plugin_imperium_celebrities_image_source ON plugin_imperium_celebrities_image (celebrity_id, source, source_ref)');

        $this->addSql('CREATE TABLE IF NOT EXISTS plugin_imperium_celebrities_credit (id UUID NOT NULL, source VARCHAR(10) NOT NULL, kind VARCHAR(10) NOT NULL, title VARCHAR(300) NOT NULL, tmdb_id INT DEFAULT NULL, media_id UUID DEFAULT NULL, date VARCHAR(10) DEFAULT NULL, roles JSON NOT NULL, poster_path VARCHAR(80) DEFAULT NULL, vote DOUBLE PRECISION DEFAULT NULL, votes INT NOT NULL, celebrity_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_celebrities_credit_celebrity ON plugin_imperium_celebrities_credit (celebrity_id)');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_celebrities_credit_work ON plugin_imperium_celebrities_credit (kind, tmdb_id)');
        $this->addSql('CREATE INDEX IF NOT EXISTS plugin_imperium_celebrities_credit_media ON plugin_imperium_celebrities_credit (media_id)');

        foreach ([
            ['plugin_imperium_celebrities_celebrity', 'fk_plugin_imperium_celebrities_celebrity_created_by', 'created_by_id', 'app_user', 'SET NULL'],
            ['plugin_imperium_celebrities_image', 'fk_plugin_imperium_celebrities_image_added_by', 'added_by_id', 'app_user', 'SET NULL'],
            ['plugin_imperium_celebrities_image', 'fk_plugin_imperium_celebrities_image_celebrity', 'celebrity_id', 'plugin_imperium_celebrities_celebrity', 'CASCADE'],
            ['plugin_imperium_celebrities_credit', 'fk_plugin_imperium_celebrities_credit_celebrity', 'celebrity_id', 'plugin_imperium_celebrities_celebrity', 'CASCADE'],
        ] as [$table, $name, $column, $target, $onDelete]) {
            $this->addSql(\sprintf(
                'DO $$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = \'%2$s\') THEN ALTER TABLE %1$s ADD CONSTRAINT %2$s FOREIGN KEY (%3$s) REFERENCES %4$s (id) ON DELETE %5$s NOT DEFERRABLE; END IF; END $$',
                $table, $name, $column, $target, $onDelete,
            ));
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE plugin_imperium_celebrities_credit');
        $this->addSql('DROP TABLE plugin_imperium_celebrities_image');
        $this->addSql('DROP TABLE plugin_imperium_celebrities_celebrity');
    }
}
