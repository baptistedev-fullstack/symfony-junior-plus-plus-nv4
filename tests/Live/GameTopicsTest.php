<?php

namespace App\Tests\Live;

use App\Live\GameTopics;
use PHPUnit\Framework\TestCase;

class GameTopicsTest extends TestCase
{
    public function testTheTopicsAreTheOnesOfTheDesign(): void
    {
        $this->assertSame('https://scores.example/matchs', GameTopics::ALL);
        $this->assertSame('https://scores.example/matchs/12', GameTopics::game(12));
        $this->assertSame('https://scores.example/matchs/12/arbitrage', GameTopics::refereeing(12));
    }

    public function testTwoGamesNeverShareATopic(): void
    {
        $topics = [GameTopics::ALL, GameTopics::game(1), GameTopics::game(12), GameTopics::refereeing(1), GameTopics::refereeing(12)];

        $this->assertSame($topics, array_values(array_unique($topics)));
    }
}
