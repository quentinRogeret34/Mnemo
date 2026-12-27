<?php

namespace App\Llm;

use Symfony\Component\Translation\TranslatableMessage;

final class LlmUnavailable extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('No API key for the LLM: set one in the model settings (/settings/llm) or as LLM_API_KEY.');
    }

    public function translatable(): TranslatableMessage
    {
        return new TranslatableMessage('llm.unavailable');
    }
}
