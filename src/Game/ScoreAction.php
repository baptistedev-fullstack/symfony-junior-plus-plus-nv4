<?php

namespace App\Game;

/**
 * Ce qu'un arbitre peut faire. La valeur sert dans l'adresse de la saisie et dans le journal.
 */
enum ScoreAction: string
{
    case Start = 'demarrer';
    case HomeGoal = 'but-domicile';
    case AwayGoal = 'but-exterieur';
    case HomeUndo = 'corriger-domicile';
    case AwayUndo = 'corriger-exterieur';
    case Finish = 'terminer';

    public function label(): string
    {
        return match ($this) {
            self::Start => 'Démarrer le match',
            self::HomeGoal => 'But de l\'équipe à domicile',
            self::AwayGoal => 'But de l\'équipe à l\'extérieur',
            self::HomeUndo => 'Corriger : retirer un but à domicile',
            self::AwayUndo => 'Corriger : retirer un but à l\'extérieur',
            self::Finish => 'Terminer le match',
        };
    }
}
