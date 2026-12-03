<?php

declare(strict_types=1);

namespace App\Sharing;

use App\Encryption\ClientProtocol;
use App\Entity\EncryptionState;
use App\Entity\SyncView;
use App\Entity\User;
use App\Exception\ApiProblemException;
use App\Live\LiveUpdates;
use App\Sync\SyncLimits;
use App\Sync\SyncLock;
use App\Sync\VersionPublisher;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Teilen einzelner Listen (CLAUDE.md 12) ueber Einladungen, die nur einmal
 * gelten und die Rechte des Mitglieds festlegen (CLAUDE.md 15).
 *
 * Jede Aenderung an Mitgliedschaften laeuft unter der exklusiven SyncLock-Sperre
 * und vergibt Versionen in allen betroffenen Konten: Wer beitritt, bekommt die
 * Liste samt Artikeln in seinen Pull; wer den Zugriff verliert, bekommt sie als
 * `revoked`; alle anderen sehen die neue Mitgliederzahl.
 */
final class ShareService
{
    /** Crockford-Base32 ohne I, L, O, U: gut abtippbar, nicht verwechselbar. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    public const CODE_LENGTH = 24;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ListAccess $access,
        private readonly SyncLock $lock,
        private readonly LiveUpdates $live,
    ) {}

    /**
     * Neue Einladung mit den gewaehlten Rechten. Nur der Besitzer.
     *
     * Mitglieder und offene Einladungen zusammen duerfen die Grenze je Liste
     * nicht ueberschreiten: Sonst liessen sich mehr Links verteilen, als je
     * eingeloest werden koennen.
     */
    public function createInvite(
        User $user,
        string $listId,
        Permissions $permissions,
        \DateTimeImmutable $now,
        ?ShortLink $short = null,
    ): Invite {
        return $this->transactional(function (Connection $connection) use (
            $user,
            $listId,
            $permissions,
            $now,
            $short,
        ): Invite {
            $audience = $this->requireOwner($user, $listId);
            $this->purgeExpired($connection, $now);

            $open =
                (int) $connection->fetchOne('SELECT COUNT(*) FROM list_invite WHERE list_id = :list AND redeemed_by_id IS NULL', [
                    'list' => $listId,
                ]);
            if ((\count($audience->members) + $open) >= SyncLimits::MAX_MEMBERS_PER_LIST) {
                throw ApiProblemException::conflict(
                    'Mitglieder und offene Einladungen erreichen zusammen die maximale Zahl an Personen.',
                );
            }

            // Die App erzeugt die Kennung; ist sie (sehr selten) schon vergeben,
            // wuerfelt sie neu.
            if (
                null !== $short
                && false !== $connection->fetchOne('SELECT 1 FROM list_invite WHERE short_id = :id', [
                    'id' => $short->id,
                ])
            ) {
                throw ApiProblemException::conflict('Diese Kurzlink-Kennung ist schon vergeben.');
            }

            return $this->storeInvite($connection, $listId, $permissions, $now, $short);
        });
    }

    /**
     * Das verschluesselte Paeckchen eines Kurzlinks (CLAUDE.md 16), fuer den
     * Beitretenden. Nur mit dem Nachweis aus dem Geheimnis; die Einladung wird
     * dabei nicht verbraucht.
     */
    public function shortInvitePackage(string $shortId, string $proof, \DateTimeImmutable $now): string
    {
        return $this->transactional(function (Connection $connection) use ($shortId, $proof, $now): string {
            $row = $this->findShortInvite($connection, $shortId, $proof);
            if (null !== $row['redeemed_by_id'] || null === $row['sealed']) {
                throw ApiProblemException::inviteUsed('Dieser Link wurde bereits verwendet.');
            }
            if (new \DateTimeImmutable($row['expires_at']) <= $now) {
                throw ApiProblemException::notFound('Unbekannter oder nicht mehr gueltiger Link.');
            }

            return $row['sealed'];
        });
    }

