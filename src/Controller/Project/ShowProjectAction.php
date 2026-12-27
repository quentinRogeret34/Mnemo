<?php

namespace App\Controller\Project;

use App\Entity\Project;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The address of a project: its memories.
 */
#[Route('/projects/{slug}', name: 'project_show', methods: ['GET'])]
final class ShowProjectAction extends AbstractController
{
    public function __invoke(#[MapEntity(mapping: ['slug' => 'slug'])] Project $project): Response
    {
        return $this->redirectToRoute('memory_index', ['project' => $project->getSlug()]);
    }
}
