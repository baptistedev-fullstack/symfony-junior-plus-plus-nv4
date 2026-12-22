<?php

namespace App\Controller;

use App\Entity\Game;
use App\Game\ScoreAction;
use App\Game\Scorekeeper;
use App\Game\ScoreRefused;
use App\Live\GameTopics;
use App\Live\LivePublisher;
use App\Live\TurboStreamResponse;
use App\Repository\GameRepository;
use App\Repository\ScoreEntryRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Lock;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La saisie des arbitres. Tout ce qui est sous /arbitre exige ROLE_REFEREE (voir security.yaml).
 */
final class RefereeController extends AbstractController
{
    private const string ID = '[1-9]\d{0,9}';

    #[Route('/arbitre/matchs/{id}', name: 'app_referee_game', requirements: ['id' => self::ID], methods: ['GET'])]
    public function show(
        string $id,
        GameRepository $games,
        ScoreEntryRepository $entries,
        #[Autowire('%app.live.renew_after%')]
        int $renewAfter,
    ): Response {
        $game = $this->findGame($id, $games);
        $gameId = (int) $game->getId();

        return $this->render('referee/show.html.twig', [
            'game' => $game,
            'entries' => $entries->findLatest($game),
            // Le score public et le panneau privé : turbo_stream_from() pose le cookie de ces deux sujets, et d'aucun autre.
            'topics' => [GameTopics::game($gameId), GameTopics::refereeing($gameId)],
            // Avant l'expiration du cookie, en millisecondes : voir app.live.renew_after dans config/services.yaml.
            'renewAfter' => $renewAfter * 1000,
        ]);
    }

    /**
     * L'état du match et du panneau pour la page de l'arbitre : les mêmes fragments que ceux du hub (score public, puis panneau privé).
     * Session expirée : la redirection vers la connexion du pare-feu, jamais un fragment (la page le dit, voir live_controller.js).
     */
    #[Route('/arbitre/matchs/{id}/etat', name: 'app_referee_state', requirements: ['id' => self::ID], methods: ['GET'])]
    public function state(string $id, GameRepository $games, ScoreEntryRepository $entries): Response
    {
        $game = $this->findGame($id, $games);

        return new TurboStreamResponse(
            $this->renderView('live/score.stream.html.twig', ['game' => $game])
            .$this->renderView('live/panel.stream.html.twig', ['game' => $game, 'entries' => $entries->findLatest($game)]),
        );
    }

    /**
     * Le verrou du match est pris avant la résolution des arguments, et tenu jusqu'à la fin de la requête : deux saisies
     * du même match passent l'une après l'autre, ET leurs messages partent dans l'ordre des versions (la publication se fait
     * sous le verrou). Il ne protège pas d'un écran périmé : c'est le rôle de la version.
     */
    #[Route('/arbitre/matchs/{id}/{action}', name: 'app_referee_action', requirements: ['id' => self::ID], methods: ['POST'])]
    #[Lock('scores-game-{id}', blocking: true)]
    public function apply(string $id, ScoreAction $action, Request $request, GameRepository $games, Scorekeeper $scorekeeper, LivePublisher $publisher): RedirectResponse
    {
        $gameId = (int) $id;
        if ($gameId > Game::MAX_ID || 0 === $games->count(['id' => $gameId])) {
            throw $this->createNotFoundException();
        }

        // Jeton sans état : le même pour tous, vérifié par l'origine de la requête. Tableau ou absence : refus.
        $token = $request->request->all()['_token'] ?? null;
        if (!\is_string($token) || !$this->isCsrfTokenValid('score', $token)) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        try {
            $entry = $scorekeeper->apply($gameId, $action, $this->seenVersion($request));
            $this->addFlash('success', \sprintf(
                'Enregistré. Le match est « %s », le score est de %d - %d.',
                $entry->getGame()->getStatus()->label(),
                $entry->getHomeScoreAfter(),
                $entry->getAwayScoreAfter(),
            ));
            // Après l'enregistrement : le score est déjà en base quand le hub le reçoit. Un refus ne publie rien.
            if (!$publisher->publish($entry->getGame())) {
                $this->addFlash('warning', 'Score enregistré, mais les spectateurs n\'ont pas pu être prévenus.');
            }
        } catch (ScoreRefused $refused) {
            // Après une course perdue, l'EntityManager est fermé : on ne fait rien d'autre que rediriger.
            $this->addFlash('error', $refused->getMessage());
        }

        return $this->redirectToRoute('app_referee_game', ['id' => $gameId], Response::HTTP_SEE_OTHER);
    }

    private function findGame(string $id, GameRepository $games): Game
    {
        $game = (int) $id <= Game::MAX_ID ? $games->find((int) $id) : null;
        if (!$game instanceof Game) {
            throw $this->createNotFoundException();
        }

        return $game;
    }

    /**
     * La version vue : des chiffres seulement. Absente, vide, négative, décimale ou en tableau : 400, jamais une erreur serveur.
     */
    private function seenVersion(Request $request): int
    {
        $version = $request->request->all()['version'] ?? null;
        if (!\is_string($version) || 1 !== preg_match('/^\d{1,10}$/D', $version)) {
            throw new BadRequestHttpException('La version vue est absente ou invalide.');
        }

        return (int) $version;
    }
}