    /**
     * Einen Kurzlink einloesen: wie join(), aber ueber Kennung und Nachweis.
     */
    public function joinShort(User $user, string $shortId, string $proof, Redemption $redemption): string
    {
        $code = $this->transactional(
            fn(Connection $connection): string => $this->findShortInvite($connection, $shortId, $proof)['code'],
        );

        return $this->join($user, $code, $redemption, viaShortLink: true);
    }

    /**
     * Offene, noch nicht abgelaufene Einladungen der Liste. Nur der Besitzer.
     *
     * @return list<Invite>
     */
    public function invites(
        User $user,
        string $listId,
        \DateTimeImmutable $now,
        int $protocol = ClientProtocol::SHORT_LINKS,
    ): array {
        return $this->transactional(function (Connection $connection) use ($user, $listId, $now, $protocol): array {
            $this->requireOwner($user, $listId);

            // Aeltere Apps kennen keine Kurzlinks: Sie wuerden einen QR-Code mit
            // dem nackten Code zeigen, der nicht zum Beitritt fuehrt.
            $shortFilter = $protocol < ClientProtocol::SHORT_LINKS ? ' AND short_id IS NULL' : '';

            /** @var list<array{code: string, can_check: mixed, can_add: mixed, can_edit: mixed, created_at: string, expires_at: string, short_id: string|null}> $rows */
            $rows = $connection->fetchAllAssociative(
                <<<'SQL'
                    SELECT code, can_check, can_add, can_edit, created_at, expires_at, short_id
                    FROM list_invite
                    WHERE list_id = :list AND redeemed_by_id IS NULL AND expires_at > :now
                    SQL . $shortFilter . ' ORDER BY created_at, code',
                ['list' => $listId, 'now' => self::timestamp($now)],
            );

            return array_map(self::invite(...), $rows);
        });
    }

    /** Offene Einladung zurueckziehen. Nur der Besitzer. */
    public function withdrawInvite(User $user, string $listId, string $code): void
    {
        $code = self::normalize($code);

        $this->transactional(function (Connection $connection) use ($user, $listId, $code): void {
            $this->requireOwner($user, $listId);

            $deleted = $connection->executeStatement('DELETE FROM list_invite WHERE code = :code AND list_id = :list AND redeemed_by_id IS NULL', [
                'code' => $code,
                'list' => $listId,
            ]);
            if (0 === $deleted) {
                throw ApiProblemException::notFound('Unbekannte oder schon eingeloeste Einladung.');
            }
        });
    }

    /**
     * Fuer Apps von vor den Rechten (`POST /v1/lists/{id}/share`): eine offene
     * Einladung mit allen Rechten liefern oder anlegen. Auch sie gilt nur einmal.
     */
    public function share(User $user, string $listId, \DateTimeImmutable $now): string
    {
        return $this->transactional(function (Connection $connection) use ($user, $listId, $now): string {
            $this->requireOwner($user, $listId);
            $this->purgeExpired($connection, $now);

            /** @var string|false $code */
            $code = $connection->fetchOne(
                <<<'SQL'
                    SELECT code FROM list_invite
                    WHERE list_id = :list AND redeemed_by_id IS NULL AND short_id IS NULL AND can_check AND can_add AND can_edit
                    ORDER BY created_at DESC, code
                    LIMIT 1
                    SQL,
                ['list' => $listId],
            );

            return \is_string($code) ? $code : $this->storeInvite($connection, $listId, Permissions::all(), $now)->code;
        });
    }

    /**
     * Fuer Apps von vor den Rechten (`…/share/renew`): alle offenen
     * Einladungen zurueckziehen und eine neue mit allen Rechten anlegen.
     * Bestehende Mitglieder bleiben.
     */
    public function renew(User $user, string $listId, \DateTimeImmutable $now): string
    {
        return $this->transactional(function (Connection $connection) use ($user, $listId, $now): string {
            $this->requireOwner($user, $listId);
            $connection->executeStatement('DELETE FROM list_invite WHERE list_id = :list AND redeemed_by_id IS NULL', [
                'list' => $listId,
            ]);

            return $this->storeInvite($connection, $listId, Permissions::all(), $now)->code;
        });
    }

