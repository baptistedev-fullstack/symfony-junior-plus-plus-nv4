<?php

namespace App\Game;

use App\Entity\Game;

/**
 * Une saisie refusée : le message est écrit pour l'arbitre et peut être affiché tel quel.
 */
final class ScoreRefused extends \RuntimeException
{
    /**
     * L'arbitre a saisi sur un écran périmé : il lui faut le score actuel, pas celui qu'il avait sous les yeux.
     */
    public static function stale(int $homeScore, int $awayScore): self
    {
        return new self(\sprintf('Le score a changé entre-temps : il est maintenant de %d - %d. Rien n\'a été enregistré.', $homeScore, $awayScore));
    }

    /**
     * L'état et le score décident (Game::allows()) : une correction à zéro a son propre message, car l'état est bon.
     */
    public static function notAllowed(Game $game, ScoreAction $action): self
    {
        if (GameStatus::Live === $game->getStatus() && \in_array($action, [ScoreAction::HomeUndo, ScoreAction::AwayUndo], true)) {
            return new self('Le score est déjà à zéro.');
        }

        return new self(\sprintf('Cette action n\'est pas possible : le match est « %s ».', $game->getStatus()->label()));
    }

    public static function unknownGame(): self
    {
        return new self('Ce match n\'existe pas.');
    }
}
