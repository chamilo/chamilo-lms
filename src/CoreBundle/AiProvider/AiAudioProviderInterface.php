<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

interface AiAudioProviderInterface
{
    /**
     * Synthesize narration from plain text. Return validated audio bytes, never a remote URL.
     *
     * @return array{binary: string, mimeType: string, extension: string}
     */
    public function synthesizeSpeech(string $text): array;
}
