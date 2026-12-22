<?php

namespace App\Entity;

use App\Game\GameStatus;
use App\Game\ScoreAction;
use App\Repository\GameRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Un match. « Match » est un mot réservé de PHP : l'entité s'appelle Game.
 *
 * Seul apply() change l'état ou le score. Il ne sait ni qui saisit, ni ce que l'arbitre voyait à l'écran, ni le journal :
 * c'est le rôle de Scorekeeper.
 */
#[ORM\Entity(repositoryClass: GameRepository::class)]
class Game
{
    /** Le plus grand identifiant d'une colonne integer de PostgreSQL : au-delà, une requête échouerait au lieu de ne rien trouver. */
    public const int MAX_ID = 2147483647;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: GameStatus::class)]
    private GameStatus $status = GameStatus::Scheduled;

    #[ORM\Column]
    private int $homeScore = 0;

    #[ORM\Column]
    private int $awayScore = 0;

    /**
     * Compte les enregistrements (pas les actions : deux apply() avant un flush() ne montent la version que d'un cran) : Doctrine refuse d'écraser un match modifié entre-temps (OptimisticLockException).
     */
    #[ORM\Column(type: Types::INTEGER)]
    #[ORM\Version]
    private int $version = 1;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $kickoffAt;

    public function __construct(
        #[ORM\Column(length: 60)]
        private string $homeTeam,
        #[ORM\Column(length: 60)]
        private string $awayTeam,
        \DateTimeImmutable $kickoffAt,
    ) {
        // Doctrine enregistre l'heure sans fuseau : on convertit une fois pour toutes en UTC.
        $this->kickoffAt = $kickoffAt->setTimezone(new \DateTimeZone('UTC'));
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getHomeTeam(): string
    {
        return $this->homeTeam;
    }

    public function getAwayTeam(): string
    {
        return $this->awayTeam;
    }

    public function getKickoffAt(): \DateTimeImmutable
    {
        return $this->kickoffAt;
    }

    public function getStatus(): GameStatus
    {
        return $this->status;
    }

    public function getHomeScore(): int
    {
        return $this->homeScore;
    }

    public function getAwayScore(): int
    {
        return $this->awayScore;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * L'état ET le score décident : une correction à zéro est refusée, sinon le score passerait sous zéro.
     */
    public function allows(ScoreAction $action): bool
    {
        return match ($action) {
            ScoreAction::Start => GameStatus::Scheduled === $this->status,
            ScoreAction::HomeGoal, ScoreAction::AwayGoal, ScoreAction::Finish => GameStatus::Live === $this->status,
            ScoreAction::HomeUndo => GameStatus::Live === $this->status && $this->homeScore > 0,
            ScoreAction::AwayUndo => GameStatus::Live === $this->status && $this->awayScore > 0,
        };
    }

    /**
     * @throws \LogicException si l'action n'est pas permise : l'appelant demande d'abord allows()
     */
    public function apply(ScoreAction $action): void
    {
        if (!$this->allows($action)) {
            throw new \LogicException(\sprintf('L\'action « %s » n\'est pas permise sur un match « %s » (score %d - %d).', $action->value, $this->status->label(), $this->homeScore, $this->awayScore));
        }

        match ($action) {
            ScoreAction::Start => $this->status = GameStatus::Live,
            ScoreAction::HomeGoal => ++$this->homeScore,
            ScoreAction::AwayGoal => ++$this->awayScore,
            ScoreAction::HomeUndo => --$this->homeScore,
            ScoreAction::AwayUndo => --$this->awayScore,
            ScoreAction::Finish => $this->status = GameStatus::Finished,
        };
    }
}
