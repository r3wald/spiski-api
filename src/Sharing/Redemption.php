<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Encryption\ClientProtocol;

/**
 * Was zu einem Beitritt gehoert, gleich ob per Code oder Kurzlink: Zeitpunkt,
 * verpackter Listenschluessel (CLAUDE.md 14) und was der Client kann
 * (ClientProtocol).
 */
final class Redemption
{
    public function __construct(
        public readonly \DateTimeImmutable $now,
        public readonly ?string $wrappedKey = null,
        public readonly int $protocol = ClientProtocol::LEGACY,
    ) {}
}
