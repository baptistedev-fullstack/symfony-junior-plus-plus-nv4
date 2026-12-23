<?php

namespace App\DataFixtures;

use App\Entity\Game;
use App\Entity\Member;
use App\Entity\ScoreEntry;
use App\Game\ScoreAction;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Données de démonstration, sans hasard et à horloge fixe : deux chargements donnent les mêmes matchs.
 * Chaque match est joué action par action, comme le fera la saisie de l'arbitre : le journal mène au score,
 * et la version du match compte les enregistrements (un par action ici, car chaque action a son flush()).
 */
class AppFixtures extends Fixture
{
    /** Mot de passe commun, réservé au développement : il est publié dans le README. */
    public const string PASSWORD = 'motdepasse';

    public function __construct(private readonly UserPasswordHasherInterface $hasher)
    {
    }

    public function load(ObjectManager $manager): void
    {
        $karim = $this->member($manager, 'karim@example.com', 'Karim Benali', [Member::ROLE_REFEREE]);
        $lea = $this->member($manager, 'lea@example.com', 'Léa Moreau', [Member::ROLE_REFEREE]);
        $this->member($manager, 'nina@example.com', 'Nina Petit');

        // En cours, avec une correction : 3 - 1, puis un but retiré.
        $this->play($manager, 'Lyon', 'Nantes', '2027-01-09 19:00:00 UTC', [
            [ScoreAction::Start, $karim, 0],
            [ScoreAction::HomeGoal, $karim, 12],
            [ScoreAction::AwayGoal, $lea, 27],
            [ScoreAction::HomeGoal, $karim, 41],
            [ScoreAction::HomeGoal, $lea, 63],
            [ScoreAction::HomeUndo, $karim, 65],
        ]);
        // En cours, tout juste commencé. Le nom contient une apostrophe et une esperluette : il doit être échappé partout.
        $this->play($manager, 'Racing d\'Arras & Artois', 'AS Saint-Étienne', '2027-01-09 19:30:00 UTC', [
            [ScoreAction::Start, $lea, 0],
        ]);
        $this->play($manager, 'Marseille', 'Lille', '2027-01-09 14:00:00 UTC', [
            [ScoreAction::Start, $lea, 0],
            [ScoreAction::AwayGoal, $lea, 33],
            [ScoreAction::AwayGoal, $karim, 58],
            [ScoreAction::AwayUndo, $karim, 60],
            [ScoreAction::Finish, $lea, 95],
        ]);
        $this->play($manager, 'Bordeaux', 'Toulouse', '2027-01-10 15:00:00 UTC', []);
        $this->play($manager, 'Rennes', 'Monaco', '2027-01-10 20:00:00 UTC', []);
    }

    /**
     * Joue un match action par action. Chaque action est enregistrée seule, par son propre flush() : la version, qui compte les enregistrements, monte d'un cran à chaque fois.
     *
     * @param list<array{ScoreAction, Member, int}> $steps l'action, l'arbitre, et les minutes écoulées depuis le coup d'envoi
     */
    private function play(ObjectManager $manager, string $homeTeam, string $awayTeam, string $kickoff, array $steps): void
    {
        $kickoffAt = new \DateTimeImmutable($kickoff);
        $manager->persist($game = new Game($homeTeam, $awayTeam, $kickoffAt));
        $manager->flush();

        foreach ($steps as [$action, $referee, $minutes]) {
            $homeBefore = $game->getHomeScore();
            $awayBefore = $game->getAwayScore();
            $game->apply($action);
            $manager->persist(new ScoreEntry($game, $referee, $action, $homeBefore, $awayBefore, $game->getHomeScore(), $game->getAwayScore(), $kickoffAt->modify(\sprintf('+%d minutes', $minutes))));
            $manager->flush();
        }
    }

    /**
     * @param list<string> $roles
     */
    private function member(ObjectManager $manager, string $email, string $displayName, array $roles = []): Member
    {
        $member = new Member($email, $displayName, $roles);
        $member->setPassword($this->hasher->hashPassword($member, self::PASSWORD));
        $manager->persist($member);

        return $member;
    }
}