    /** Teilen beenden: alle Einladungen ungueltig, alle Mitglieder verlieren den Zugriff. */
    public function stop(User $user, string $listId): void
    {
        $this->transactional(function (Connection $connection) use ($user, $listId): void {
            $this->lock->exclusive($connection);
            $this->endSharing($connection, $listId, $this->requireOwner($user, $listId));
        });
    }

    /**
     * Eine Einladung einloesen. Sie gilt genau **einmal** (CLAUDE.md 15): Das
     * erste Konto wird Mitglied mit den Rechten der Einladung und sie wird an
     * dieses Konto gebunden; jedes andere bekommt danach `410`.
     *
     * Idempotent fuer alle, die schon Zugriff haben (Besitzer, Mitglieder): Sie
     * bekommen die Listen-ID zurueck, und die Einladung wird nicht verbraucht.
     * So darf ein Mitglied wiederholen, wenn die Antwort verloren ging.
     *
     * Verschluesselte Liste (CLAUDE.md 14): Besitzer und Mitglied muessen beide
     * verschluesselt sein, und das Mitglied liefert den Listenschluessel, mit
     * seinem eigenen Kontoschluessel verpackt ($wrappedKey). Den Schluessel selbst
     * hat es aus dem Link-Fragment; der Server sieht ihn nie.
     *
     * [$viaShortLink]: Eine Einladung mit Kurzlink laesst sich nur so einloesen
     * (joinShort), nicht ueber den Code allein.
     */
    public function join(User $user, string $code, Redemption $redemption, bool $viaShortLink = false): string
    {
        $code = self::normalize($code);
        $now = $redemption->now;
        $wrappedKey = $redemption->wrappedKey;
        $protocol = $redemption->protocol;

        return $this->transactional(function (Connection $connection) use (
            $user,
            $code,
            $now,
            $wrappedKey,
            $protocol,
            $viaShortLink,
        ): string {
            // Die exklusive Sperre serialisiert auch das Einloesen: Zwei Konten
            // koennen dieselbe Einladung nicht beide verbrauchen.
            $this->lock->exclusive($connection);
            $userId = $user->getId()->toRfc4122();

            $invite = $this->findInvite($connection, $code);
            // Ein Kurzlink laesst sich nur mit dem Nachweis aus seinem Geheimnis
            // einloesen (joinShort), nicht ueber den Code allein.
            if (null !== $invite['short_id'] && !$viaShortLink) {
                throw ApiProblemException::notFound('Unbekannter oder nicht mehr gueltiger Teilen-Code.');
            }
            $listId = $invite['list_id'];
            $audience = $this->access->forLists([$listId])[$listId];
            $states = $this->access->encryptionStates([$audience->owner, $userId]);
            $encrypted = EncryptionState::Encrypted === $states[$audience->owner];

            if ($audience->includes($userId)) {
                // Erneuter Beitritt eines Mitglieds mit Schluessel: uebernehmen,
                // damit auch seine anderen Geraete ihn bekommen.
                if ($encrypted && null !== $wrappedKey && $audience->owner !== $userId) {
                    $this->storeMemberKey($connection, $listId, $userId, $wrappedKey);
                }

                return $listId;
            }

            $permissions = self::redeemable($invite, $now, $protocol);

            // Nur zwischen Konten im selben Zustand: Sonst saesse ein Konto in
            // einer Liste, deren Zeilen es weder lesen noch gueltig schreiben
            // kann. Waehrend einer Umstellung gibt es kein Teilen.
            if ($states[$audience->owner] !== $states[$userId] || EncryptionState::Migrating === $states[$userId]) {
                throw ApiProblemException::encryptionRequired(
                    'Diese Liste und dieses Konto sind nicht beide verschluesselt bzw. beide unverschluesselt.',
                );
            }
            if ($encrypted && null === $wrappedKey) {
                throw ApiProblemException::badRequest('"wrappedKey" fehlt: Die Liste ist verschluesselt.');
            }
            $this->guardLimits($audience, $userId);

            $this->addMember(
                $connection,
                $listId,
                $userId,
                new Membership($now, $encrypted ? $wrappedKey : null, $permissions),
            );
            // Das Paeckchen eines Kurzlinks wird nicht mehr gebraucht.
            $connection->executeStatement('UPDATE list_invite SET redeemed_by_id = :user, redeemed_at = :now, sealed = NULL WHERE code = :code', [
                'user' => $userId,
                'now' => self::timestamp($now),
                'code' => $code,
            ]);
            $this->publishJoin($connection, $listId, $audience, $userId);

            return $listId;
        });
    }

