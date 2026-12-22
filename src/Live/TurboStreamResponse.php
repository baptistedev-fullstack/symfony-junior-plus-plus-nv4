<?php

namespace App\Live;

use Symfony\Component\HttpFoundation\Response;

/**
 * La réponse des adresses d'état : des fragments Turbo Stream, les mêmes que ceux du hub, que la page applique elle-même
 * pour rattraper ce qu'elle a manqué. Jamais gardée en cache : elle dit l'état d'« maintenant ».
 */
final class TurboStreamResponse extends Response
{
    public function __construct(string $fragments)
    {
        parent::__construct($fragments, self::HTTP_OK, ['Content-Type' => 'text/vnd.turbo-stream.html']);
        $this->headers->set('Cache-Control', 'no-store');
    }
}
