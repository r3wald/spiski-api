<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Encryption\CipherFormat;
use App\Exception\ApiProblemException;

/**
 * Kurzlink einer Einladung (CLAUDE.md 16): `https://<host>/j#<Kennung><Geheimnis>`.
 *
 * Alles steht hinter der Raute; der Browser schickt es nie an den Server. Die
 * App des Besitzers erzeugt Kennung und Geheimnis, leitet aus dem Geheimnis
 * zwei getrennte Werte ab und schickt dem Server nur diese:
 *
 * - `proof`: weist beim Abrufen und Einloesen nach, dass man das Geheimnis
 *   kennt. Der Server speichert nur seinen SHA-256.
 * - `sealed`: Listenschluessel und Listen-ID, verschluesselt mit dem anderen
 *   abgeleiteten Wert. Der Server kann es nicht oeffnen.
 */
final class ShortLink
{
    /** 8 Zeichen Crockford-Base32, 40 Bit. */
    public const ID_LENGTH = 8;

    /** Nachweis: 32 Byte base64url ohne Padding. */
    public const PROOF_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    public function __construct(
        public readonly string $id,
        public readonly string $proof,
        public readonly string $sealed,
    ) {}

    /**
     * Aus `{"id", "proof", "sealed"}` im Body einer neuen Einladung. Wirft
     * `400`, wenn ein Teil fehlt oder das falsche Format hat.
     */
    public static function fromRequest(mixed $short): self
    {
        if (!\is_array($short)) {
            throw ApiProblemException::badRequest('"short" muss ein Objekt sein.');
        }
        $id = \is_string($short['id'] ?? null) ? self::normalizeId($short['id']) : '';
        if (!self::isValidId($id)) {
            throw ApiProblemException::badRequest('"short.id" muss 8 Zeichen Crockford-Base32 sein.');
        }

        return new self($id, self::proofFrom($short, 'short.'), self::sealedFrom($short, 'sealed', 'short.'));
    }

    /**
     * Nachweis (`proof`) aus einem Request-Body. Wirft `400`, wenn er fehlt
     * oder das falsche Format hat; [$prefix] nur fuer die Meldung.
     *
     * @param array<array-key, mixed> $body
     */
    public static function proofFrom(array $body, string $prefix = ''): string
    {
        $proof = self::stringField($body, 'proof');
        if (null === $proof || !self::isValidProof($proof)) {
            throw ApiProblemException::badRequest(\sprintf('"%sproof" muss 32 Byte base64url sein.', $prefix));
        }

        return $proof;
    }

    /**
     * Chiffretext ([$field]: `sealed`, `wrappedKey`) aus einem Request-Body.
     * Wirft `400`, wenn er fehlt oder das falsche Format hat.
     *
     * @param array<array-key, mixed> $body
     */
    public static function sealedFrom(array $body, string $field, string $prefix = ''): string
    {
        $value = self::stringField($body, $field);
        if (null === $value || !CipherFormat::isShort($value)) {
            throw ApiProblemException::badRequest(\sprintf(
                '"%s%s" hat nicht das Format v1.<nonce>.<chiffretext>.',
                $prefix,
                $field,
            ));
        }

        return $value;
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private static function stringField(array $body, string $field): ?string
    {
        return \array_key_exists($field, $body) && \is_string($body[$field]) ? $body[$field] : null;
    }

    public function proofHash(): string
    {
        return self::hash($this->proof);
    }

    public static function hash(string $proof): string
    {
        return hash('sha256', $proof);
    }

    /** Kennung in der Form, in der sie gespeichert ist (wie Teilen-Codes). */
    public static function normalizeId(string $id): string
    {
        return ShareService::normalize($id);
    }

    public static function isValidId(string $id): bool
    {
        return 1 === preg_match('/^[0-9A-HJKMNP-TV-Z]{' . self::ID_LENGTH . '}$/', $id);
    }

    public static function isValidProof(mixed $proof): bool
    {
        return \is_string($proof) && 1 === preg_match(self::PROOF_PATTERN, $proof);
    }
}
