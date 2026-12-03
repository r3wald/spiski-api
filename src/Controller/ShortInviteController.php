<?php

declare(strict_types=1);

namespace App\Controller;

use App\Encryption\ClientProtocol;
use App\Entity\User;
use App\Exception\ApiProblemException;
use App\Http\JsonBody;
use App\Sharing\Redemption;
use App\Sharing\ShareService;
use App\Sharing\ShortLink;
use OpenApi\Attributes as OA;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * Kurzlinks einloesen (CLAUDE.md 16): erst das verschluesselte Paeckchen holen,
 * dann mit dem verpackten Listenschluessel beitreten. Beides nur mit dem
 * Nachweis aus dem Geheimnis des Links.
 */
final class ShortInviteController
{
    public function __construct(
        private readonly ShareService $shares,
        private readonly RateLimiterFactoryInterface $shareJoinLimiter,
        private readonly ClockInterface $clock,
    ) {}

    #[Route('/v1/short-invites/{shortId}', name: 'v1_short_invite_package', methods: ['POST'])]
    #[OA\Post(
        summary: 'Paeckchen eines Kurzlinks abrufen',
        description: 'Liefert das verschluesselte Paeckchen (Listenschluessel und Listen-ID). Braucht den Nachweis aus dem Geheimnis des Links; verbraucht die Einladung nicht. Zaehlt zum Limit der Beitrittsversuche.',
        tags: ['Sharing'],
    )]
    #[OA\Parameter(name: 'shortId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ShortInviteProof'))]
    #[OA\Response(
        response: 200,
        description: 'Das Paeckchen',
        content: new OA\JsonContent(ref: '#/components/schemas/ShortInvitePackage'),
    )]
    #[OA\Response(
        response: 400,
        description: 'Nachweis fehlt oder hat das falsche Format',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 404,
        description: 'Kennung unbekannt, Nachweis falsch, abgelaufen oder zurueckgezogen',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 410,
        description: '`invite-used`: schon eingeloest',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 429,
        description: 'Zu viele Versuche, siehe Retry-After',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    public function package(string $shortId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->limit($user);

        return new JsonResponse(['sealed' => $this->shares->shortInvitePackage(
            $shortId,
            ShortLink::proofFrom(JsonBody::of($request)),
            $this->clock->now(),
        )]);
    }

    #[Route('/v1/short-invites/{shortId}/join', name: 'v1_short_invite_join', methods: ['POST'])]
    #[OA\Post(
        summary: 'Kurzlink einloesen',
        description: 'Wie `POST /v1/shares/{code}`, aber ueber Kennung und Nachweis. Gilt einmal; dasselbe Konto darf wiederholen. `wrappedKey` ist der Listenschluessel aus dem Paeckchen, mit dem eigenen Kontoschluessel verpackt.',
        tags: ['Sharing'],
    )]
    #[OA\Parameter(name: 'shortId', in: 'path', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\RequestBody(required: true, content: new OA\JsonContent(ref: '#/components/schemas/ShortInviteJoin'))]
    #[OA\Response(
        response: 200,
        description: 'Beigetreten',
        content: new OA\JsonContent(ref: '#/components/schemas/JoinResult'),
    )]
    #[OA\Response(
        response: 400,
        description: 'Nachweis oder `wrappedKey` fehlt oder hat das falsche Format',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 404,
        description: 'Kennung unbekannt, Nachweis falsch, abgelaufen oder zurueckgezogen',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 409,
        description: 'Zu viele Mitglieder bzw. geteilte Listen, oder `encryption-required`',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 410,
        description: '`invite-used`: von einem anderen Konto eingeloest',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 429,
        description: 'Zu viele Versuche, siehe Retry-After',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    public function join(string $shortId, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $this->limit($user);
        $body = JsonBody::of($request);

        return new JsonResponse(['listId' => $this->shares->joinShort(
            $user,
            $shortId,
            ShortLink::proofFrom($body),
            new Redemption(
                $this->clock->now(),
                ShortLink::sealedFrom($body, 'wrappedKey'),
                ClientProtocol::fromRequest($request),
            ),
        )]);
    }

    /** Wie beim Beitritt per Code: bremst das Raten von Kennungen. */
    private function limit(User $user): void
    {
        $limit = $this->shareJoinLimiter->create(hash('xxh128', $user->getUserIdentifier()))->consume();
        if (!$limit->isAccepted()) {
            throw ApiProblemException::tooManyRequests(
                'Zu viele Beitrittsversuche.',
                $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp(),
            );
        }
    }
}
