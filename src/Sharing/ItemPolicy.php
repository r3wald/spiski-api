<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Entity\ShoppingItem;
use App\Sync\Dto\ItemChange;
use App\Sync\Dto\RejectReason;

/**
 * Rechte je Mitglied an den Artikeln einer Liste (CLAUDE.md 15): Darf das
 * Konto diesen Artikel pushen, und was davon wird geschrieben?
 */
final class ItemPolicy
{
    private function __construct() {}

    /**
     * @param ShoppingItem|null $existing Serverstand; `null` bei einem neuen Artikel
     * @param ListAudience      $current  Liste, in der der Artikel liegt (bei einem neuen: die Ziel-Liste)
     * @param ListAudience      $target   Liste, in die der Push ihn legt
     *
     * @return ItemChange|RejectReason was geschrieben wird (siehe ItemMask), oder warum nichts
     */
    public static function resolve(
        string $userId,
        ItemChange $change,
        ?ShoppingItem $existing,
        ListAudience $current,
        ListAudience $target,
    ): ItemChange|RejectReason {
        $permissions = $current->permissionsOf($userId);

        return (
            self::rejection($userId, null !== $existing, $current, $target)
            ?? ItemMask::apply($change, $existing, $permissions)
            ?? RejectReason::Forbidden
        );
    }

    /**
     * Kommt die Zeile ueberhaupt in Frage?
     */
    private static function rejection(
        string $userId,
        bool $exists,
        ListAudience $current,
        ListAudience $target,
    ): ?RejectReason {
        $permissions = $current->permissionsOf($userId);

        if (!$exists) {
            return $permissions->add ? null : RejectReason::Forbidden;
        }
        if (!$permissions->canChangeExisting()) {
            return RejectReason::Forbidden;
        }

        // Ohne Bearbeiten-Recht zaehlt die listId nicht: Der Artikel bleibt, wo
        // er ist, und nur der Haken wird uebernommen.
        if ($current === $target || !$permissions->edit) {
            return null;
        }

        // Verschieben ist Bearbeiten in der Quelle und Hinzufuegen im Ziel.
        if (!$target->permissionsOf($userId)->add) {
            return RejectReason::Forbidden;
        }

        // Ein Artikel darf nur zwischen Listen mit denselben Teilnehmern
        // wandern, sonst saehe ihn jemand weiter, der keinen Zugriff mehr haben
        // soll.
        return $current->sameAs($target) ? null : RejectReason::Invalid;
    }
}
