<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Kurzlinks fuer Einladungen (CLAUDE.md 16): Kennung, Hash des Nachweises und
 * das verschluesselte Paeckchen an der Einladung. Bestehende Einladungen
 * bleiben lange Links (alle drei Spalten `NULL`).
 */
final class Version20261203222919 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Kurzlinks: list_invite.short_id, proof_hash, sealed.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE list_invite ADD short_id VARCHAR(8) DEFAULT NULL');
        $this->addSql('ALTER TABLE list_invite ADD proof_hash VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE list_invite ADD sealed VARCHAR(256) DEFAULT NULL');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_5E32D2F9F8496E51 ON list_invite (short_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX UNIQ_5E32D2F9F8496E51');
        $this->addSql('ALTER TABLE list_invite DROP short_id');
        $this->addSql('ALTER TABLE list_invite DROP proof_hash');
        $this->addSql('ALTER TABLE list_invite DROP sealed');
    }
}
