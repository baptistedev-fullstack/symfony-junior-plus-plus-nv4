<?php

namespace App\Entity;

use App\Game\ScoreAction;
use App\Repository\ScoreEntryRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * Une ligne du journal d'un match : qui a fait quoi, et le score avant et après. Aucun modificateur : l'application
 * n'en corrige ni n'en supprime aucune.
 */
#[ORM\Entity(repositoryClass: ScoreEntryRepository::class)]
class ScoreEntry
{
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    private readonly Uuid $id;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private readonly \DateTimeImmutable $occurredAt;

    public function __construct(
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private readonly Game $game,
        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false)]
        private readonly Member $referee,
        #[ORM\Column(length: 20, enumType: ScoreAction::class)]
        private readonly ScoreAction $action,
        #[ORM\Column]
        private readonly int $homeScoreBefore,
        #[ORM\Column]
        private readonly int $awayScoreBefore,
        #[ORM\Column]
        private readonly int $homeScoreAfter,
        #[ORM\Column]
        private readonly int $awayScoreAfter,
        \DateTimeImmutable $occurredAt,
    ) {
        // L'identifiant existe avant l'enregistrement, et un UUID v7 croît avec le temps : il départage deux lignes de la même seconde.
        $this->id = Uuid::v7();
        // Doctrine enregistre l'heure sans fuseau : on convertit une fois pour toutes en UTC.
        $this->occurredAt = $occurredAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getGame(): Game
    {
        return $this->game;
    }

    public function getReferee(): Member
    {
        return $this->referee;
    }

    public function getAction(): ScoreAction
    {
        return $this->action;
    }

    public function getHomeScoreBefore(): int
    {
        return $this->homeScoreBefore;
    }

    public function getAwayScoreBefore(): int
    {
        return $this->awayScoreBefore;
    }

    public function getHomeScoreAfter(): int
    {
        return $this->homeScoreAfter;
    }

    public function getAwayScoreAfter(): int
    {
        return $this->awayScoreAfter;
    }

    public function getOccurredAt(): \DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
