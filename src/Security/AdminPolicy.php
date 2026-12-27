<?php

namespace App\Security;

use App\Entity\User;
use App\Enum\UserStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Decides which new accounts administer the server: the emails of APP_ADMIN_EMAILS, or the very first account when the
 * server names no administrator at all. Every other account waits for a super admin on /admin/users.
 */
final class AdminPolicy
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        #[Autowire(env: 'APP_ADMIN_EMAILS')]
        private readonly string $adminEmails,
        #[Autowire(env: 'APP_ADMIN_PASSWORD_HASH')]
        #[\SensitiveParameter]
        private readonly string $adminPasswordHash,
    ) {
    }

    public function awaitsFirstAdmin(): bool
    {
        return '' === trim($this->adminEmails) && '' === $this->adminPasswordHash && 0 === $this->entityManager->getRepository(User::class)->count();
    }

    public function apply(User $newUser): void
    {
        $emails = array_map('trim', explode(',', strtolower($this->adminEmails)));
        if (\in_array($newUser->getEmail(), $emails, true) || $this->awaitsFirstAdmin()) {
            $newUser->setStatus(UserStatus::Active);
            $newUser->setSuperAdmin(true);
        }
    }
}
