<?php

declare(strict_types=1);

namespace App\Tests\Functional;

/**
 * Rechte je Mitglied (CLAUDE.md 15): die Feldmaske im Sync. Was ein Mitglied
 * nicht aendern darf, bleibt Serverstand. Alle Kombinationen: PermissionMatrixTest.
 */
final class PermissionTest extends SharingTestCase
{
    public function testMemberGetsThePermissionsOfTheInvite(): void
    {
        $invite = $this->invite(['canAdd' => false, 'canEdit' => false]);
        self::assertTrue($invite['canCheck']);
        self::assertFalse($invite['canAdd']);
        self::assertFalse($invite['canEdit']);

        $this->joinWithCode($this->member, $invite['code'], protocol: '3');

        self::assertSame(
            ['check' => true, 'add' => false, 'edit' => false],
            $this->permissionsOf($this->member, $this->listId),
        );
        self::assertSame(
            ['check' => true, 'add' => true, 'edit' => true],
            $this->permissionsOf($this->owner, $this->listId),
            'Der Besitzer darf immer alles.',
        );
    }

    public function testCheckOnlyMemberChangesNothingButTheCheckmark(): void
    {
        $this->joinWithCode(
            $this->member,
            $this->invite(['canAdd' => false, 'canEdit' => false])['code'],
            protocol: '3',
        );
        $ownerCursor = $this->cursor($this->owner);

        // Der Push traegt mehr als den Haken: anderer Name, andere Position,
        // geloescht. Uebernommen wird nur der Haken.
        $row = self::itemRow(
            $this->itemId,
            $this->listId,
            '2026-06-02T10:00:00.000Z',
            'Etwas anderes',
            '2026-06-02T10:00:00.000Z',
        );
        $row['isChecked'] = true;
        $row['sortOrder'] = 5;
        $response = $this->push($this->member, $row);

        self::assertTrue(self::findPushResult($response, 'items', $this->itemId)['accepted'] ?? false);
        $echo = self::findRow($response, 'items', $this->itemId);
        self::assertNotNull($echo);
        self::assertTrue($echo['isChecked']);
        self::assertSame('Milch', $echo['name']);
        self::assertSame(0, $echo['sortOrder']);
        self::assertNull($echo['deletedAt']);
        self::assertSame('2026-06-02T10:00:00.000Z', $echo['updatedAt']);

        $ownerView = $this->sync($this->owner, ['since' => $ownerCursor, 'clientId' => self::uuid()]);
        $seen = self::findRow($ownerView, 'items', $this->itemId);
        self::assertNotNull($seen);
        self::assertTrue($seen['isChecked']);
        self::assertSame('Milch', $seen['name']);
        self::assertTrue($seen['changedByOther']);

        // Aendert sich kein erlaubtes Feld, wird nichts geschrieben: keine neue
        // Version, keine Benachrichtigung beim Besitzer.
        $ownerCursor = $this->cursor($this->owner);
        $row['updatedAt'] = '2026-06-02T11:00:00.000Z';
        $row['name'] = 'Noch etwas';
        $response = $this->push($this->member, $row);

        self::assertSame('forbidden', self::findPushResult($response, 'items', $this->itemId)['reason'] ?? null);
        self::assertSame('Milch', self::findRow($response, 'items', $this->itemId)['name'] ?? null);
        self::assertSame($ownerCursor, $this->cursor($this->owner));
        self::assertNull(self::findRow($this->sync($this->owner, [
            'since' => $ownerCursor,
            'clientId' => self::uuid(),
        ]), 'items', $this->itemId));
    }

    public function testEditWithoutCheckKeepsTheCheckmark(): void
    {
        $this->joinWithCode($this->member, $this->invite(['canCheck' => false])['code'], protocol: '3');

        $checked = self::itemRow($this->itemId, $this->listId, '2026-06-02T10:00:00.000Z', 'Milch');
        $checked['isChecked'] = true;
        $this->push($this->owner, $checked);

        // Das Mitglied benennt um und schickt dabei einen entfernten Haken mit.
        $response = $this->push(
            $this->member,
            self::itemRow($this->itemId, $this->listId, '2026-06-02T11:00:00.000Z', 'Hafermilch'),
        );

        self::assertTrue(self::findPushResult($response, 'items', $this->itemId)['accepted'] ?? false);
        $echo = self::findRow($response, 'items', $this->itemId);
        self::assertSame('Hafermilch', $echo['name'] ?? null);
        self::assertTrue($echo['isChecked'] ?? null, 'Der Haken des Besitzers bleibt.');
    }

