<?php

declare(strict_types=1);

namespace App\Tests\Functional;

/**
 * Einmal-Einladungen (CLAUDE.md 15): anlegen, auflisten, zurueckziehen,
 * einloesen, Ablauf und Grenzen.
 */
final class InviteTest extends SharingTestCase
{
    public function testInviteCanBeRedeemedOnlyOnce(): void
    {
        $code = $this->share($this->owner, $this->listId)['code'];
        $this->joinWithCode($this->member, $code);

        // Ein weitergereichter Link: jedes andere Konto wird abgewiesen.
        $stranger = self::uuid();
        $this->shareRequest('POST', '/v1/shares/' . $code, $stranger);
        self::assertResponseStatusCodeSame(410);
        self::assertSame('https://spiski.app/problems/invite-used', $this->json()['type']);

        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_member'));
        self::assertNull(self::findRow(
            $this->sync($stranger, ['since' => 0, 'clientId' => self::uuid()]),
            'lists',
            $this->listId,
        ));
        self::assertSame(
            $this->member,
            $this->connection()->fetchOne('SELECT redeemed_by_id FROM list_invite WHERE code = ?', [$code]),
        );
    }

    public function testOwnerDoesNotConsumeAnInvite(): void
    {
        $code = $this->share($this->owner, $this->listId)['code'];

        // Der Besitzer oeffnet seinen eigenen Link: Er bleibt fuer das
        // eigentliche Mitglied gueltig.
        self::assertSame($this->listId, $this->joinWithCode($this->owner, $code));
        self::assertSame($this->listId, $this->joinWithCode($this->member, $code));
    }

    public function testInviteDefaultsToAllPermissionsAndExpiresAfterADay(): void
    {
        $invite = $this->invite();

        self::assertMatchesRegularExpression('/^[0-9A-HJKMNP-TV-Z]{24}$/', $invite['code']);
        self::assertStringEndsWith('/join/' . $invite['code'], $invite['url']);
        self::assertTrue($invite['canCheck']);
        self::assertTrue($invite['canAdd']);
        self::assertTrue($invite['canEdit']);

        $lifetime =
            new \DateTimeImmutable($invite['expiresAt'])->getTimestamp()
            - new \DateTimeImmutable($invite['createdAt'])->getTimestamp();
        self::assertSame(86_400, $lifetime, 'Einladungen gelten 24 Stunden (CLAUDE.md 16).');
    }

    public function testOnlyTheOwnerInvitesAndPermissionsMustBeBooleans(): void
    {
        $this->joinWithCode($this->member, $this->share($this->owner, $this->listId)['code']);

        $this->shareRequest('POST', '/v1/lists/' . $this->listId . '/invites', $this->member);
        self::assertResponseStatusCodeSame(403);
        $this->shareRequest('GET', '/v1/lists/' . $this->listId . '/invites', $this->member);
        self::assertResponseStatusCodeSame(403);
        $this->shareRequest('POST', '/v1/lists/' . $this->listId . '/invites', self::uuid());
        self::assertResponseStatusCodeSame(404);

        $this->shareRequest('POST', '/v1/lists/' . $this->listId . '/invites', $this->owner, ['canEdit' => 'nein']);
        self::assertResponseStatusCodeSame(400);
    }

    public function testOpenInvitesAreListedAndCanBeWithdrawn(): void
    {
        $used = $this->invite();
        $open = $this->invite(['canEdit' => false]);
        $this->joinWithCode($this->member, $used['code']);

        $this->shareRequest('GET', '/v1/lists/' . $this->listId . '/invites', $this->owner);
        self::assertResponseIsSuccessful();
        /** @var list<array<string, mixed>> $invites */
        $invites = $this->json()['invites'];
        self::assertCount(1, $invites, 'Eingeloeste Einladungen sind nicht mehr offen.');
        self::assertSame($open['code'], $invites[0]['code']);
        self::assertFalse($invites[0]['canEdit']);
        self::assertSame($open['expiresAt'], $invites[0]['expiresAt']);

        $path = '/v1/lists/' . $this->listId . '/invites/';
        $this->shareRequest('DELETE', $path . $open['code'], $this->member);
        self::assertResponseStatusCodeSame(403);
        $this->shareRequest('DELETE', $path . $open['code'], $this->owner);
        self::assertResponseStatusCodeSame(204);
        $this->shareRequest('DELETE', $path . $open['code'], $this->owner);
        self::assertResponseStatusCodeSame(404);
        $this->shareRequest('DELETE', $path . $used['code'], $this->owner);
        self::assertResponseStatusCodeSame(404, 'Eine eingeloeste Einladung laesst sich nicht zurueckziehen.');

        $this->shareRequest('POST', '/v1/shares/' . $open['code'], self::uuid(), protocol: '3');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_member'));
    }

