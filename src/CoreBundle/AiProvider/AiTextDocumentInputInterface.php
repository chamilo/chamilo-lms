<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

/**
 * Implemented by text providers whose chat/text endpoint accepts a document (PDF) as part of the message, so
 * no separate upload service is needed. It is the second PDF processing method, between the dedicated document
 * API (AiDocumentProcessProviderInterface, configured as "document_process") and local text extraction.
 */
interface AiTextDocumentInputInterface
{
    /**
     * Send a document together with the prompt through the provider's text endpoint.
     *
     * @param string               $prompt        Complete prompt
     * @param string               $toolName      Tag stored with the request, e.g. 'exercise_aiken_from_document_pdf'
     * @param string               $filename      Original file name, e.g. "course.pdf"
     * @param string               $mimeType      e.g. "application/pdf"
     * @param string               $binaryContent Raw file bytes (NOT base64)
     * @param array<string, mixed> $options       Optional overrides (model, temperature, max_tokens, etc.)
     *
     * @return string|null The generated text, or a string starting with "Error:" on failure
     */
    public function generateTextFromDocument(
        string $prompt,
        string $toolName,
        string $filename,
        string $mimeType,
        string $binaryContent,
        array $options = []
    ): ?string;
}
