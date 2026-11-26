<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Rechte und Einmal-Einladungen (CLAUDE.md 15): Einladungen mit Rechten
 * ersetzen den einen, beliebig oft nutzbaren Teilen-Code je Liste; die Rechte
 * der eingeloesten Einladung stehen an der Mitgliedschaft.
 *
 * Bestehende Mitglieder behalten alle Rechte (Standard `true`). Bestehende
 * Teilen-Codes werden ungueltig: Sie waren mehrfach nutzbar.
 */
final class Version20261122213456 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rechte und Einmal-Einladungen: list_invite, Rechte an list_member, shopping_list.share_code entfaellt.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(
            'CREATE TABLE list_invite (code VARCHAR(32) NOT NULL, can_check BOOLEAN DEFAULT true NOT NULL, can_add BOOLEAN DEFAULT true NOT NULL, can_edit BOOLEAN DEFAULT true NOT NULL, created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, expires_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, redeemed_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, list_id UUID NOT NULL, redeemed_by_id UUID DEFAULT NULL, PRIMARY KEY (code))',
        );
        $this->addSql('CREATE INDEX idx_list_invite_list ON list_invite (list_id)');
        $this->addSql('CREATE INDEX idx_list_invite_redeemed_by ON list_invite (redeemed_by_id)');
        $this->addSql('CREATE INDEX idx_list_invite_expires_at ON list_invite (expires_at)');
        $this->addSql(
            'ALTER TABLE list_invite ADD CONSTRAINT FK_5E32D2F93DAE168B FOREIGN KEY (list_id) REFERENCES shopping_list (id) ON DELETE CASCADE NOT DEFERRABLE',
        );
        $this->addSql(
            'ALTER TABLE list_invite ADD CONSTRAINT FK_5E32D2F92FBC08BA FOREIGN KEY (redeemed_by_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE',
        );
        $this->addSql('ALTER TABLE list_member ADD can_check BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE list_member ADD can_add BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('ALTER TABLE list_member ADD can_edit BOOLEAN DEFAULT true NOT NULL');
        $this->addSql('DROP INDEX uniq_3dc1a459cad23d01');
        $this->addSql('ALTER TABLE shopping_list DROP share_code');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE list_invite DROP CONSTRAINT FK_5E32D2F93DAE168B');
        $this->addSql('ALTER TABLE list_invite DROP CONSTRAINT FK_5E32D2F92FBC08BA');
        $this->addSql('DROP TABLE list_invite');
        $this->addSql('ALTER TABLE list_member DROP can_check');
        $this->addSql('ALTER TABLE list_member DROP can_add');
        $this->addSql('ALTER TABLE list_member DROP can_edit');
        $this->addSql('ALTER TABLE shopping_list ADD share_code VARCHAR(32) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX uniq_3dc1a459cad23d01 ON shopping_list (share_code)');
    }
}
