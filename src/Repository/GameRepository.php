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
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Game::class);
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
