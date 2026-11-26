<?php

declare(strict_types=1);

namespace App\Tests\Functional;

/**
 * Gemeinsamer Aufbau der Tests zu geteilten Listen: ein Besitzer mit einer
 * Liste und einem Artikel, ein zweites Konto, das beitreten kann, und die
 * Aufrufe der Teilen-Endpunkte.
 */
abstract class SharingTestCase extends ApiTestCase
{
    protected string $owner;
    protected string $member;
    protected string $listId;
    protected string $itemId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = self::uuid();
        $this->member = self::uuid();
        $this->listId = self::uuid();
        $this->itemId = self::uuid();

        $this->sync($this->owner, [
            'since' => 0,
            'clientId' => self::uuid(),
            'changes' => [
                'lists' => [self::listRow($this->listId, '2026-06-01T10:00:00.000Z', 'Wocheneinkauf')],
                'items' => [self::itemRow($this->itemId, $this->listId, '2026-06-01T10:00:01.000Z', 'Milch')],
            ],
        ]);
        // Das Mitglied hat schon ein Konto, bevor es beitritt.
        $this->sync($this->member, ['since' => 0, 'clientId' => self::uuid()]);
    }

    /**
     * Der alte Endpunkt: eine offene Einladung mit allen Rechten.
     *
     * @return array{code: string, url: string}
     */
    protected function share(string $account, string $listId): array
    {
        $this->shareRequest('POST', '/v1/lists/' . $listId . '/share', $account);
        self::assertResponseIsSuccessful();

        /** @var array{code: string, url: string} */
        return $this->json();
    }

    /**
     * @param array<string, bool> $permissions fehlende Rechte gelten als erlaubt
     *
     * @return array{code: string, url: string, createdAt: string, expiresAt: string, canCheck: bool, canAdd: bool, canEdit: bool}
     */
    protected function invite(array $permissions = [], ?string $listId = null): array
    {
        $this->shareRequest(
            'POST',
            '/v1/lists/' . ($listId ?? $this->listId) . '/invites',
            $this->owner,
            [] === $permissions ? null : $permissions,
        );
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());

        /** @var array{code: string, url: string, createdAt: string, expiresAt: string, canCheck: bool, canAdd: bool, canEdit: bool} */
        return $this->json();
    }

    protected function joinWithCode(string $account, string $code, ?string $protocol = null): string
    {
        $this->shareRequest('POST', '/v1/shares/' . rawurlencode($code), $account, protocol: $protocol);
        self::assertResponseIsSuccessful((string) $this->client->getResponse()->getContent());

        /** @var array{listId: string} $joined */
        $joined = $this->json();

        return $joined['listId'];
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return array<string, mixed>
     */
    protected function push(string $account, array $item): array
    {
        return $this->sync($account, ['since' => 0, 'clientId' => self::uuid(), 'changes' => ['items' => [$item]]]);
    }

    /**
     * @return array{check: bool, add: bool, edit: bool}|null
     */
    protected function permissionsOf(string $account, string $listId): ?array
    {
        $response = $this->sync($account, ['since' => 0, 'clientId' => self::uuid()]);

        /** @var array{check: bool, add: bool, edit: bool}|null */
        return self::findRow($response, 'lists', $listId)['permissions'] ?? null;
    }

    /** Spalte eines Artikels auf dem Server; `false`, wenn es ihn nicht gibt. */
    protected function itemColumn(string $itemId, string $column): mixed
    {
        return $this->connection()->fetchOne('SELECT ' . $column . ' FROM shopping_item WHERE id = ?', [$itemId]);
    }

    protected function cursor(string $account): int
    {
        return (int) $this->sync($account, ['since' => 0, 'clientId' => self::uuid()])['serverCursor'];
    }

    /**
     * @param array<string, mixed>|null $body
     */
    protected function shareRequest(
        string $method,
        string $path,
        string $account,
        ?array $body = null,
        ?string $protocol = null,
    ): void {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $account];
        if (null !== $protocol) {
            $server['HTTP_X_SPISKI_PROTOCOL'] = $protocol;
        }
        if (null !== $body) {
            $server['CONTENT_TYPE'] = 'application/json';
        }

        $this->client->request(
            $method,
            $path,
            server: $server,
            content: null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function json(): array
    {
        /** @var array<string, mixed> */
        return json_decode((string) $this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
    }
}
