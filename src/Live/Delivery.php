<?php

namespace App\Live;

/**
 * Ce qui est parti au hub après une saisie, pour dire à l'arbitre qui n'a pas été prévenu.
 */
enum Delivery
{
    /** Le score et le panneau. */
    case Complete;
    /** Le score seulement : les spectateurs sont prévenus, pas les autres arbitres (leur journal et leurs boutons). */
    case ScoreOnly;
    /** Pas le score, que le panneau soit parti ou non : les spectateurs ne sont pas prévenus. */
    case ScoreMissing;
}
