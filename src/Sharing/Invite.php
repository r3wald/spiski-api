<?php

declare(strict_types=1);

namespace App\Sharing;

/**
 * Eine offene Einladung, wie sie der Besitzer sieht (CLAUDE.md 15).
 */
final class Invite
{
    public function __construct(
        public readonly string $code,
        public readonly Permissions $permissions,
        public readonly \DateTimeImmutable $createdAt,
        public readonly \DateTimeImmutable $expiresAt,
        /** Kennung des Kurzlinks (CLAUDE.md 16), `null` bei langen Links. */
        public readonly ?string $shortId = null,
    ) {}
}
