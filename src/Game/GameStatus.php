<?php

namespace App\Game;

/**
 * Les trois états d'un match : un match ne revient jamais en arrière.
 */
enum GameStatus: string
{
    case Scheduled = 'scheduled';
    case Live = 'live';
    case Finished = 'finished';

    public function label(): string
    {
        return match ($this) {
            self::Scheduled => 'À venir',
            self::Live => 'En cours',
            self::Finished => 'Terminé',
        };
    }
}
