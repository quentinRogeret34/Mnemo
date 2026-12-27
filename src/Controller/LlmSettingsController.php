<?php

namespace App\Controller;

use App\Entity\Setting;
use App\Form\LlmSettingsType;
use App\Llm\LlmSettings;
use App\Llm\ModelCheck;
use App\Llm\ModelDirectory;
use App\Message\ReindexMemories;
use App\Security\ProjectScope;
use App\Security\SecretBox;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Key and models of the whole instance, set from the interface instead of the environment.
 * Left to the super admin once the server is shared; on a local machine without login, to whoever uses it.
 */
final class LlmSettingsController extends AbstractController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LlmSettings $settings,
        private readonly ModelCheck $modelCheck,
        private readonly SecretBox $secretBox,
        private readonly ProjectScope $projectScope,
        private readonly MessageBusInterface $bus,
        private readonly ModelDirectory $models,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route('/settings/llm', name: 'llm_settings', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->projectScope->viewer();
        if (null !== $viewer && !$viewer->isSuperAdmin()) {
            throw $this->createAccessDeniedException('Reserved to the super admin.');
        }

        $form = $this->createForm(LlmSettingsType::class, [
            'baseUrl' => $this->stored(LlmSettings::BASE_URL)?->getValue(),
            'chatModel' => $this->stored(LlmSettings::CHAT_MODEL)?->getValue(),
            'embeddingModel' => $this->stored(LlmSettings::EMBEDDING_MODEL)?->getValue(),
            'favoriteModels' => implode(',', $this->models->favorites()),
        ]);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid() && $this->answers($form)) {
            $indexed = $this->settings->isConfigured() ? $this->settings->embeddingModel() : null;
            $key = trim((string) $form->get('apiKey')->getData());
            if ('' !== $key) {
                $this->store(LlmSettings::KEY, $this->secretBox->encrypt($key));
            } elseif ($this->dropsKey($form)) {
                $this->store(LlmSettings::KEY, null);
            }
            foreach (['baseUrl' => LlmSettings::BASE_URL, 'chatModel' => LlmSettings::CHAT_MODEL, 'embeddingModel' => LlmSettings::EMBEDDING_MODEL] as $field => $name) {
                $this->store($name, trim((string) $form->get($field)->getData()) ?: null);
            }
            $favorites = array_values(array_unique(array_filter(array_map(trim(...), explode(',', (string) $form->get('favoriteModels')->getData())))));
            $this->store(ModelDirectory::FAVORITES, [] === $favorites ? null : json_encode($favorites, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
            $this->entityManager->flush();
            $this->settings->reset();

            $reindex = $this->settings->isConfigured() && $indexed !== $this->settings->embeddingModel();
            if ($reindex) {
                $this->bus->dispatch(new ReindexMemories());
            }
            $this->addFlash('success', new TranslatableMessage($reindex ? 'flash.llm.saved_reindex' : 'flash.llm.saved'));

            return $this->redirectToRoute('llm_settings');
        }

        return $this->render('settings/llm.html.twig', ['form' => $form, 'llm' => $this->settings], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    /**
     * What the model fields offer, for whoever may edit one: the catalogue is public, the favourites are model names.
     */
    #[Route('/settings/llm/models/{kind}', name: 'llm_models', requirements: ['kind' => 'chat|embedding'], methods: ['GET'])]
    public function models(string $kind): JsonResponse
    {
        return $this->json([
            'favorites' => $this->models->favorites(),
            'models' => 'chat' === $kind ? $this->models->chatModels() : $this->models->embeddingModels(),
        ]);
    }

    /**
     * Tries what is about to be saved. Without a key OpenRouter cannot be called: its models are saved as they are.
     *
     * @param FormInterface<array<string, mixed>> $form
     */
    private function answers(FormInterface $form): bool
    {
        $baseUrl = $this->submittedBaseUrl($form);
        $typed = trim((string) $form->get('apiKey')->getData());
        $key = '' !== $typed ? $typed : ($this->dropsKey($form) ? '' : $this->settings->apiKey());
        if ('' === $key && $this->settings->defaultBaseUrl === $baseUrl) {
            return true;
        }

        $chat = trim((string) $form->get('chatModel')->getData()) ?: $this->settings->defaultChatModel;
        if (null !== $error = $this->modelCheck->chat($chat, $baseUrl, $key)) {
            $form->get('' === $typed ? 'chatModel' : 'apiKey')->addError(new FormError($this->translator->trans('llm.refused_chat_key', ['error' => $error])));

            return false;
        }
        $embedding = trim((string) $form->get('embeddingModel')->getData()) ?: $this->settings->defaultEmbeddingModel;
        if (null !== $error = $this->modelCheck->embedding($embedding, $baseUrl, $key)) {
            $form->get('embeddingModel')->addError(new FormError($this->translator->trans('llm.refused_embedding', ['error' => $error])));

            return false;
        }

        return true;
    }

    /**
     * A key saved for one server is never sent to another.
     *
     * @param FormInterface<array<string, mixed>> $form
     */
    private function dropsKey(FormInterface $form): bool
    {
        return true === $form->get('removeKey')->getData() || $this->submittedBaseUrl($form) !== $this->settings->baseUrl();
    }

    /**
     * @param FormInterface<array<string, mixed>> $form
     */
    private function submittedBaseUrl(FormInterface $form): string
    {
        return rtrim(trim((string) $form->get('baseUrl')->getData()) ?: $this->settings->defaultBaseUrl, '/');
    }

    private function stored(string $name): ?Setting
    {
        return $this->entityManager->find(Setting::class, $name);
    }

    private function store(string $name, ?string $value): void
    {
        $setting = $this->stored($name);
        if (null === $value) {
            if (null !== $setting) {
                $this->entityManager->remove($setting);
            }
        } elseif (null === $setting) {
            $this->entityManager->persist(new Setting($name, $value));
        } else {
            $setting->setValue($value);
        }
    }
}
