<?php

declare(strict_types=1);

namespace App\Controller;

use App\Encryption\ClientProtocol;
use App\Entity\User;
use App\Exception\ApiProblemException;
use App\Http\JsonBody;
use App\Sharing\Invite;
use App\Sharing\Permissions;
use App\Sharing\ShareService;
use App\Sharing\ShortLink;
use App\Sync\SyncLimits;
use OpenApi\Attributes as OA;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Uid\Uuid;

/**
 * Einladungen in geteilte Listen (CLAUDE.md 15): Der Besitzer legt je Einladung
 * fest, was das Mitglied darf; jeder Link gilt nur einmal. Eingeloest wird ueber
 * `POST /v1/shares/{code}` (ShareController).
 */
final class InviteController
{
    public function __construct(
        private readonly ShareService $shares,
        private readonly ClockInterface $clock,
    ) {}

    #[Route('/v1/lists/{id}/invites', name: 'v1_list_invite_create', methods: ['POST'])]
    #[OA\Post(summary: 'Einladung erstellen', description: <<<'TEXT'
        Legt eine Einladung mit den gewaehlten Rechten an. Nur der Besitzer. Der Link gilt **einmal**: Das erste Konto, das ihn einloest, wird Mitglied mit diesen Rechten. Offene Einladungen verfallen nach 24 Stunden.

        Mit `short` entsteht ein **Kurzlink** (`https://<host>/j#<Kennung><Geheimnis>`): Die App erzeugt Kennung und Geheimnis, schickt aber nur die Kennung, einen Nachweis und das verschluesselte Paeckchen (Listenschluessel und Listen-ID). Eingeloest wird ueber `/v1/short-invites/{shortId}`; der Code allein reicht dann nicht.

        Lesen darf jedes Mitglied; die drei Rechte sind frei kombinierbar. Fehlende Felder gelten als `true`.
        TEXT, tags: ['Sharing'])]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\RequestBody(required: false, content: new OA\JsonContent(ref: '#/components/schemas/InviteRequest'))]
    #[OA\Response(
        response: 201,
        description: 'Einladung mit Code und Link',
        content: new OA\JsonContent(ref: '#/components/schemas/Invite'),
    )]
    #[OA\Response(
        response: 400,
        description: 'Body ist kein JSON-Objekt oder ein Recht ist kein Boolean',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 403,
        description: 'Nur der Besitzer darf einladen',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 404,
        description: 'Liste unbekannt oder nicht sichtbar',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 409,
        description: 'Mitglieder und offene Einladungen erreichen zusammen die Grenze von 20, oder die Kurzlink-Kennung ist schon vergeben (neu wuerfeln)',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    public function createInvite(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $invite = $this->shares->createInvite(
            $user,
            $this->listId($id),
            $this->permissions($request),
            $this->clock->now(),
            $this->shortLink($request),
        );

        return new JsonResponse($this->inviteResponse($request, $invite), Response::HTTP_CREATED);
    }

    #[Route('/v1/lists/{id}/invites', name: 'v1_list_invite_list', methods: ['GET'])]
    #[OA\Get(
        summary: 'Offene Einladungen einer Liste',
        description: 'Einladungen, die noch niemand eingeloest hat und die nicht abgelaufen sind. Nur der Besitzer.',
        tags: ['Sharing'],
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Response(
        response: 200,
        description: 'Offene Einladungen, aelteste zuerst',
        content: new OA\JsonContent(ref: '#/components/schemas/InviteList'),
    )]
    #[OA\Response(
        response: 403,
        description: 'Nur der Besitzer',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 404,
        description: 'Liste unbekannt oder nicht sichtbar',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    public function invites(string $id, Request $request, #[CurrentUser] User $user): JsonResponse
    {
        $invites = $this->shares->invites(
            $user,
            $this->listId($id),
            $this->clock->now(),
            ClientProtocol::fromRequest($request),
        );

        return new JsonResponse(['invites' => array_map(fn(Invite $invite): array => $this->inviteResponse(
            $request,
            $invite,
        ), $invites)]);
    }

    #[Route('/v1/lists/{id}/invites/{code}', name: 'v1_list_invite_withdraw', methods: ['DELETE'])]
    #[OA\Delete(
        summary: 'Offene Einladung zurueckziehen',
        description: 'Der Link wird ungueltig. Nur der Besitzer; eine schon eingeloeste Einladung laesst sich so nicht entfernen.',
        tags: ['Sharing'],
    )]
    #[OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))]
    #[OA\Parameter(name: 'code', in: 'path', required: true, schema: new OA\Schema(type: 'string'))]
    #[OA\Response(response: 204, description: 'Zurueckgezogen')]
    #[OA\Response(
        response: 403,
        description: 'Nur der Besitzer',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    #[OA\Response(
        response: 404,
        description: 'Liste oder Einladung unbekannt, oder schon eingeloest',
        content: new OA\JsonContent(ref: '#/components/schemas/Problem'),
    )]
    public function withdrawInvite(string $id, string $code, #[CurrentUser] User $user): Response
    {
        $this->shares->withdrawInvite($user, $this->listId($id), $code);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Optionaler Body `{"canCheck": true, "canAdd": true, "canEdit": true}`.
     * Fehlende Felder gelten als erlaubt: Ohne Body entsteht eine Einladung
     * mit allen Rechten.
     */
    private function permissions(Request $request): Permissions
    {
        $body = JsonBody::of($request);
        $flags = [];
        foreach (['canCheck', 'canAdd', 'canEdit'] as $field) {
            if (!\is_bool($body[$field] ?? true)) {
                throw ApiProblemException::badRequest(\sprintf('"%s" muss true oder false sein.', $field));
            }
            $flags[] = false !== ($body[$field] ?? true);
        }

        return new Permissions($flags[0], $flags[1], $flags[2]);
    }

    /**
     * Optionaler Kurzlink `{"short": {"id", "proof", "sealed"}}` (CLAUDE.md 16).
     */
    private function shortLink(Request $request): ?ShortLink
    {
        $body = JsonBody::of($request);

        return null === ($body['short'] ?? null) ? null : ShortLink::fromRequest($body['short']);
    }

    private function listId(string $id): string
    {
        if (!Uuid::isValid($id)) {
            throw ApiProblemException::notFound('Liste nicht gefunden.');
        }

        return Uuid::fromString($id)->toRfc4122();
    }

    /**
     * @return array<string, mixed>
     */
    private function inviteResponse(Request $request, Invite $invite): array
    {
        $utc = new \DateTimeZone('UTC');

        // Kurzlink: Kennung und Geheimnis haengt die App hinter `#` an; der
        // Server kennt das Geheimnis nicht.
        return [
            'code' => $invite->code,
            'url' => $request->getSchemeAndHttpHost() . (null === $invite->shortId ? '/join/' . $invite->code : '/j'),
            'shortId' => $invite->shortId,
            'createdAt' => $invite->createdAt->setTimezone($utc)->format(SyncLimits::TIMESTAMP_FORMAT),
            'expiresAt' => $invite->expiresAt->setTimezone($utc)->format(SyncLimits::TIMESTAMP_FORMAT),
            'canCheck' => $invite->permissions->check,
            'canAdd' => $invite->permissions->add,
            'canEdit' => $invite->permissions->edit,
        ];
    }
}
