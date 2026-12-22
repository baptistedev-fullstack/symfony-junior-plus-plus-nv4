<?php

namespace App\Live;

/**
 * Les sujets Mercure. Ce sont des identifiants, pas des adresses : rien n'est jamais demandé à scores.example.
 */
final class GameTopics
{
    /** Tous les scores. Public. */
    public const string ALL = 'https://scores.example/matchs';

    /**
     * Le canal d'arbitrage de n'importe quel match, en motif d'adresse (protocole Mercure 1.0) : « :id » vaut UN segment, sans « / ».
     * Il ne couvre donc ni /matchs/1/autre ni /matchs/1/arbitrage/plus. Un seul motif, quel que soit le nombre de matchs :
     * une liste ferait grossir le cookie, qu'un navigateur refuse au-delà de 4 096 octets.
     */
    public const string REFEREEING_PATTERN = self::ALL.'/:id/arbitrage';

    /** Le score d'un match. Public. */
    public static function game(int $id): string
    {
        return self::ALL.'/'.$id;
    }

    /** Le panneau de saisie d'un match, avec le nom des arbitres. PRIVÉ : réservé aux arbitres, jamais envoyé au public. */
    public static function refereeing(int $id): string
    {
        return self::game($id).'/arbitrage';
    }
}
