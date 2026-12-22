<?php

namespace App\Tests\E2E;

use Symfony\Component\Filesystem\Exception\IOException;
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
            (new Filesystem())->remove($this->profile);
        } catch (\Throwable) {
            $this->removeProfileOfADyingChrome();
        }
    }

    /**
     * Chrome est planté, ou interrompu par le même Ctrl-C que les tests : il écrit encore un instant dans son profil, qui réapparaîtrait
     * après avoir été effacé. On recommence jusqu'à ce qu'il ne revienne plus, trois secondes au plus.
     */
    private function removeProfileOfADyingChrome(): void
    {
        for ($tries = 0; $tries < 6; ++$tries) {
            try {
                (new Filesystem())->remove($this->profile);
            } catch (IOException) {
                // Un fichier créé pendant l'effacement : le prochain tour l'enlèvera.
            }
            usleep(500_000);
            if (!is_dir($this->profile)) {
                return;
            }
        }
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
