<?php

namespace App\Tests\Controller;

use App\Tests\DatabaseTestTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Security\Core\User\InMemoryUser;

final class FeedbackTest extends WebTestCase
{
    use DatabaseTestTrait;

    public function testRevokingAKeyAsksForConfirmationThenShowsAToast(): void
    {
        $client = self::createClient();
        $this->emptyDatabase();

        $crawler = $client->request('GET', '/settings/keys');
        self::assertSelectorExists('dialog#confirm[aria-labelledby="confirm-title"] #confirm-title');
        self::assertSelectorNotExists('.toasts .flash');
        $crawler = $client->submit($crawler->selectButton('Créer la clé')->form(['name' => 'laptop']));

        $revoke = $crawler->selectButton('Révoquer');
        self::assertSame('Révoquer la clé laptop ?', $revoke->attr('data-confirm'));
        self::assertSame('Révoquer la clé', $revoke->attr('data-confirm-label'));

        $client->submit($revoke->form());
        $crawler = $client->followRedirect();

        $toast = $crawler->filter('body > .toasts[role="region"][aria-label="Notifications"] .flash[role="status"]');
        self::assertCount(1, $toast);
        self::assertNotSame('', trim($toast->text()));
        self::assertCount(1, $toast->filter('button[aria-label="Fermer la notification"]'));
        self::assertCount(0, $crawler->filter('main .flash'));
        self::assertNull($crawler->filter('.toasts')->attr('popover'));
    }

    public function testDestructiveButtonsCarryAConfirmation(): void
    {
        $client = self::createClient();
        $this->emptyDatabase();
        $memory = $this->givenMemory('Les remises sont plafonnées à 10 %.', $this->givenProject());
        $client->loginUser(new InMemoryUser('admin', '', ['ROLE_USER', 'ROLE_SUPER_ADMIN']));

        $crawler = $client->request('GET', '/admin/users');
        $client->submit($crawler->selectButton('Créer le groupe')->form(['name' => 'Back']));
        $delete = $client->followRedirect()->filter('form[action="/admin/groups/1"] button[name="delete"]');
        self::assertSame('Supprimer le groupe Back ?', $delete->attr('data-confirm'));
        self::assertSame('Supprimer', $delete->attr('data-confirm-label'));

        $delete = $client->request('GET', '/memories/'.$memory->getId())->selectButton('Supprimer');
        self::assertStringStartsWith('Supprimer', (string) $delete->attr('data-confirm'));
        self::assertSame('Supprimer', $delete->attr('data-confirm-label'));
    }
}
