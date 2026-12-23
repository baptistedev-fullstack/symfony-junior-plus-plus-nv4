<?php

namespace App\Tests\Config;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Le journal de prod : le tampon « fingers_crossed » se vide à la première erreur, donc à chaque échec de publication.
 */
class MonologConfigTest extends TestCase
{
    public function testTheSecurityChannelIsNeverFlushedWithAnError(): void
    {
        $main = Yaml::parseFile(__DIR__.'/../../config/packages/monolog.yaml')['when@prod']['monolog']['handlers']['main'];

        $this->assertSame('fingers_crossed', $main['type']);
        // Le canal « security » écrit « User was reloaded from a user provider » avec l'adresse de l'arbitre connecté : elle ne
        // doit pas partir au journal de prod à chaque échec du hub.
        $this->assertContains('!security', $main['channels']);
        $this->assertContains('!deprecation', $main['channels']);
    }

    public function testSecurityErrorsStillReachTheProdLogWithoutTheMemberAddress(): void
    {
        $handlers = Yaml::parseFile(__DIR__.'/../../config/packages/monolog.yaml')['when@prod']['monolog']['handlers'];

        // Un gestionnaire à part, sans tampon : un tampon (fingers_crossed) viderait aussi les messages « debug » et « info », où
        // le canal security écrit l'adresse du membre. Au niveau « error » seulement : jamais ces messages.
        $security = $handlers['security'];
        $this->assertSame('stream', $security['type']);
        $this->assertSame('php://stderr', $security['path']);
        $this->assertSame('error', $security['level']);
        $this->assertSame(['security'], $security['channels']);
        $this->assertSame('monolog.formatter.json', $security['formatter']);
    }
}
