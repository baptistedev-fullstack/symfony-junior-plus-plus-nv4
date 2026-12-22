<?php

namespace App\Tests\E2E;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Panther\Client;

/**
 * Un Chrome lancé par Panther, avec son profil temporaire. close() le ferme et efface le profil : elle peut être appelée plusieurs fois.
 */
final class Browser
{
    private bool $closed = false;

    public function __construct(
        private readonly Client $client,
        private readonly string $profile,
        private readonly string $name,
    ) {
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        try {
            // Ferme Chrome ET chromedriver (le gestionnaire de Panther).
            $this->client->quit();
        } catch (\Throwable) {
            // Déjà fermé, ou planté : le profil est effacé quand même.
        }
        (new Filesystem())->remove($this->profile);
    }

    /** Une capture de l'onglet courant et le journal de la console, dans $folder. */
    public function capture(string $folder): void
    {
        if ($this->closed) {
            return;
        }
        try {
            $this->client->takeScreenshot(\sprintf('%s/%s.png', $folder, $this->name));
        } catch (\Throwable $e) {
            file_put_contents(\sprintf('%s/%s.png.txt', $folder, $this->name), 'Capture impossible : '.$e->getMessage());
        }
        try {
            $lines = [];
            foreach ($this->client->getWebDriver()->manage()->getLog('browser') as $entry) {
                $lines[] = \sprintf('%s [%s] %s', date('H:i:s', (int) ($entry['timestamp'] / 1000)), $entry['level'], $entry['message']);
            }
            file_put_contents(\sprintf('%s/%s.console.log', $folder, $this->name), implode("\n", $lines)."\n");
        } catch (\Throwable $e) {
            file_put_contents(\sprintf('%s/%s.console.log', $folder, $this->name), 'Journal illisible : '.$e->getMessage());
        }
    }
}
