<?php

declare(strict_types=1);

namespace Plugin\Imperium\Hello\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261125000000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'imperium.hello : table des salutations.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS plugin_imperium_hello_greeting (id UUID NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, message VARCHAR(140) NOT NULL, author_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IF NOT EXISTS IDX_PLUGIN_HELLO_AUTHOR ON plugin_imperium_hello_greeting (author_id)');
        $this->addSql('ALTER TABLE plugin_imperium_hello_greeting ADD CONSTRAINT FK_PLUGIN_HELLO_AUTHOR FOREIGN KEY (author_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE plugin_imperium_hello_greeting');
    }
}
