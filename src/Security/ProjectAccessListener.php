<?php

namespace App\Security;

use App\Entity\Project;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A project out of the caller's reach does not exist, for every front controller at once.
 */
#[AsEventListener]
final class ProjectAccessListener
{
    public function __construct(
        private readonly ProjectScope $projectScope,
    ) {
    }

    public function __invoke(ControllerArgumentsEvent $event): void
    {
        foreach ($event->getArguments() as $argument) {
            if ($argument instanceof Project && !$this->projectScope->allows($argument)) {
                throw new NotFoundHttpException('Project not found.');
            }
        }
    }
}
