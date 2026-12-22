<?php

namespace App\Tests\Support;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Pendant les tests, montre la page d'erreur des visiteurs, et non la page d'exception des développeurs.
 *
 * Avec createClient(['debug' => false]), Symfony ne relirait pas les routes ni les templates modifiés :
 * un test resterait vert sur une ancienne version du site.
 */
final class VisitorErrorPageListener
{
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 4096)]
    public function hideException(RequestEvent $event): void
    {
        $event->getRequest()->attributes->set('showException', false);
    }
}