    /**
     * @return array{list_id: string, can_check: mixed, can_add: mixed, can_edit: mixed, expires_at: string, redeemed_by_id: string|null, short_id: string|null}
     */
    private function findInvite(Connection $connection, string $code): array
    {
        /** @var array{list_id: string, can_check: mixed, can_add: mixed, can_edit: mixed, expires_at: string, redeemed_by_id: string|null, short_id: string|null}|false $invite */
        $invite = '' === $code
            ? false
            : $connection->fetchAssociative('SELECT list_id, can_check, can_add, can_edit, expires_at, redeemed_by_id, short_id FROM list_invite WHERE code = :code', [
                'code' => $code,
            ]);
        if (false === $invite) {
            throw ApiProblemException::notFound('Unbekannter oder nicht mehr gueltiger Teilen-Code.');
        }

        return $invite;
    }

    /**
     * Die Einladung zu einem Kurzlink, wenn der Nachweis stimmt. Unbekannte
     * Kennung und falscher Nachweis sind von aussen nicht zu unterscheiden.
     *
     * @return array{code: string, expires_at: string, redeemed_by_id: string|null, sealed: string|null, proof_hash: string|null}
     */
    private function findShortInvite(Connection $connection, string $shortId, string $proof): array
    {
        /** @var array{code: string, expires_at: string, redeemed_by_id: string|null, sealed: string|null, proof_hash: string|null}|false $row */
        $row = $connection->fetchAssociative('SELECT code, expires_at, redeemed_by_id, sealed, proof_hash FROM list_invite WHERE short_id = :id', [
            'id' => ShortLink::normalizeId($shortId),
        ]);
        if (
            false === $row
            || null === $row['proof_hash']
            || !hash_equals($row['proof_hash'], ShortLink::hash($proof))
        ) {
            throw ApiProblemException::notFound('Unbekannter oder nicht mehr gueltiger Link.');
        }

        return $row;
    }

    /**
     * Laesst sich die Einladung von einem neuen Konto einloesen? Liefert dann
     * die Rechte, die das Mitglied bekommt.
     *
     * @param array{list_id: string, can_check: mixed, can_add: mixed, can_edit: mixed, expires_at: string, redeemed_by_id: string|null, short_id: string|null} $invite
     */
    private static function redeemable(array $invite, \DateTimeImmutable $now, int $protocol): Permissions
    {
        if (null !== $invite['redeemed_by_id']) {
            throw ApiProblemException::inviteUsed('Dieser Link wurde bereits verwendet.');
        }
        if (new \DateTimeImmutable($invite['expires_at']) <= $now) {
            throw ApiProblemException::notFound('Unbekannter oder nicht mehr gueltiger Teilen-Code.');
        }

        // Eine App, die keine Rechte kennt, boete alles an und behielte
        // abgelehnte Artikel als Geister-Zeilen.
        $permissions = Permissions::fromRow($invite);
        if (!$permissions->isFull() && $protocol < ClientProtocol::PERMISSIONS) {
            throw ApiProblemException::upgradeRequired(
                'Diese Einladung hat eingeschraenkte Rechte. Bitte die App aktualisieren.',
            );
        }

        return $permissions;
    }

