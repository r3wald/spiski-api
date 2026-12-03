<?php

declare(strict_types=1);

namespace App\Entity;

use App\Doctrine\DateTimeMsType;
use Doctrine\ORM\Mapping as ORM;

/**
 * Einladung in eine geteilte Liste (CLAUDE.md 15): ein Code, der genau **ein**
 * Konto zum Mitglied macht, mit den Rechten, die der Besitzer gewaehlt hat.
 *
 * Nach dem Einloesen bleibt die Zeile stehen und merkt sich das Konto
 * (`redeemedBy`): So darf dasselbe Konto den Code wiederholen (Antwort verloren,
 * zweites Geraet), waehrend jedes andere abgewiesen wird.
 *
 * Gelesen und geschrieben wird ueber DBAL (App\Sharing\ShareService); die
 * Entity existiert, damit Schema und Migrations zum Mapping passen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'list_invite')]
#[ORM\Index(name: 'idx_list_invite_list', columns: ['list_id'])]
#[ORM\Index(name: 'idx_list_invite_redeemed_by', columns: ['redeemed_by_id'])]
#[ORM\Index(name: 'idx_list_invite_expires_at', columns: ['expires_at'])]
class ListInvite
{
    /** 24 Zeichen Crockford-Base32, 120 Bit. */
    #[ORM\Id]
    #[ORM\Column(length: 32)]
    private string $code;

    #[ORM\ManyToOne(targetEntity: ShoppingList::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ShoppingList $list;

    #[ORM\Column(options: ['default' => true])]
    private bool $canCheck = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $canAdd = true;

    #[ORM\Column(options: ['default' => true])]
    private bool $canEdit = true;

    #[ORM\Column(type: DateTimeMsType::NAME)]
    private \DateTimeImmutable $createdAt;

    /** Gilt nur fuer offene Einladungen; eine eingeloeste laeuft nicht ab. */
    #[ORM\Column(type: DateTimeMsType::NAME)]
    private \DateTimeImmutable $expiresAt;

    /** Das Konto, das die Einladung eingeloest hat; `null` = offen. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?User $redeemedBy = null;

    #[ORM\Column(type: DateTimeMsType::NAME, nullable: true)]
    private ?\DateTimeImmutable $redeemedAt = null;

    /**
     * Kurzlink (CLAUDE.md 16): Kennung aus dem Link, `null` bei langen Links.
     * Eine Einladung mit Kennung laesst sich nur ueber Kennung und Nachweis
     * einloesen, nicht ueber den Code.
     */
    #[ORM\Column(length: 8, unique: true, nullable: true)]
    private ?string $shortId = null;

    /** SHA-256 (hex) des Nachweises aus dem Geheimnis des Kurzlinks. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $proofHash = null;

    /**
     * Listenschluessel und Listen-ID, mit einem aus dem Geheimnis abgeleiteten
     * Schluessel verschluesselt. Wird beim Einloesen geleert.
     */
    #[ORM\Column(length: 256, nullable: true)]
    private ?string $sealed = null;

    public function __construct(
        string $code,
        ShoppingList $list,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $expiresAt,
    ) {
        $this->code = $code;
        $this->list = $list;
        $this->createdAt = $createdAt;
        $this->expiresAt = $expiresAt;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getList(): ShoppingList
    {
        return $this->list;
    }

    public function canCheck(): bool
    {
        return $this->canCheck;
    }

    public function canAdd(): bool
    {
        return $this->canAdd;
    }

    public function canEdit(): bool
    {
        return $this->canEdit;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getRedeemedBy(): ?User
    {
        return $this->redeemedBy;
    }

    public function getRedeemedAt(): ?\DateTimeImmutable
    {
        return $this->redeemedAt;
    }

    public function getShortId(): ?string
    {
        return $this->shortId;
    }

    public function getProofHash(): ?string
    {
        return $this->proofHash;
    }

    public function getSealed(): ?string
    {
        return $this->sealed;
    }
}