    public function testNewItemWithoutCheckPermissionStartsUnchecked(): void
    {
        $this->joinWithCode(
            $this->member,
            $this->invite(['canCheck' => false, 'canEdit' => false])['code'],
            protocol: '3',
        );

        $bread = self::uuid();
        $row = self::itemRow($bread, $this->listId, '2026-06-02T10:00:00.000Z', 'Brot');
        $row['isChecked'] = true;
        $response = $this->push($this->member, $row);

        self::assertTrue(self::findPushResult($response, 'items', $bread)['accepted'] ?? false);
        self::assertFalse(self::findRow($response, 'items', $bread)['isChecked'] ?? null);
    }

    public function testStaleStillBeatsThePermissionMask(): void
    {
        $this->joinWithCode(
            $this->member,
            $this->invite(['canAdd' => false, 'canEdit' => false])['code'],
            protocol: '3',
        );

        // Aelter als der Serverstand: wie immer `stale`, kein Schreibvorgang.
        $row = self::itemRow($this->itemId, $this->listId, '2026-05-01T10:00:00.000Z', 'Milch');
        $row['isChecked'] = true;
        $response = $this->push($this->member, $row);

        self::assertSame('stale', self::findPushResult($response, 'items', $this->itemId)['reason'] ?? null);
        self::assertFalse($this->itemColumn($this->itemId, 'is_checked'));
    }

    public function testMovingNeedsEditInTheSourceAndAddInTheTarget(): void
    {
        $target = self::uuid();
        $this->sync($this->owner, [
            'since' => 0,
            'clientId' => self::uuid(),
            'changes' => ['lists' => [self::listRow($target, '2026-06-01T10:00:00.000Z', 'Naechste Woche')]],
        ]);

        // In der Quelle darf das Mitglied alles, im Ziel nichts anlegen.
        $this->joinWithCode($this->member, $this->invite()['code']);
        $this->joinWithCode($this->member, $this->invite(['canAdd' => false], $target)['code'], protocol: '3');

        $response = $this->push(
            $this->member,
            self::itemRow($this->itemId, $target, '2026-06-02T10:00:00.000Z', 'Milch'),
        );
        self::assertSame('forbidden', self::findPushResult($response, 'items', $this->itemId)['reason'] ?? null);
        self::assertSame($this->listId, $this->itemColumn($this->itemId, 'list_id'));

        // Umgekehrt: Im Ziel darf es anlegen, in der Quelle aber nur abhaken.
        // Die listId zaehlt dann nicht, der Artikel bleibt, wo er ist.
        $other = self::uuid();
        $this->sync($other, ['since' => 0, 'clientId' => self::uuid()]);
        $second = self::uuid();
        $third = self::uuid();
        $moved = self::uuid();
        $this->sync($this->owner, [
            'since' => 0,
            'clientId' => self::uuid(),
            'changes' => [
                'lists' => [
                    self::listRow($second, '2026-06-01T10:00:00.000Z', 'Quelle'),
                    self::listRow($third, '2026-06-01T10:00:00.000Z', 'Ziel'),
                ],
                'items' => [self::itemRow($moved, $second, '2026-06-01T10:00:01.000Z', 'Eier')],
            ],
        ]);
        $this->joinWithCode(
            $other,
            $this->invite(['canAdd' => false, 'canEdit' => false], $second)['code'],
            protocol: '3',
        );
        $this->joinWithCode($other, $this->invite([], $third)['code']);

        $row = self::itemRow($moved, $third, '2026-06-02T10:00:00.000Z', 'Eier');
        $row['isChecked'] = true;
        $response = $this->push($other, $row);
        self::assertTrue(self::findPushResult($response, 'items', $moved)['accepted'] ?? false);
        self::assertSame($second, $this->itemColumn($moved, 'list_id'));
        self::assertSame($second, self::findRow($response, 'items', $moved)['listId'] ?? null);
        self::assertTrue($this->itemColumn($moved, 'is_checked'));
    }
}
