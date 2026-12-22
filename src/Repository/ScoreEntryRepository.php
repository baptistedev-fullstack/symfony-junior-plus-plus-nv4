<?php

namespace App\Repository;

use App\Entity\Game;
use App\Entity\ScoreEntry;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ScoreEntry>
 */
class ScoreEntryRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ScoreEntry::class);
    }

    /**
     * Le journal d'un match, le plus récent d'abord.
     *
     * @return list<ScoreEntry>
     */
    public function findLatest(Game $game, int $limit = 20): array
    {
        return $this->createQueryBuilder('e')
            // Chaque ligne affiche son auteur : on le lit avec elle, sans une requête par ligne.
            ->addSelect('referee')
            ->join('e.referee', 'referee')
            ->andWhere('e.game = :game')
            ->setParameter('game', $game)
            ->orderBy('e.occurredAt', 'DESC')
            // Un UUID v7 croît avec le temps : il départage deux lignes de la même seconde.
            ->addOrderBy('e.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