    private function addMember(Connection $connection, string $listId, string $userId, Membership $membership): void
    {
        $connection->executeStatement(<<<'SQL'
            INSERT INTO list_member (list_id, user_id, joined_at, wrapped_key, can_check, can_add, can_edit)
            VALUES (:list, :user, :now, :key, :check, :add, :edit)
            SQL, [
            'list' => $listId,
            'user' => $userId,
            'now' => self::timestamp($membership->joinedAt),
            'key' => $membership->wrappedKey,
            'check' => $membership->permissions->check,
            'add' => $membership->permissions->add,
            'edit' => $membership->permissions->edit,
        ], ['check' => ParameterType::BOOLEAN, 'add' => ParameterType::BOOLEAN, 'edit' => ParameterType::BOOLEAN]);
    }

    /**
     * Die Liste fuer alle (neue Mitgliederzahl), danach jeden Artikel fuer das
     * neue Mitglied – in dieser Reihenfolge, damit kein Artikel vor seiner
     * Liste beim Client ankommt.
     */
    private function publishJoin(Connection $connection, string $listId, ListAudience $audience, string $userId): void
    {
        $publisher = VersionPublisher::lock($connection, [...$audience->all(), $userId]);
        $publisher->unrevoke($userId, $listId);

        $joined = new ListAudience($audience->owner, [...$audience->members, $userId]);
        $this->touchList($connection, $publisher, $listId, $joined);
        foreach ($this->access->itemIdsOfList($listId) as $itemId) {
            $publisher->publish(SyncView::KIND_ITEM, $itemId, [$userId]);
        }

        $this->live->queue($publisher->flush($connection));
    }

    private function guardLimits(ListAudience $audience, string $userId): void
    {
        if (\count($audience->members) >= SyncLimits::MAX_MEMBERS_PER_LIST) {
            throw ApiProblemException::conflict('Diese Liste ist bereits mit der maximalen Zahl an Personen geteilt.');
        }
        if ($this->access->countMemberships($userId) >= SyncLimits::MAX_MEMBERSHIPS_PER_USER) {
            throw ApiProblemException::conflict('Maximale Zahl geteilter Listen erreicht.');
        }
    }

    /** Als Mitglied eine geteilte Liste verlassen. */
    public function leave(User $user, string $listId): void
    {
        $this->transactional(function (Connection $connection) use ($user, $listId): void {
            $this->lock->exclusive($connection);
            $userId = $user->getId()->toRfc4122();

            $audience = $this->access->forLists([$listId])[$listId] ?? null;
            if (null === $audience || !$audience->includes($userId)) {
                throw ApiProblemException::notFound('Liste nicht gefunden.');
            }
            if ($audience->owner === $userId) {
                throw ApiProblemException::conflict(
                    'Der Besitzer kann seine Liste nicht verlassen, nur das Teilen beenden.',
                );
            }

            $this->removeMember($connection, $listId, $audience, $userId);
        });
    }

    /**
     * Vor `DELETE /v1/me`: Mitglieder geteilter Listen dieses Kontos verlieren
     * den Zugriff, und aus fremden Listen tritt es aus. Muss in derselben
     * Transaktion laufen wie das Loeschen selbst; die Live-Updates sendet der
     * Aufrufer nach dem Commit (LiveUpdates::around()).
     */
    public function detachAccount(Connection $connection, User $user): void
    {
        $this->lock->exclusive($connection);
        $userId = $user->getId()->toRfc4122();

        foreach ($this->access->forLists($this->access->sharedListIdsOf($userId)) as $listId => $audience) {
            if ($audience->owner === $userId) {
                $publisher = VersionPublisher::lock($connection, $audience->members);
                $items = $this->access->itemIdsOfList($listId);
                foreach ($audience->members as $member) {
                    $publisher->revoke($member, $listId, $items);
                }
                $this->live->queue($publisher->flush($connection));
            } else {
                $this->removeMember($connection, $listId, $audience, $userId);
            }
        }
    }

