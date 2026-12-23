<?php

namespace App\Live;

use App\Entity\Game;
use App\Repository\ScoreEntryRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Twig\Environment;

/**
 * Publie sur le hub ce qu'une saisie vient de changer : le score pour tout le monde, le panneau de saisie pour les arbitres.
 *
 * À appeler APRÈS l'enregistrement en base et sous le verrou du match : les messages partent dans l'ordre des versions,
 * et le score publié est déjà écrit. Un échec du hub ne fait jamais perdre le score : il est écrit au journal, et publish() dit ce qui manque.
 */
final readonly class LivePublisher
{
    public function __construct(
        private HubInterface $hub,
        private HubBudget $budget,
        private Environment $twig,
        private ScoreEntryRepository $entries,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Les deux messages sont toujours essayés, même si le premier échoue.
     */
    public function publish(Game $game): Delivery
    {
        $id = (int) $game->getId();
        $this->budget->start();

        $score = $this->send([GameTopics::game($id), GameTopics::ALL], false, static fn (Environment $twig): string => $twig->render('live/score.stream.html.twig', ['game' => $game]));
        $panel = $this->send([GameTopics::refereeing($id)], true, fn (Environment $twig): string => $twig->render('live/panel.stream.html.twig', ['game' => $game, 'entries' => $this->entries->findLatest($game)]));

        return match (true) {
            !$score => Delivery::ScoreMissing,
            !$panel => Delivery::ScoreOnly,
            default => Delivery::Complete,
        };
    }

    /**
     * @param list<string>                  $topics
     * @param \Closure(Environment): string $render
     */
    private function send(array $topics, bool $private, \Closure $render): bool
    {
        try {
            $this->hub->publish(new Update($topics, $render($this->twig), $private));

            return true;
        } catch (\Throwable $failure) {
            // Le score est déjà enregistré : rien ne doit remonter. Le journal dit quoi et pourquoi, jamais avec quoi : ni jeton, ni clé,
            // ni contenu du message (le panneau nomme les arbitres), ni l'exception entière (sa trace peut porter les arguments des appels).
            $this->logger->error('Publication Mercure impossible : le score est enregistré, les abonnés ne sont pas prévenus.', [
                'topics' => $topics,
                'private' => $private,
                'error' => $failure::class,
                'reason' => $this->reason($failure),
            ]);

            return false;
        }
    }

    /**
     * Ce qui a échoué, sans rien d'autre : pour une erreur HTTP du hub, le code seulement (« HTTP 401 ») ; pour le reste, les messages
     * de l'exception et de sa cause (« délai dépassé », l'adresse du hub). Le message d'une erreur HTTP porte le titre et le détail
     * d'un corps JSON : un hub qui répète l'en-tête qu'il a reçu ferait écrire le jeton de publication au journal.
     */
    private function reason(\Throwable $failure): string
    {
        $reasons = [];
        for ($current = $failure; null !== $current; $current = $current->getPrevious()) {
            $reasons[] = $current instanceof HttpExceptionInterface ? 'HTTP '.$current->getResponse()->getStatusCode() : $current->getMessage();
        }

        return implode(' < ', $reasons);
    }
}
