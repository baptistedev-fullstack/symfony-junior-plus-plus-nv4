<?php

namespace App\Repository;

use App\Entity\Game;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Game>
 */
class GameRepository extends ServiceEntityRepository
{
    /** L'identifiant dans une adresse : des chiffres, sans zéro au début, au plus dix. */
    public const string ID_PATTERN = '[1-9]\d{0,9}';

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Game::class);
    }

    /**
     * Le match d'un identifiant pris dans une adresse ; null s'il n'existe pas (ou si le nombre dépasse ce que la base sait compter).
     */
    public function findByPublicId(string $id): ?Game
    {
        return (int) $id <= Game::MAX_ID ? $this->find((int) $id) : null;
    }

    /**
     * Les identifiants de tous les matchs : le cookie de l'arbitre autorise le canal d'arbitrage de chacun.
     *
     * @return list<int>
     */
    public function findAllIds(): array
    {
        return array_values(array_map(intval(...), $this->createQueryBuilder('g')->select('g.id')->orderBy('g.id')->getQuery()->getSingleColumnResult()));
    }

    /**
     * Les matchs par heure de début, le plus proche d'abord.
     *
     * @return list<Game>
     */
    public function findByKickoff(): array
    {
        return $this->findBy([], ['kickoffAt' => 'ASC', 'id' => 'ASC']);
    }
}