    /**
     * Fuer die Umstellung auf Verschluesselung (CLAUDE.md 14): **alle**
     * Teilen-Beziehungen des Kontos loesen, ohne Ruecksicht auf die Teilnehmer.
     * Eigene Listen wie „Teilen beenden" (Mitglieder verlieren den Zugriff,
     * Einladungen ungueltig), aus fremden tritt das Konto aus. Ohne das saesse ein
     * verschluesseltes Konto in Klartext-Listen anderer.
     *
     * Der Aufrufer haelt die exklusive Sperre und die Transaktion; die
     * Live-Updates sendet er nach dem Commit (LiveUpdates::around()).
     */
    public function detachForEncryption(Connection $connection, User $user): void
    {
        $userId = $user->getId()->toRfc4122();

        foreach ($this->access->forLists($this->access->sharedListIdsOf($userId)) as $listId => $audience) {
            if ($audience->owner === $userId) {
                $this->endSharing($connection, $listId, $audience);
            } else {
                $this->removeMember($connection, $listId, $audience, $userId);
            }
        }

        // Auch Einladungen, die noch niemand eingeloest hat: Der neue Link muss
        // den Listenschluessel tragen.
        $connection->executeStatement('DELETE FROM list_invite WHERE list_id IN (SELECT id FROM shopping_list WHERE user_id = :user)', [
            'user' => $userId,
        ]);
    }

    public static function normalize(string $code): string
    {
        // Abgetippte Codes: Gruppierung, Kleinschreibung und die bei
        // Crockford-Base32 ueblichen Verwechslungen tolerieren.
        $code = strtoupper(preg_replace('/[\s-]+/', '', $code) ?? '');

        return strtr($code, ['O' => '0', 'I' => '1', 'L' => '1']);
    }

    /** Alle Mitglieder verlieren den Zugriff, alle Einladungen werden ungueltig. */
    private function endSharing(Connection $connection, string $listId, ListAudience $audience): void
    {
        $publisher = VersionPublisher::lock($connection, $audience->all());
        $items = $this->access->itemIdsOfList($listId);
        foreach ($audience->members as $member) {
            $publisher->revoke($member, $listId, $items);
        }
        $this->touchList($connection, $publisher, $listId, new ListAudience($audience->owner));

        $connection->executeStatement('DELETE FROM list_member WHERE list_id = :id', ['id' => $listId]);
        $connection->executeStatement('DELETE FROM list_invite WHERE list_id = :id', ['id' => $listId]);
        $this->live->queue($publisher->flush($connection));
    }

    /**
     * Neuer verpackter Listenschluessel eines Mitglieds; die Liste kommt bei
     * seinen Geraeten mit dem naechsten Pull neu an.
     */
    private function storeMemberKey(Connection $connection, string $listId, string $userId, string $wrappedKey): void
    {
        $connection->executeStatement('UPDATE list_member SET wrapped_key = :key WHERE list_id = :list AND user_id = :user', [
            'key' => $wrappedKey,
            'list' => $listId,
            'user' => $userId,
        ]);
        $publisher = VersionPublisher::lock($connection, [$userId]);
        $publisher->publish(SyncView::KIND_LIST, $listId, [$userId]);
        $this->live->queue($publisher->flush($connection));
    }

    private function removeMember(
        Connection $connection,
        string $listId,
        ListAudience $audience,
        string $memberId,
    ): void {
        $publisher = VersionPublisher::lock($connection, $audience->all());
        $publisher->revoke($memberId, $listId, $this->access->itemIdsOfList($listId));
        $this->touchList($connection, $publisher, $listId, $audience->without($memberId));

        $connection->executeStatement('DELETE FROM list_member WHERE list_id = :list AND user_id = :user', [
            'list' => $listId,
            'user' => $memberId,
        ]);
        // Die eingeloeste Einladung geht mit: Ein neuer Beitritt braucht eine neue.
        $connection->executeStatement('DELETE FROM list_invite WHERE list_id = :list AND redeemed_by_id = :user', [
            'list' => $listId,
            'user' => $memberId,
        ]);
        $this->live->queue($publisher->flush($connection));
    }

