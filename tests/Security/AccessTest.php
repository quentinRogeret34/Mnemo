<?php

namespace App\Tests\Security;

use App\Entity\ApiKey;
use App\Entity\Memory;
use App\Entity\Project;
use App\Entity\User;
use App\Entity\UserGroup;
use App\Enum\MemoryType;
use App\Enum\UserStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class AccessTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $_SERVER['APP_ACCESS_ROLE'] = $_ENV['APP_ACCESS_ROLE'] = 'ROLE_USER';
        $_SERVER['APP_ADMIN_EMAILS'] = $_ENV['APP_ADMIN_EMAILS'] = 'admin@example.com';
        $this->client = self::createClient();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->executeStatement('TRUNCATE project, memory, api_key, app_user, user_group RESTART IDENTITY CASCADE');
        foreach (['demo', 'other'] as $slug) {
            $this->entityManager->persist(new Project($slug, ucfirst($slug), '/repos/'.$slug));
        }
        $this->entityManager->flush();
    }

    protected function tearDown(): void
    {
        $_SERVER['APP_ACCESS_ROLE'] = $_ENV['APP_ACCESS_ROLE'] = 'PUBLIC_ACCESS';
        $_SERVER['APP_ADMIN_EMAILS'] = $_ENV['APP_ADMIN_EMAILS'] = '';
        parent::tearDown();
    }

    public function testFrontRequiresLoginOnceAccessIsRestricted(): void
    {
        $this->client->request('GET', '/dashboard');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorExists('input[name="_password"]');

        $this->client->loginUser(new InMemoryUser('admin', '', ['ROLE_USER', 'ROLE_SUPER_ADMIN']));
        $this->client->request('GET', '/dashboard');
        self::assertResponseIsSuccessful();
    }

    public function testApiRequiresAValidKeyLimitedToItsProjects(): void
    {
        $this->client->request('GET', '/api/context?cwd=/repos/demo');
        self::assertResponseStatusCodeSame(401);

        $this->client->loginUser(new InMemoryUser('admin', '', ['ROLE_USER', 'ROLE_SUPER_ADMIN']));
        $crawler = $this->client->request('GET', '/settings/keys');
        $crawler = $this->client->submit($crawler->selectButton('Créer la clé')->form(['name' => 'laptop', 'projects' => ['demo']]));
        $token = $crawler->filter('#new-token')->text();
        self::assertStringStartsWith('gk_', $token);
        self::assertSame(ApiKey::hash($token), $this->entityManager->getRepository(ApiKey::class)->findOneBy(['name' => 'laptop'])->getTokenHash());
        $this->client->restart();

        $this->client->request('GET', '/api/context?cwd=/repos/demo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();
        self::assertSame('demo', json_decode((string) $this->client->getResponse()->getContent(), true)['project']);

        $this->client->request('GET', '/api/context?cwd=/repos/other', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertNull(json_decode((string) $this->client->getResponse()->getContent(), true)['project']);
        $this->client->request('GET', '/api/context?cwd=/repos/new&repository=github.com/acme/new', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertNull(json_decode((string) $this->client->getResponse()->getContent(), true)['project']);
        self::assertSame(2, $this->entityManager->getRepository(Project::class)->count([]));

        $this->client->request('GET', '/api/context?cwd=/repos/demo', server: ['HTTP_AUTHORIZATION' => 'Bearer gk_wrong']);
        self::assertResponseStatusCodeSame(401);

        $this->client->loginUser(new InMemoryUser('admin', '', ['ROLE_USER', 'ROLE_SUPER_ADMIN']));
        $crawler = $this->client->request('GET', '/settings/keys');
        $this->client->submit($crawler->selectButton('Révoquer')->form());
        $this->client->restart();
        $this->client->request('GET', '/api/context?cwd=/repos/demo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(401);
    }

    public function testApiKeyProjectsCanBeUpdatedAfterCreationAndSwitchedToAllProjects(): void
    {
        $this->entityManager->persist(new Project('third', 'Third', '/repos/third'));
        $this->entityManager->flush();

        $this->client->loginUser(new InMemoryUser('admin', '', ['ROLE_USER', 'ROLE_SUPER_ADMIN']));
        $crawler = $this->client->request('GET', '/settings/keys');
        $crawler = $this->client->submit($crawler->selectButton('Créer la clé')->form(['name' => 'agent', 'projects' => ['demo']]));
        $token = $crawler->filter('#new-token')->text();
        $key = $this->entityManager->getRepository(ApiKey::class)->findOneBy(['name' => 'agent']);
        self::assertNotNull($key);
        $keyId = $key->getId();

        // Add a second project a posteriori
        $form = $crawler->filter('#key-projects-'.$keyId.' form')->selectButton('Enregistrer')->form(['projects' => ['demo', 'other']]);
        $this->client->submit($form);
        self::assertResponseRedirects('/settings/keys');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('table tbody tr', 'Demo, Other');

        $this->client->restart();
        $this->client->request('GET', '/api/context?cwd=/repos/other', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertSame('other', json_decode((string) $this->client->getResponse()->getContent(), true)['project']);
        $this->client->request('GET', '/api/context?cwd=/repos/third', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertNull(json_decode((string) $this->client->getResponse()->getContent(), true)['project']);

        // Switch the key to "All projects"
        $this->client->loginUser(new InMemoryUser('admin', '', ['ROLE_USER', 'ROLE_SUPER_ADMIN']));
        $crawler = $this->client->request('GET', '/settings/keys');
        $form = $crawler->filter('#key-projects-'.$keyId.' form')->selectButton('Enregistrer')->form(['all_projects' => '1']);
        $this->client->submit($form);
        self::assertResponseRedirects('/settings/keys');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('table tbody tr', 'Tous les projets');

        $this->client->restart();
        $this->client->request('GET', '/api/context?cwd=/repos/third', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertSame('third', json_decode((string) $this->client->getResponse()->getContent(), true)['project']);

        // Narrow an "All projects" key back down to a single project
        $this->client->loginUser(new InMemoryUser('admin', '', ['ROLE_USER', 'ROLE_SUPER_ADMIN']));
        $crawler = $this->client->request('GET', '/settings/keys');
        $form = $crawler->filter('#key-projects-'.$keyId.' form')->selectButton('Enregistrer')->form(['projects' => [false, 'other']]);
        $this->client->submit($form);
        self::assertResponseRedirects('/settings/keys');
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('table tbody tr', 'Other');

        $this->client->restart();
        $this->client->request('GET', '/api/context?cwd=/repos/demo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertNull(json_decode((string) $this->client->getResponse()->getContent(), true)['project']);
        $this->client->request('GET', '/api/context?cwd=/repos/other', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertSame('other', json_decode((string) $this->client->getResponse()->getContent(), true)['project']);

        // A scoped user cannot edit someone else's key nor attach an out-of-scope project to their own key
        $bob = $this->member('bob', 'demo');
        [$bobKey] = ApiKey::generate('bob-key');
        $bobKey->setOwner($bob);
        $bobKey->addProject($this->entityManager->getRepository(Project::class)->findOneBy(['slug' => 'demo']));
        $this->entityManager->persist($bobKey);
        $this->entityManager->flush();
        $bobKeyId = $bobKey->getId();
        $this->entityManager->clear();

        $this->client->loginUser($this->entityManager->find(User::class, $bob->getId()));
        $crawler = $this->client->request('GET', '/settings/keys');
        $bobCsrf = (string) $crawler->filter('#key-projects-'.$bobKeyId.' input[name="_token"]')->attr('value');

        // Cannot touch admin's key
        $this->client->request('POST', '/settings/keys/'.$keyId.'/projects', ['_token' => $bobCsrf, 'all_projects' => '1']);
        self::assertResponseStatusCodeSame(404);

        // Submitting an out-of-scope project slug does not attach it
        $this->client->request('POST', '/settings/keys/'.$bobKeyId.'/projects', ['_token' => $bobCsrf, 'projects' => ['demo', 'other']]);
        self::assertResponseRedirects('/settings/keys');
        $this->entityManager->clear();
        $reloaded = $this->entityManager->find(ApiKey::class, $bobKeyId);
        self::assertSame(['demo'], $reloaded->getProjects()->map(static fn (Project $p): string => $p->getSlug())->getValues());

        // A revoked key cannot have its projects modified
        $reloaded->revoke();
        $this->entityManager->flush();
        $this->client->request('POST', '/settings/keys/'.$bobKeyId.'/projects', ['_token' => $bobCsrf, 'all_projects' => '1']);
        self::assertResponseRedirects('/settings/keys');
        $this->entityManager->clear();
        self::assertSame(['demo'], $this->entityManager->find(ApiKey::class, $bobKeyId)->getProjects()->map(static fn (Project $p): string => $p->getSlug())->getValues());
    }

    public function testTheKeysOfADisabledUserStopWorking(): void
    {
        $bob = $this->member('bob', 'demo');
        [$key, $token] = ApiKey::generate('laptop');
        $key->setOwner($bob);
        $this->entityManager->persist($key);
        $this->entityManager->flush();
        $this->client->request('GET', '/api/context?cwd=/repos/demo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseIsSuccessful();

        $bob->setStatus(UserStatus::Disabled);
        $this->entityManager->flush();
        $this->client->request('GET', '/api/context?cwd=/repos/demo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(401);

        $admin = new User('admin@example.com', 'Admin', 'github', 'admin');
        $admin->setStatus(UserStatus::Active);
        $admin->setSuperAdmin(true);
        $this->entityManager->persist($admin);
        $this->entityManager->flush();
        $this->client->loginUser($admin);
        $crawler = $this->client->request('GET', '/admin/users');
        $this->client->submit($crawler->filter('form[action="/admin/users/'.$bob->getId().'"]')->form(['status' => UserStatus::Disabled->value]));
        self::assertResponseRedirects('/admin/users');
        $this->entityManager->clear();
        self::assertTrue($this->entityManager->find(ApiKey::class, $key->getId())->isRevoked());
    }

    public function testAMemberSeesASharedMemoryWithoutTheProjectsOutOfReachAndCannotRemoveIt(): void
    {
        $shared = new Memory('Convention partagée entre deux projets.', MemoryType::Convention, 'manual');
        foreach (['demo', 'other'] as $slug) {
            $shared->addProject($this->entityManager->getRepository(Project::class)->findOneBy(['slug' => $slug]));
        }
        $this->entityManager->persist($shared);
        $this->entityManager->flush();
        $bob = $this->member('bob', 'demo');
        $this->entityManager->clear();
        $this->client->loginUser($this->entityManager->find(User::class, $bob->getId()));
        $page = '/memories/'.$shared->getId();

        $crawler = $this->client->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Other', $crawler->filter('.content')->text());
        self::assertSame('nosniff', $this->client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertSame('SAMEORIGIN', $this->client->getResponse()->headers->get('X-Frame-Options'));
        self::assertCount(0, $crawler->filter('form[action="'.$page.'/delete"], form[action="'.$page.'/archive"]'));

        $this->client->request('GET', '/memories/graph/data?project=demo');
        self::assertNotContains('Other', array_column(json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR)['nodes'], 'label'));

        foreach (['delete', 'archive'] as $action) {
            $this->client->request('POST', $page.'/'.$action, ['_token' => 'forged']);
            self::assertResponseStatusCodeSame(403, $action);
        }
        $this->entityManager->clear();
        self::assertTrue($this->entityManager->find(Memory::class, $shared->getId())?->isActive());
    }

    private function member(string $name, string $slug): User
    {
        $user = new User($name.'@example.com', ucfirst($name), 'github', $name);
        $user->setStatus(UserStatus::Active);
        $group = new UserGroup(ucfirst($slug));
        $group->setUsers([$user]);
        $group->setProjects([$this->entityManager->getRepository(Project::class)->findOneBy(['slug' => $slug])]);
        $this->entityManager->persist($user);
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        return $user;
    }
}
