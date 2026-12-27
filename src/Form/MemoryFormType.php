<?php

namespace App\Form;

use App\Entity\Memory;
use App\Entity\Project;
use App\Enum\MemoryType;
use App\Enum\MemoryVisibility;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class MemoryFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('text', TextareaType::class, [
                'label' => 'form.memory.text',
                'attr' => ['placeholder' => 'form.memory.text_placeholder', 'rows' => 2],
                'constraints' => [new NotBlank(message: 'memory.text.blank'), new Length(max: Memory::MAX_LENGTH, maxMessage: 'memory.text.too_long')],
            ])
            ->add('type', EnumType::class, [
                'label' => 'form.memory.type',
                'class' => MemoryType::class,
            ])
            ->add('project', ChoiceType::class, [
                'label' => 'form.memory.project',
                'choices' => $options['projects'],
                'choice_label' => static fn (Project $project): string => $project->getName(),
                'choice_value' => static fn (?Project $project): ?string => $project?->getSlug(),
                'choice_translation_domain' => false,
                'placeholder' => 'memory.index.unattached',
                'required' => false,
            ])
            ->add('visibility', ChoiceType::class, ['label' => 'form.memory.visibility', 'choices' => $options['visibilities']]);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function requireProject(array $data, ExecutionContextInterface $context): void
    {
        if (null === $data['project'] && MemoryVisibility::Project->value === $data['visibility']) {
            $context->buildViolation('memory.project.missing')->atPath('[project]')->addViolation();
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('visibilities', ['memory.visibility.project' => 'project']);
        $resolver->setAllowedTypes('visibilities', 'array');
        $resolver->setDefault('projects', []);
        $resolver->setAllowedTypes('projects', 'array');
        // A member only sees the shared memories of their projects: without one, theirs would vanish once saved.
        $resolver->setDefault('needs_project', false);
        $resolver->setAllowedTypes('needs_project', 'bool');
        $resolver->setDefault('constraints', static fn (Options $options): array => $options['needs_project'] ? [new Callback(self::requireProject(...))] : []);
    }
}
