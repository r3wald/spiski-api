<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Rechte je Mitglied (CLAUDE.md 15): abhaken, hinzufuegen, bearbeiten – frei
 * kombinierbar und im Sync je Zeile durchgesetzt.
 */
final class PermissionMatrixTest extends SharingTestCase
{
    /**
     * Alle acht Kombinationen der drei Rechte gegen Anlegen, Abhaken und
     * Bearbeiten. Lesen darf jedes Mitglied.
     */
    #[DataProvider('permissionCombinations')]
    public function testEveryCombinationOfPermissionsIsEnforced(bool $check, bool $add, bool $edit): void
    {
        $this->joinWithCode(
            $this->member,
            $this->invite(['canCheck' => $check, 'canAdd' => $add, 'canEdit' => $edit])['code'],
            protocol: '3',
        );

        $fresh = $this->sync($this->member, ['since' => 0, 'clientId' => self::uuid()]);
        self::assertSame('Milch', self::findRow($fresh, 'items', $this->itemId)['name'] ?? null, 'Lesen immer.');

        // Anlegen.
        $bread = self::uuid();
        $response = $this->push(
            $this->member,
            self::itemRow($bread, $this->listId, '2026-06-02T10:00:00.000Z', 'Brot'),
        );
        self::assertSame($add, self::findPushResult($response, 'items', $bread)['accepted'] ?? null);
        self::assertSame(!$add, 'forbidden' === (self::findPushResult($response, 'items', $bread)['reason'] ?? null));
        self::assertSame($add, false !== $this->itemColumn($bread, 'name'));

        // Abhaken: nur der Haken aendert sich im Push. Wer bearbeiten, aber
        // nicht abhaken darf, schreibt die Zeile, der Haken bleibt aber.
        $checked = self::itemRow($this->itemId, $this->listId, '2026-06-02T11:00:00.000Z', 'Milch');
        $checked['isChecked'] = true;
        $response = $this->push($this->member, $checked);
        self::assertSame($check || $edit, self::findPushResult($response, 'items', $this->itemId)['accepted'] ?? null);
        self::assertSame($check, $this->itemColumn($this->itemId, 'is_checked'));
        self::assertSame(
            $check,
            self::findRow($response, 'items', $this->itemId)['isChecked'] ?? null,
            'Echo = Serverstand',
        );

        // Bearbeiten: Name und Reihenfolge, der Haken bleibt wie er ist.
        $renamed = self::itemRow($this->itemId, $this->listId, '2026-06-02T12:00:00.000Z', 'Hafermilch');
        $renamed['isChecked'] = $check;
        $renamed['sortOrder'] = 7;
        $response = $this->push($this->member, $renamed);
        self::assertSame($edit, self::findPushResult($response, 'items', $this->itemId)['accepted'] ?? null);
        self::assertSame(
            !$edit,
            'forbidden' === (self::findPushResult($response, 'items', $this->itemId)['reason'] ?? null),
        );
        self::assertSame($edit, 'Hafermilch' === $this->itemColumn($this->itemId, 'name'));
        self::assertSame(!$edit, 'Milch' === $this->itemColumn($this->itemId, 'name'));
        self::assertSame($edit, 7 === $this->itemColumn($this->itemId, 'sort_order'));
        self::assertSame($edit, 'Hafermilch' === (self::findRow($response, 'items', $this->itemId)['name'] ?? null));

        // Loeschen zaehlt zu Bearbeiten.
        $deleted = self::itemRow(
            $this->itemId,
            $this->listId,
            '2026-06-02T13:00:00.000Z',
            'Hafermilch',
            '2026-06-02T13:00:00.000Z',
        );
        $deleted['isChecked'] = $check;
        $deleted['sortOrder'] = 7;
        $response = $this->push($this->member, $deleted);
        self::assertSame($edit, self::findPushResult($response, 'items', $this->itemId)['accepted'] ?? null);
        self::assertSame($edit, null !== $this->itemColumn($this->itemId, 'deleted_at'));
    }

    /**
     * @return iterable<string, array{bool, bool, bool}>
     */
    public static function permissionCombinations(): iterable
    {
        yield 'nur lesen' => [false, false, false];
        yield 'edit' => [false, false, true];
        yield 'add' => [false, true, false];
        yield 'add+edit' => [false, true, true];
        yield 'check' => [true, false, false];
        yield 'check+edit' => [true, false, true];
        yield 'check+add' => [true, true, false];
        yield 'check+add+edit' => [true, true, true];
    }
}
