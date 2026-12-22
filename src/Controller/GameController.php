<?php

namespace App\Controller;

use App\Entity\Game;
use App\Live\GameTopics;
use App\Live\TurboStreamResponse;
use App\Repository\GameRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class GameController extends AbstractController
{
    private const string ID = '[1-9]\d{0,9}';

    #[Route('/', name: 'app_game_index', methods: ['GET'])]
    public function index(GameRepository $games): Response
    {
        return $this->render('game/index.html.twig', ['games' => $games->findByKickoff(), 'topics' => [GameTopics::ALL]]);
    }

    /**
     * L'état de tous les scores, pour la page qui vient de (re)trouver le direct : un fragment par match, comme en publie le hub,
     * en une seule requête SQL quel que soit le nombre de matchs.
     */
    #[Route('/etat', name: 'app_game_index_state', methods: ['GET'])]
    public function indexState(GameRepository $games): Response
    {
        return new TurboStreamResponse(implode('', array_map(
            fn (Game $game): string => $this->renderView('live/score.stream.html.twig', ['game' => $game]),
            $games->findByKickoff(),
        )));
    }

    #[Route('/matchs/{id}', name: 'app_game_show', requirements: ['id' => self::ID], methods: ['GET'])]
    public function show(string $id, GameRepository $games): Response
    {
        $game = $this->findGame($id, $games);

        return $this->render('game/show.html.twig', ['game' => $game, 'topics' => [GameTopics::game((int) $game->getId())]]);
    }

    #[Route('/matchs/{id}/etat', name: 'app_game_state', requirements: ['id' => self::ID], methods: ['GET'])]
    public function state(string $id, GameRepository $games): Response
    {
        return new TurboStreamResponse($this->renderView('live/score.stream.html.twig', ['game' => $this->findGame($id, $games)]));
    }

    private function findGame(string $id, GameRepository $games): Game
    {
        $game = (int) $id <= Game::MAX_ID ? $games->find((int) $id) : null;
        if (!$game instanceof Game) {
            throw $this->createNotFoundException();
        }

        return $game;
    }
}
