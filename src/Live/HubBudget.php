<?php

namespace App\Live;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Le temps que la publication d'une saisie peut prendre, tous messages ensemble.
 *
 * La publication se fait sous le verrou du match : tant qu'elle dure, les autres saisies de ce match attendent. Une durée
 * maximale PAR message laisserait deux messages lents tenir le verrou deux fois plus longtemps.
 */
final class HubBudget
{
    private ?float $deadline = null;

    public function __construct(#[Autowire('%app.mercure.max_duration%')] private readonly float $total)
    {
    }

    public function start(): void
    {
        $this->deadline = $this->now() + $this->total;
    }

    /**
     * Ce qui reste à dépenser, en secondes (négatif si c'est dépassé) ; null tant que la publication n'a pas commencé.
     */
    public function remaining(): ?float
    {
        return null === $this->deadline ? null : $this->deadline - $this->now();
    }

    // Horloge monotone : hrtime() n'est ni simulée par les tests de l'horloge, ni sensible à un changement d'heure.
    private function now(): float
    {
        return hrtime(true) / 1e9;
    }
}
