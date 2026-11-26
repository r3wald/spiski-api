<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Entity\ShoppingItem;
use App\Sync\Dto\ItemChange;

/**
 * Feldmaske (CLAUDE.md 15): Aus einem gepushten Artikel zaehlen nur die Felder,
 * die das Konto aendern darf; alles andere bleibt, wie es auf dem Server steht.
 *
 * Der Server kann nicht erkennen, ob sich der verschluesselte Inhalt geaendert
 * hat (jeder Push verschluesselt neu). Mit der Maske muss er das auch nicht:
 * Ohne Bearbeiten-Recht nimmt er den Haken und laesst den Inhalt stehen.
 */
final class ItemMask
{
    private function __construct() {}

    /**
     * @param ShoppingItem|null $existing Serverstand; `null` bei einem neuen Artikel
     *
     * @return ItemChange|null was geschrieben wird; `null`, wenn der Push kein
     *                         erlaubtes Feld aendert
     */
    public static function apply(ItemChange $change, ?ShoppingItem $existing, Permissions $permissions): ?ItemChange
    {
        // Ein neuer Artikel entsteht ohne Abhaken-Recht immer offen.
        if (null === $existing) {
            return $permissions->check ? $change : self::withChecked($change, false);
        }

        if ($permissions->edit) {
            return $permissions->check ? $change : self::withChecked($change, $existing->isChecked());
        }

        // Nur Abhaken. Aendert sich der Haken nicht, bliebe ein leerer
        // Schreibvorgang: neue Version, Benachrichtigung bei den anderen, aber
        // nichts geaendert.
        if (!$permissions->check || $change->isChecked === $existing->isChecked()) {
            return null;
        }

        return self::onlyChecked($change, $existing);
    }

    /**
     * Inhalt, Reihenfolge, Liste und Loeschzustand vom Server, nur Haken und
     * Zeitstempel aus dem Push.
     */
    private static function onlyChecked(ItemChange $change, ShoppingItem $existing): ItemChange
    {
        return new ItemChange(
            $change->id,
            $existing->getList()->getId(),
            $existing->isEncrypted() ? null : $existing->getName(),
            $existing->getQuantity(),
            $existing->getUnit(),
            $change->isChecked,
            $existing->getNote(),
            $existing->getSortOrder(),
            $existing->getCreatedAt(),
            $change->updatedAt,
            $existing->getDeletedAt(),
            $existing->getMovedAt(),
            $existing->getEnc(),
        );
    }

    private static function withChecked(ItemChange $change, bool $isChecked): ItemChange
    {
        return new ItemChange(
            $change->id,
            $change->listId,
            $change->name,
            $change->quantity,
            $change->unit,
            $isChecked,
            $change->note,
            $change->sortOrder,
            $change->createdAt,
            $change->updatedAt,
            $change->deletedAt,
            $change->movedAt,
            $change->enc,
        );
    }
}
