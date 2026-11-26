<?php

declare(strict_types=1);

namespace App\Sharing;

/**
 * Was ein Konto an den Artikeln einer Liste aendern darf (CLAUDE.md 15).
 * Lesen ist kein Recht: Wer Zugriff hat, bekommt alle Zeilen.
 *
 * Frei kombinierbar. Der Besitzer hat immer alle drei.
 */
final class Permissions
{
    public function __construct(
        /** Haken setzen und entfernen. */
        public readonly bool $check,
        /** Neue Artikel anlegen. */
        public readonly bool $add,
        /** Inhalt, Reihenfolge, Loeschen und Verschieben bestehender Artikel. */
        public readonly bool $edit,
    ) {}

    public static function all(): self
    {
        return new self(true, true, true);
    }

    public static function none(): self
    {
        return new self(false, false, false);
    }

    /**
     * Aus den Spalten `can_check`, `can_add`, `can_edit` einer Mitgliedschaft
     * oder Einladung.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        // PostgreSQL liefert Booleans je nach Treiber als bool oder 't'/'f'.
        $allowed = static fn(string $column): bool => \in_array($row[$column] ?? null, [true, 't', 1, '1'], true);

        return new self($allowed('can_check'), $allowed('can_add'), $allowed('can_edit'));
    }

    public function isFull(): bool
    {
        return $this->check && $this->add && $this->edit;
    }

    /** Darf das Konto an einem bestehenden Artikel ueberhaupt etwas aendern? */
    public function canChangeExisting(): bool
    {
        return $this->check || $this->edit;
    }

    /**
     * @return array{check: bool, add: bool, edit: bool}
     */
    public function toArray(): array
    {
        return ['check' => $this->check, 'add' => $this->add, 'edit' => $this->edit];
    }
}
