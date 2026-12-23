<?php

namespace App\Game;

use App\Entity\Game;
use App\Entity\Member;
use App\Entity\ScoreEntry;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\ClockInterface;

/**
 * La saisie d'un arbitre : le seul endroit qui écrit un score avec son journal.
 *
 * Deux protections, dans cet ordre. Le contrôle de la version vue par l'arbitre donne le refus le plus utile (le score
 * actuel). La version Doctrine, contrôlée par la base dans l'UPDATE, tient quand deux saisies passent le premier contrôle
 * ensemble : la seconde échoue au flush().
 */
final readonly class Scorekeeper
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private Security $security,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Le match est relu par son identifiant : l'arbitre agit sur l'état de la base, pas sur un objet déjà chargé.
     * Un seul apply() et un seul flush() : la version compte les enregistrements, et la diffusion s'en sert pour ordonner les messages.
     *
     * @param int $seenVersion la version du match sur l'écran de l'arbitre
     *
     * @throws ScoreRefused si la version a changé, si l'action n'est pas permise ou si le match n'existe pas
     */
    public function apply(int $gameId, ScoreAction $action, int $seenVersion): ScoreEntry
    {
        $user = $this->security->getUser();
        if (!$user instanceof Member || null === $user->getId()) {
            throw new \LogicException('Une saisie demande un arbitre connecté.');
        }

        $game = $this->entityManager->find(Game::class, $gameId);
        if (!$game instanceof Game) {
            throw ScoreRefused::unknownGame();
        }
        // Dans cet ordre : une version périmée rend l'action sans objet, et le score actuel est ce qu'il faut dire.
        if ($game->getVersion() !== $seenVersion) {
            throw ScoreRefused::stale($game->getHomeScore(), $game->getAwayScore());
        }
        if (!$game->allows($action)) {
            throw ScoreRefused::notAllowed($game, $action);
        }

        $homeBefore = $game->getHomeScore();
        $awayBefore = $game->getAwayScore();
        $game->apply($action);
        $entry = new ScoreEntry(
            $game,
            $this->entityManager->getReference(Member::class, $user->getId()) ?? throw new \LogicException('Arbitre introuvable.'),
            $action,
            $homeBefore,
            $awayBefore,
            $game->getHomeScore(),
            $game->getAwayScore(),
            $this->clock->now(),
        );
        $this->entityManager->persist($entry);

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            // Une saisie concurrente a écrit entre la lecture et l'écriture. Doctrine a fermé l'EntityManager : le score
            // actuel est relu par la connexion, sans toucher à l'objet, et l'appelant ne doit plus rien faire de Doctrine.
            throw $this->staleAfterLostRace($gameId);
        }

        return $entry;
    }

    private function staleAfterLostRace(int $gameId): ScoreRefused
    {
        $row = $this->entityManager->getConnection()->fetchNumeric('SELECT home_score, away_score FROM game WHERE id = ?', [$gameId]);

        return false === $row ? ScoreRefused::unknownGame() : ScoreRefused::stale((int) $row[0], (int) $row[1]);
    }
}
