<?php

declare(strict_types=1);

namespace App\Tests\Functional;

/**
 * Kurzlinks (CLAUDE.md 16): Einladung mit Kennung, Nachweis und
 * verschluesseltem Paeckchen; abrufen und einloesen nur mit dem Nachweis,
 * einmal, 24 Stunden.
 */
final class ShortInviteTest extends SharingTestCase
{
    private const SEALED = 'v1.AAAAAAAAAAAAAAAA.c2VhbGVkLXBhY2thZ2UtZm9yLXRlc3Rz';
    private const WRAPPED = 'v1.BBBBBBBBBBBBBBBB.d3JhcHBlZC1saXN0LWtleQ';

    public function testCreatingAShortInvite(): void
    {
        $proof = self::proof();
        $invite = $this->shortInvite('KQ7M4TDX', $proof);

        self::assertSame('KQ7M4TDX', $invite['shortId']);
        self::assertStringEndsWith('/j', $invite['url'], 'Kennung und Geheimnis haengt die App hinter # an.');
        self::assertTrue($invite['canCheck']);

        $lifetime =
            new \DateTimeImmutable($invite['expiresAt'])->getTimestamp()
            - new \DateTimeImmutable($invite['createdAt'])->getTimestamp();
        self::assertSame(86_400, $lifetime);

        // Der Server haelt nur den Hash des Nachweises, nie den Nachweis selbst.
        $row = $this->connection()->fetchAssociative('SELECT proof_hash, sealed FROM list_invite WHERE short_id = ?', [
            'KQ7M4TDX',
        ]);
        self::assertIsArray($row);
        self::assertSame(hash('sha256', $proof), $row['proof_hash']);
        self::assertSame(self::SEALED, $row['sealed']);
    }

    public function testThePackageNeedsTheProof(): void
    {
        $proof = self::proof();
        $this->shortInvite('KQ7M4TDX', $proof);

        self::assertSame(['sealed' => self::SEALED], $this->shortRequest($this->member, 'KQ7M4TDX', $proof));
        // Gross-/Kleinschreibung und Bindestriche in der Kennung sind egal.
        self::assertSame(['sealed' => self::SEALED], $this->shortRequest($this->member, 'kq7m-4tdx', $proof));

        // Falscher Nachweis und unbekannte Kennung sehen gleich aus.
        $this->shortRequest($this->member, 'KQ7M4TDX', self::proof());
        self::assertResponseStatusCodeSame(404);
        $this->shortRequest($this->member, 'ZZZZZZZZ', $proof);
        self::assertResponseStatusCodeSame(404);

        $this->shareRequest('POST', '/v1/short-invites/KQ7M4TDX', $this->member, ['proof' => 'zu-kurz']);
        self::assertResponseStatusCodeSame(400);
    }

    public function testJoiningWithAShortLinkWorksOnce(): void
    {
        $proof = self::proof();
        $this->shortInvite('KQ7M4TDX', $proof, ['canEdit' => false]);

        self::assertSame(
            ['listId' => $this->listId],
            $this->shortRequest($this->member, 'KQ7M4TDX', $proof, join: true),
        );
        self::assertSame(
            ['check' => true, 'add' => true, 'edit' => false],
            $this->permissionsOf($this->member, $this->listId),
        );

        // Dasselbe Konto darf wiederholen (Antwort verloren).
        self::assertSame(
            ['listId' => $this->listId],
            $this->shortRequest($this->member, 'KQ7M4TDX', $proof, join: true),
        );

        // Jedes andere Konto: schon verwendet, auch fuer das Paeckchen.
        $stranger = self::uuid();
        $this->shortRequest($stranger, 'KQ7M4TDX', $proof, join: true);
        self::assertResponseStatusCodeSame(410);
        $this->shortRequest($stranger, 'KQ7M4TDX', $proof);
        self::assertResponseStatusCodeSame(410);

        // Das Paeckchen wird nach dem Einloesen nicht mehr gebraucht.
        self::assertNull($this->connection()->fetchOne('SELECT sealed FROM list_invite WHERE short_id = ?', [
            'KQ7M4TDX',
        ]));
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_member'));
    }

