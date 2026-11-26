<?php

declare(strict_types=1);

namespace App\Sharing;

/**
 * Die Mitgliedschaft eines Kontos in einer fremden Liste, wie sie der Pull
 * ausliefert (CLAUDE.md 12, 14, 15).
 */
final class Membership
{
    public function __construct(
        public readonly \DateTimeImmutable $joinedAt,
        /** Listenschluessel, mit dem Kontoschluessel des Mitglieds verpackt; `null` bei Klartext-Listen. */
        public readonly ?string $wrappedKey,
        public readonly Permissions $permissions,
    ) {}
}
