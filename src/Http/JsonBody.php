<?php

declare(strict_types=1);

namespace App\Http;

use App\Exception\ApiProblemException;
use Symfony\Component\HttpFoundation\Request;

/**
 * Optionaler JSON-Body kleiner Endpunkte (Teilen, Einladungen): ein Objekt
 * oder gar nichts.
 */
final class JsonBody
{
    private function __construct() {}

    /**
     * @return array<array-key, mixed> leer, wenn der Request keinen Body hat
     */
    public static function of(Request $request): array
    {
        $content = trim($request->getContent());
        if ('' === $content) {
            return [];
        }

        try {
            return self::object(json_decode($content, true, 4, \JSON_THROW_ON_ERROR));
        } catch (\JsonException) {
            throw ApiProblemException::badRequest('Request-Body ist kein gueltiges JSON.');
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function object(mixed $body): array
    {
        if (!\is_array($body)) {
            throw ApiProblemException::badRequest('Request-Body muss ein JSON-Objekt sein.');
        }

        return $body;
    }
}
