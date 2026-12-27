<?php

namespace App\Llm;

use Symfony\AI\Platform\Bridge\Generic\CompletionsModel;
use Symfony\AI\Platform\Bridge\Generic\EmbeddingsModel;
use Symfony\AI\Platform\Capability;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelCatalog\ModelCatalogInterface;

/**
 * Takes any model name as a model of one kind. The catalogue of the bridge guesses the kind from the name, and would
 * send "bge-m3" to the chat endpoint.
 */
final readonly class AnyModelCatalog implements ModelCatalogInterface
{
    /**
     * @param class-string<CompletionsModel>|class-string<EmbeddingsModel> $class
     */
    public function __construct(
        private string $class,
    ) {
    }

    /**
     * An embedding model must not claim to take messages: Symfony AI would turn the text into a MessageBag, which the
     * servers refuse.
     */
    public function getModel(string $modelName): Model
    {
        return new $this->class($modelName, EmbeddingsModel::class === $this->class
            ? [Capability::INPUT_TEXT, Capability::INPUT_MULTIPLE, Capability::EMBEDDINGS]
            : Capability::cases());
    }

    public function getModels(): array
    {
        return [];
    }
}