    public function testExpiredInviteIsNeitherListedNorRedeemable(): void
    {
        $invite = $this->invite();
        $this->connection()->executeStatement("UPDATE list_invite SET expires_at = now() - interval '1 minute'");

        $this->shareRequest('POST', '/v1/shares/' . $invite['code'], $this->member);
        self::assertResponseStatusCodeSame(404);

        $this->shareRequest('GET', '/v1/lists/' . $this->listId . '/invites', $this->owner);
        self::assertSame([], $this->json()['invites']);

        // Die naechste Einladung raeumt die abgelaufene weg.
        $this->invite();
        self::assertSame(1, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_invite'));
    }

    public function testMembersAndOpenInvitesShareTheLimit(): void
    {
        $this->joinWithCode($this->member, $this->invite()['code']);
        for ($i = 0; $i < 19; ++$i) {
            $this->invite();
        }

        $this->shareRequest('POST', '/v1/lists/' . $this->listId . '/invites', $this->owner);
        self::assertResponseStatusCodeSame(409);
    }

    public function testRestrictedInviteNeedsAnAppThatKnowsPermissions(): void
    {
        $code = $this->invite(['canEdit' => false])['code'];

        // Ohne Header und mit Protokoll 2: Die App boete alles an.
        foreach ([null, '2'] as $protocol) {
            $this->shareRequest('POST', '/v1/shares/' . $code, $this->member, protocol: $protocol);
            self::assertResponseStatusCodeSame(426);
            self::assertSame('https://spiski.app/problems/upgrade-required', $this->json()['type']);
        }
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_member'));

        // Der fehlgeschlagene Versuch hat die Einladung nicht verbraucht.
        self::assertSame($this->listId, $this->joinWithCode($this->member, $code, protocol: '3'));
    }

    public function testRejoiningAfterLeavingNeedsANewInvite(): void
    {
        $code = $this->share($this->owner, $this->listId)['code'];
        $this->joinWithCode($this->member, $code);
        $this->shareRequest('DELETE', '/v1/lists/' . $this->listId . '/membership', $this->member);
        $cursor = $this->cursor($this->member);

        // Die eingeloeste Einladung ist mit dem Austritt verfallen.
        $this->shareRequest('POST', '/v1/shares/' . $code, $this->member);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(0, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_invite'));

        $this->joinWithCode($this->member, $this->share($this->owner, $this->listId)['code']);
        $response = $this->sync($this->member, ['since' => $cursor, 'clientId' => self::uuid()]);

        self::assertSame([], $response['revokedLists']);
        self::assertNotNull(self::findRow($response, 'lists', $this->listId));
        self::assertNotNull(self::findRow($response, 'items', $this->itemId));
    }

    public function testRenewWithdrawsOpenInvitesButKeepsMembers(): void
    {
        $this->joinWithCode($this->member, $this->share($this->owner, $this->listId)['code']);
        $old = $this->share($this->owner, $this->listId)['code'];
        $restricted = $this->invite(['canEdit' => false])['code'];

        $this->shareRequest('POST', '/v1/lists/' . $this->listId . '/share/renew', $this->owner);
        self::assertResponseIsSuccessful();
        /** @var array{code: string} $renewed */
        $renewed = $this->json();
        $new = $renewed['code'];
        self::assertNotSame($old, $new);

        foreach ([$old, $restricted] as $withdrawn) {
            $this->shareRequest('POST', '/v1/shares/' . $withdrawn, self::uuid(), protocol: '3');
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame($this->listId, $this->joinWithCode(self::uuid(), $new));
        self::assertSame(2, (int) $this->connection()->fetchOne('SELECT COUNT(*) FROM list_member'));
    }
}