    /**
     * Liefert die Liste allen Teilnehmern neu aus, ohne ihren Inhalt zu
     * aendern – fuer die geaenderte Mitgliederzahl.
     */
    private function touchList(
        Connection $connection,
        VersionPublisher $publisher,
        string $listId,
        ListAudience $audience,
    ): void {
        $versions = $publisher->publish(SyncView::KIND_LIST, $listId, $audience->all());
        $connection->executeStatement('UPDATE shopping_list SET server_version = :version WHERE id = :id', [
            'version' => $versions[$audience->owner],
            'id' => $listId,
        ]);
    }

    private function requireOwner(User $user, string $listId): ListAudience
    {
        $audience = $this->access->forLists([$listId])[$listId] ?? null;
        $userId = $user->getId()->toRfc4122();

        if (null === $audience || !$audience->includes($userId)) {
            throw ApiProblemException::notFound('Liste nicht gefunden.');
        }
        if ($audience->owner !== $userId) {
            throw ApiProblemException::forbidden('Nur der Besitzer kann diese Liste teilen.');
        }

        return $audience;
    }

    private function storeInvite(
        Connection $connection,
        string $listId,
        Permissions $permissions,
        \DateTimeImmutable $now,
        ?ShortLink $short = null,
    ): Invite {
        $code = '';
        $bytes = random_bytes(self::CODE_LENGTH);
        for ($i = 0; $i < self::CODE_LENGTH; ++$i) {
            // 256 ist ein Vielfaches von 32: gleichverteilt, 120 Bit insgesamt.
            $code .= self::ALPHABET[\ord($bytes[$i]) % 32];
        }
        $expiresAt = $now->add(new \DateInterval(SyncLimits::INVITE_TTL));

        $connection->executeStatement(<<<'SQL'
            INSERT INTO list_invite (code, list_id, can_check, can_add, can_edit, created_at, expires_at, short_id, proof_hash, sealed)
            VALUES (:code, :list, :check, :add, :edit, :now, :expires, :short, :proof, :sealed)
            SQL, [
            'code' => $code,
            'list' => $listId,
            'check' => $permissions->check,
            'add' => $permissions->add,
            'edit' => $permissions->edit,
            'now' => self::timestamp($now),
            'expires' => self::timestamp($expiresAt),
            'short' => $short?->id,
            'proof' => $short?->proofHash(),
            'sealed' => $short?->sealed,
        ], ['check' => ParameterType::BOOLEAN, 'add' => ParameterType::BOOLEAN, 'edit' => ParameterType::BOOLEAN]);

        return new Invite($code, $permissions, $now, $expiresAt, $short?->id);
    }

    /**
     * Abgelaufene offene Einladungen aller Listen entfernen. Laeuft beim
     * Anlegen einer Einladung mit; ein eigener Wartungs-Job ist nicht noetig.
     */
    private function purgeExpired(Connection $connection, \DateTimeImmutable $now): void
    {
        $connection->executeStatement('DELETE FROM list_invite WHERE redeemed_by_id IS NULL AND expires_at <= :now', [
            'now' => self::timestamp($now),
        ]);
    }

    /**
     * @param array{code: string, can_check: mixed, can_add: mixed, can_edit: mixed, created_at: string, expires_at: string, short_id: string|null} $row
     */
    private static function invite(array $row): Invite
    {
        return new Invite(
            $row['code'],
            Permissions::fromRow($row),
            new \DateTimeImmutable($row['created_at']),
            new \DateTimeImmutable($row['expires_at']),
            $row['short_id'],
        );
    }

    private static function timestamp(\DateTimeImmutable $value): string
    {
        return $value->format('Y-m-d H:i:s.uP');
    }

    /**
     * @template T
     *
     * @param callable(Connection): T $work
     *
     * @return T
     */
    private function transactional(callable $work): mixed
    {
        $connection = $this->em->getConnection();

        return $this->live->around(static fn(): mixed => $connection->transactional(
            static fn(): mixed => $work($connection),
        ));
    }
}
