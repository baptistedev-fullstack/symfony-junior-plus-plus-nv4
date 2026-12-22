<?php

namespace App\Controller;

use App\Entity\Game;
use App\Repository\GameRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class GameController extends AbstractController
{
    #[Route('/', name: 'app_game_index', methods: ['GET'])]
    public function index(GameRepository $games): Response
    {
        return $this->render('game/index.html.twig', ['games' => $games->findByKickoff()]);
    }

    #[Route('/matchs/{id}', name: 'app_game_show', requirements: ['id' => '[1-9]\d{0,9}'], methods: ['GET'])]
    public function show(string $id, GameRepository $games): Response
    {
        $game = (int) $id <= Game::MAX_ID ? $games->find((int) $id) : null;
        if (!$game instanceof Game) {
            throw $this->createNotFoundException();
        }

        return $this->render('game/show.html.twig', ['game' => $game]);
    }
}
