<?php

namespace App\Tests\Controller;

use App\Entity\Project;
use App\Entity\User;
use App\Entity\UserGroup;
use App\Enum\MemoryType;
use App\Enum\MemoryVisibility;
use App\Enum\UserStatus;
use App\Tests\DatabaseTestTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class PaletteTest extends WebTestCase
{
    use DatabaseTestTrait;

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->emptyDatabase();
        $demo = $this->givenProject();
        $this->givenMemory('Remise demo : recalculée au panier.', $demo, MemoryType::Decision);
        $this->givenMemory('Remise other : jamais cumulée.', $this->givenProject('other', 'Other project', '/repos/other'), MemoryType::Decision);
        $alice = new User('alice@example.com', 'Alice', 'github', 'alice');
        $alice->setStatus(UserStatus::Active);
        $this->entityManager->persist($alice);
        $this->givenMemory('Remise privée de quelqu\'un d\'autre.', $demo)->share(MemoryVisibility::Personal, $alice, null);
        $this->entityManager->flush();
    }

    public function testMemoriesAreSearchedAsTheUserTypes(): void
    {
        self::assertSame(['memories' => []], $this->search('/palette?q=r'));

        $labels = array_column($this->search('/palette?q=remise')['memories'], 'label');
        self::assertContains('Remise demo : recalculée au panier.', $labels);
        self::assertContains('Remise other : jamais cumulée.', $labels);

        $crawler = $this->client->request('GET', '/');
        self::assertCount(1, $crawler->filter('dialog#palette[closedby="any"] input[role="combobox"][aria-controls="palette-list"]'));
        self::assertSelectorTextContains('#palette', 'Other project');
        self::assertSelectorTextContains('#palette', 'Modèles de langage');
    }

    public function testACallerLimitedToSomeProjectsOnlySearchesThem(): void
    {
        $bob = new User('bob@example.com', 'Bob', 'github', 'bob');
        $bob->setStatus(UserStatus::Active);
        $back = new UserGroup('Back');
        $back->setUsers([$bob]);
        $back->getProjects()->add($this->entityManager->getRepository(Project::class)->findOneBy(['slug' => 'demo']));
        $this->entityManager->persist($bob);
        $this->entityManager->persist($back);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->client->loginUser($this->entityManager->find(User::class, $bob->getId()));

        self::assertSame(['Remise demo : recalculée au panier.'], array_column($this->search('/palette?q=remise')['memories'], 'label'));
        self::assertSame(['Remise demo : recalculée au panier.'], array_column($this->search('/palette?q=remise&project=demo')['memories'], 'label'));
        $this->client->request('GET', '/palette?q=remise&project=other');
        self::assertResponseStatusCodeSame(404);

        $crawler = $this->client->request('GET', '/memories?project=demo');
        $palette = $crawler->filter('#palette');
        self::assertStringContainsString('Demo project', $palette->text());
        self::assertStringNotContainsString('Other project', $palette->text());
        self::assertStringNotContainsString('Modèles de langage', $palette->text());
        self::assertSame('demo', $palette->attr('data-palette-project-value'));
    }

    /**
     * @return array{memories: list<array{label: string, url: string}>}
     */
    private function search(string $url): array
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return json_decode((string) $this->client->getResponse()->getContent(), true);
    }
}
