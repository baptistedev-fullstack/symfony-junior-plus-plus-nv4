<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    public function boot(): void
    {
        // La base garde l'heure UTC sans son fuseau, et Doctrine la relit dans le fuseau par défaut de PHP :
        // on le fixe ici, pour que les dates restent justes quel que soit le php.ini de la machine.
        date_default_timezone_set('UTC');

        parent::boot();
    }

    /**
     * @return list<string> An array of allowed values for APP_ENV
     */
    private function getAllowedEnvs(): array
    {
        return ['prod', 'dev', 'test'];
    }
}
