<?php

namespace App\Tests\Controller;

use App\Entity\Memory;
use App\Entity\Project;
use App\Entity\Proposal;
use App\Entity\User;
use App\Entity\UserGroup;
use App\Enum\MemoryStatus;
use App\Enum\ProposalKind;
use App\Enum\ProposalStatus;
use App\Enum\UserStatus;
use App\Tests\DatabaseTestTrait;
use App\Tests\LlmTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class ProposalTest extends WebTestCase
{
    use DatabaseTestTrait;
    use LlmTestTrait;

    private KernelBrowser $client;
    private Project $project;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->emptyDatabase();
        $this->project = $this->givenProject();
    }

    public function testLatestProposalsAppearFirstAndAreFilteredByKind(): void
    {
        $this->givenProposal(ProposalKind::Learning, $this->learning('Première proposition.'));
        $this->givenProposal(ProposalKind::Learning, $this->learning('Dernière proposition.'));
        $this->givenPair();

        $crawler = $this->client->request('GET', '/proposals?project=demo&kind=learning');
        self::assertSame(['Dernière proposition.', 'Première proposition.'], $crawler->filter('.review textarea')->each(static fn (Crawler $text): string => $text->text()));
        self::assertSame(['Tout 3', 'Apprentissage 2', 'Doublon 1', 'Contradiction 0'], $crawler->filter('.tabs a')->each(static fn (Crawler $tab): string => $tab->text()));
        self::assertSelectorTextContains('.nav-item__count--alert', '3');
    }

    public function testAConflictReplacesTheMemoryWithTheEditedText(): void
    {
        $current = $this->givenMemory('Le panier expire après 30 minutes.', $this->project);
        $this->givenProposal(ProposalKind::Learning, $this->learning('Le panier expire après une heure.', $current, 'supersedes'));

        $crawler = $this->client->request('GET', '/proposals?project=demo');
        self::assertSelectorTextContains('.review h2', 'Remplacer une mémoire');
        self::assertSelectorTextContains('.review del', 'Le panier expire après 30 minutes.');
        $this->client->submit($crawler->selectButton('Remplacer')->form(['lesson' => 'Le panier expire après 60 minutes.']));

        self::assertResponseRedirects('/proposals?project=demo');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash', 'Le panier expire après 60 minutes.');
        self::assertSelectorTextContains('.empty', 'Rien à valider');

        $current = $this->reload($current);
        self::assertSame([MemoryStatus::Superseded, 'Le panier expire après 60 minutes.'], [$current->getStatus(), $current->getSupersededBy()?->getText()]);
        self::assertSelectorTextContains('.notice', 'Le panier expire après 60 minutes.', $this->client->request('GET', '/memories/'.$current->getId())->html());
    }

    public function testARejectionChangesNothingAndKeepsItsReason(): void
    {
        $current = $this->givenMemory('Le panier expire après 30 minutes.', $this->project);
        $this->givenProposal(ProposalKind::Learning, $this->learning('Le panier expire après une heure.', $current, 'supersedes'));

        $this->client->submit($this->client->request('GET', '/proposals')->selectButton('Rejeter')->form(['reason' => 'too_obvious']));

        self::assertResponseRedirects('/proposals');
        self::assertTrue($this->reload($current)->isActive());
        $proposal = $this->entityManager->getRepository(Proposal::class)->findOneBy([]);
        self::assertSame([ProposalStatus::Rejected, 'too_obvious'], [$proposal?->getStatus(), $proposal?->getPayload()['human_feedback']['rejected_reason']]);
    }

    public function testADuplicateMergesItsProjectsAndFilesIntoTheKeptMemory(): void
    {
        [$kept, $dropped] = $this->givenPair();

        $form = $this->client->request('GET', '/proposals')->selectButton('Garder la sélection')->form();
        $form['keep']->select((string) $kept->getId());
        $this->client->submit($form);

        self::assertResponseRedirects();
        self::assertSame(MemoryStatus::Superseded, $this->reload($dropped)->getStatus());
        $kept = $this->reload($kept);
        self::assertSame([['demo'], ['src/domain/catalog.ts']], [$kept->getProjects()->map(static fn (Project $project): string => $project->getSlug())->getValues(), $kept->getFiles()]);
        self::assertCount(1, $this->client->request('GET', '/memories')->filter('.content .memory-row'));
    }

    public function testAProposalOnAnArchivedMemoryCannotBeApplied(): void
    {
        $current = $this->givenMemory('Le panier expire après 30 minutes.', $this->project);
        $this->givenProposal(ProposalKind::Learning, $this->learning('Le panier n\'expire plus.', $current, 'retracts'));
        $crawler = $this->client->request('GET', '/proposals');
        $current->retract();
        $this->entityManager->flush();

        $this->client->submit($crawler->selectButton('Archiver')->form());
        $this->client->followRedirect();

        self::assertSelectorTextContains('.flash--error', 'archivée entre-temps');
        self::assertSame(ProposalStatus::Pending, $this->entityManager->getRepository(Proposal::class)->findOneBy([])?->getStatus());
    }

    public function testTheSafestProposalsAreAppliedTogether(): void
    {
        $current = $this->givenMemory('Ancienne convention de cache.', $this->project);
        $uncertain = $this->givenMemory('Le panier expire après 30 minutes.', $this->project);
        $this->givenProposal(ProposalKind::Learning, $this->learning('Une nouvelle mémoire.', score: 6.0));
        $this->givenProposal(ProposalKind::Learning, $this->learning('Nouvelle convention de cache.', $current, 'supersedes', 10.0));
        $this->givenProposal(ProposalKind::Learning, $this->learning('Le panier expire après une heure.', $uncertain, 'supersedes', 7.9));
        $this->givenPair();

        $crawler = $this->client->request('GET', '/proposals?project=demo');
        $this->client->submit($crawler->selectButton('Appliquer les 2 plus sûres')->form());
        self::assertResponseRedirects('/proposals?project=demo');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.flash', '2 propositions appliquées.');
        self::assertCount(0, $crawler->filter('form[action^="/proposals/auto-apply"]'));

        $this->entityManager->clear();
        self::assertSame(
            [ProposalStatus::Applied, ProposalStatus::Applied, ProposalStatus::Pending, ProposalStatus::Pending],
            array_map(static fn (Proposal $proposal): ProposalStatus => $proposal->getStatus(), $this->entityManager->getRepository(Proposal::class)->findBy([], ['id' => 'ASC'])),
        );
        self::assertSame('Nouvelle convention de cache.', $this->reload($current)->getSupersededBy()?->getText());
        self::assertTrue($this->reload($uncertain)->isActive());
    }

    public function testDuplicatesAreSearchedOnDemand(): void
    {
        $first = $this->givenMemory('Les remises sont plafonnées à 10 %.', $this->project);
        $second = $this->givenMemory('Remise maximale : 10 %.', $this->project);
        $this->scriptLlm(static fn (): array => ['pairs' => [['a_id' => $first->getId(), 'b_id' => $second->getId(), 'kind' => 'duplicate', 'reason' => 'Même plafond.']]]);

        $this->client->submit($this->client->request('GET', '/proposals?project=demo')->selectButton('Chercher les doublons')->form());

        self::assertResponseRedirects('/proposals?project=demo');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.review h2', 'Deux mémoires disent la même chose');
    }

    public function testAMemberOnlySeesAndDecidesTheProposalsOfTheirProjects(): void
    {
        $other = $this->givenProject('other', 'Other project', '/repos/other');
        $this->entityManager->persist(new Proposal($this->project, ProposalKind::Learning, $this->learning('Pour demo.', score: 9.0)));
        $this->entityManager->persist($hidden = new Proposal($other, ProposalKind::Learning, $this->learning('Pour other.', score: 9.0)));
        $bob = new User('bob@example.com', 'Bob', 'github', 'bob-1');
        $bob->setStatus(UserStatus::Active);
        $group = new UserGroup('Demo team');
        $group->setUsers([$bob]);
        $group->setProjects([$this->project]);
        $this->entityManager->persist($bob);
        $this->entityManager->persist($group);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->client->loginUser($this->entityManager->find(User::class, $bob->getId()));

        $crawler = $this->client->request('GET', '/proposals');
        self::assertSame(['Pour demo.'], $crawler->filter('.review textarea')->each(static fn (Crawler $text): string => $text->text()));
        $token = (string) $crawler->filter('form[action^="/proposals/auto-apply"] input[name="_token"]')->attr('value');

        $this->client->request('POST', '/proposals/'.$hidden->getId().'/apply', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('POST', '/proposals/auto-apply', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', '/proposals/auto-apply?project=other', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);

        $this->client->request('POST', '/proposals/auto-apply', ['_token' => $token]);
        self::assertResponseRedirects('/proposals');
        self::assertSame(['Pour demo.'], array_map(static fn (Memory $memory): string => $memory->getText(), $this->entityManager->getRepository(Memory::class)->findAll()));
    }

    /**
     * @return array{Memory, Memory} the second one is on the project and about a file
     */
    private function givenPair(): array
    {
        $kept = $this->givenMemory('Les remises sont plafonnées à 10 %.');
        $dropped = $this->givenMemory('Remise maximale : 10 %.', $this->project, files: ['src/domain/catalog.ts']);
        $this->givenProposal(ProposalKind::Duplicate, ['a_id' => $dropped->getId(), 'a_text' => $dropped->getText(), 'b_id' => $kept->getId(), 'b_text' => $kept->getText(), 'reason' => 'Même plafond.']);

        return [$kept, $dropped];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function givenProposal(ProposalKind $kind, array $payload): void
    {
        $this->entityManager->persist(new Proposal($this->project, $kind, $payload));
        $this->entityManager->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private function learning(string $lesson, ?Memory $target = null, string $reconciliation = 'new', float $score = 7.5): array
    {
        return [
            'lesson' => $lesson, 'evidence' => 'source', 'type' => 'fact', 'score' => $score,
            'axes' => ['durability' => 8, 'reuse' => 7, 'project_fit' => 8, 'risk' => 7],
            'files' => ['src/domain/catalog.ts'], 'adr' => [],
            'reconciliation' => $reconciliation, 'target_id' => $target?->getId(), 'target_text' => $target?->getText(), 'reason' => '',
            'source' => ['kind' => 'conversation', 'label' => 'test', 'agent' => null, 'session' => null],
        ];
    }
}