    public function testWithoutTheProofNothingWorks(): void
    {
        $proof = self::proof();
        $this->shortInvite('KQ7M4TDX', $proof);

        $this->shortRequest($this->member, 'KQ7M4TDX', self::proof(), join: true);
        self::assertResponseStatusCodeSame(404);

        $this->shareRequest('POST', '/v1/short-invites/KQ7M4TDX/join', $this->member, ['proof' => $proof]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_member'));

        // Auch der Code der Einladung allein fuehrt nicht zum Beitritt.
        $code = (string) $this->connection()->fetchOne('SELECT code FROM list_invite WHERE short_id = ?', ['KQ7M4TDX']);
        $this->shareRequest('POST', '/v1/shares/' . $code, $this->member, protocol: '4');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_member'));
    }

    public function testExpiredAndWithdrawnShortLinksAreGone(): void
    {
        $proof = self::proof();
        $this->shortInvite('KQ7M4TDX', $proof);
        $this->connection()->executeStatement("UPDATE list_invite SET expires_at = now() - interval '1 minute'");

        $this->shortRequest($this->member, 'KQ7M4TDX', $proof);
        self::assertResponseStatusCodeSame(404);
        $this->shortRequest($this->member, 'KQ7M4TDX', $proof, join: true);
        self::assertResponseStatusCodeSame(404);

        $other = self::proof();
        $invite = $this->shortInvite('H7QX2M9K', $other);
        $this->shareRequest('DELETE', '/v1/lists/' . $this->listId . '/invites/' . $invite['code'], $this->owner);
        self::assertResponseStatusCodeSame(204);
        $this->shortRequest($this->member, 'H7QX2M9K', $other);
        self::assertResponseStatusCodeSame(404);
    }

    public function testInvalidShortLinksAreRejected(): void
    {
        foreach ([
            ['id' => 'KURZ', 'proof' => self::proof(), 'sealed' => self::SEALED],
            ['id' => 'KQ7M4TDX', 'proof' => 'kein-nachweis', 'sealed' => self::SEALED],
            ['id' => 'KQ7M4TDX', 'proof' => self::proof(), 'sealed' => 'klartext'],
        ] as $short) {
            $this->shareRequest('POST', '/v1/lists/' . $this->listId . '/invites', $this->owner, ['short' => $short]);
            self::assertResponseStatusCodeSame(400);
        }
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_invite'));

        $this->shortInvite('KQ7M4TDX', self::proof());

        $this->shareRequest('POST', '/v1/lists/' . $this->listId . '/invites', $this->owner, [
            'short' => ['id' => 'KQ7M4TDX', 'proof' => self::proof(), 'sealed' => self::SEALED],
        ]);
        self::assertResponseStatusCodeSame(409);
    }

    public function testOlderAppsDoNotSeeShortLinks(): void
    {
        $this->shortInvite('KQ7M4TDX', self::proof());
        $long = $this->invite();

        $this->shareRequest('GET', '/v1/lists/' . $this->listId . '/invites', $this->owner, protocol: '4');
        /** @var list<array<string, mixed>> $current */
        $current = $this->json()['invites'];
        self::assertCount(2, $current);
        self::assertSame(['KQ7M4TDX', null], array_column($current, 'shortId'));

        $this->shareRequest('GET', '/v1/lists/' . $this->listId . '/invites', $this->owner, protocol: '3');
        /** @var list<array<string, mixed>> $older */
        $older = $this->json()['invites'];
        self::assertSame([$long['code']], array_column($older, 'code'));

        // Der alte Endpunkt liefert nie den Code eines Kurzlinks.
        self::assertSame($long['code'], $this->share($this->owner, $this->listId)['code']);
    }

    /**
     * @param array<string, bool> $permissions
     *
     * @return array{code: string, url: string, shortId: string|null, createdAt: string, expiresAt: string, canCheck: bool}
     */
    private function shortInvite(string $id, string $proof, array $permissions = []): array
    {
        $this->shareRequest(
            'POST',
            '/v1/lists/' . $this->listId . '/invites',
            $this->owner,
            [
                ...$permissions,
                'short' => ['id' => $id, 'proof' => $proof, 'sealed' => self::SEALED],
            ],
            protocol: '4',
        );
        self::assertResponseStatusCodeSame(201, (string) $this->client->getResponse()->getContent());

        /** @var array{code: string, url: string, shortId: string|null, createdAt: string, expiresAt: string, canCheck: bool} */
        return $this->json();
    }

    /**
     * Paeckchen abrufen (`$join` = false) oder einloesen; liefert die Antwort,
     * Statuscode per assertResponse… pruefen.
     *
     * @return array<string, mixed>
     */
    private function shortRequest(string $account, string $id, string $proof, bool $join = false): array
    {
        $this->shareRequest(
            'POST',
            '/v1/short-invites/' . $id . ($join ? '/join' : ''),
            $account,
            $join ? ['proof' => $proof, 'wrappedKey' => self::WRAPPED] : ['proof' => $proof],
            protocol: '4',
        );

        return $this->json();
    }

    private static function proof(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
