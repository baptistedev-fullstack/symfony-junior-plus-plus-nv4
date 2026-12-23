<?php

namespace App\Controller;

use App\Entity\Game;
use App\Game\ScoreAction;
use App\Game\Scorekeeper;
use App\Game\ScoreRefused;
use App\Live\Delivery;
use App\Live\GameTopics;
use App\Live\LivePublisher;
use App\Live\TurboStreamResponse;
use App\Repository\GameRepository;
use App\Repository\ScoreEntryRepository;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\Lock;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Mercure\Authorization;
use Symfony\Component\Mercure\Exception\RuntimeException as MercureRuntimeException;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Routing\Attribute\Route;

/**
 * La saisie des arbitres. Tout ce qui est sous /arbitre exige ROLE_REFEREE (voir security.yaml).
 */
final class RefereeController extends AbstractController
{
    #[Route('/arbitre/matchs/{id}', name: 'app_referee_game', requirements: ['id' => GameRepository::ID_PATTERN], methods: ['GET'])]
    public function show(
        string $id,
        Request $request,
        Authorization $authorization,
        LoggerInterface $logger,
        GameRepository $games,
        ScoreEntryRepository $entries,
        #[Autowire('%app.live.renew_after%')]
        int $renewAfter,
        #[Autowire('%app.live.renew_limit%')]
        int $renewLimit,
    ): Response {
        $game = $this->findGame($id, $games);
        $gameId = (int) $game->getId();

        // Le cookie est unique par navigateur. turbo_stream_from() le pose pour les deux sujets de cette page ; ce droit-ci s'y ajoute
        // (les grants se cumulent) : le canal d'arbitrage de TOUS les matchs, par un motif. Sans lui, un second onglet ou un retour
        // arrière vers un autre match remplacerait le cookie, et ce match-ci se reconnecterait sans droit sur son panneau.
        try {
            $authorization->setCookie($request, [new Grant([Grant::ACTION_SUBSCRIBE], ['urlpattern' => [GameTopics::REFEREEING_PATTERN]])]);
        } catch (MercureRuntimeException $e) {
            // Page ouverte sur un autre hôte que le hub : pas de cookie possible. Comme pour turbo_stream_from() (ux_turbo.yaml), la page
            // s'affiche sans flux et un avertissement va au journal ; toute autre erreur reste une erreur.
            if (!str_starts_with($e->getMessage(), 'Unable to create authorization cookie for a hub on the different second-level domain')) {
                throw $e;
            }
            $logger->warning('The Mercure cookie of the referee page cannot be created for the domain of the page: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }

        return $this->render('referee/show.html.twig', [
            'game' => $game,
            'entries' => $entries->findLatest($game),
            // Ce à quoi la page s'abonne : le score public et le panneau privé de CE match.
            'topics' => [GameTopics::game($gameId), GameTopics::refereeing($gameId)],
            // Avant l'expiration du cookie, en millisecondes : voir app.live.renew_after et app.live.renew_limit dans config/services.yaml.
            'renewAfter' => $renewAfter * 1000,
            'renewLimit' => $renewLimit * 1000,
        ]);
    }

    /**
     * L'état du match et du panneau pour la page de l'arbitre : les mêmes fragments que ceux du hub (score public, puis panneau privé).
     * Session expirée : la redirection vers la connexion du pare-feu, jamais un fragment (la page le dit, voir live_controller.js).
     */
    #[Route('/arbitre/matchs/{id}/etat', name: 'app_referee_state', requirements: ['id' => GameRepository::ID_PATTERN], methods: ['GET'])]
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
    #[Route('/arbitre/matchs/{id}/{action}', name: 'app_referee_action', requirements: ['id' => GameRepository::ID_PATTERN], methods: ['POST'])]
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
            $warning = match ($publisher->publish($entry->getGame())) {
                Delivery::Complete => null,
                Delivery::ScoreOnly => 'Score enregistré et envoyé aux spectateurs, mais les autres arbitres n\'ont pas pu être prévenus.',
                Delivery::ScoreMissing => 'Score enregistré, mais les spectateurs n\'ont pas pu être prévenus.',
            };
            if (null !== $warning) {
                $this->addFlash('warning', $warning);
            }
        } catch (ScoreRefused $refused) {
            // Après une course perdue, l'EntityManager est fermé : on ne fait rien d'autre que rediriger.
            $this->addFlash('error', $refused->getMessage());
        }

        return $this->redirectToRoute('app_referee_game', ['id' => $gameId], Response::HTTP_SEE_OTHER);
    }

    private function findGame(string $id, GameRepository $games): Game
    {
        return $games->findByPublicId($id) ?? throw $this->createNotFoundException();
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
