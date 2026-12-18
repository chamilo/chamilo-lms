<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Service\Ai;

/**
 * Turns the raw error text of an AI provider into a category, an HTTP status and a short message that is safe to
 * show to the user. The raw text can name endpoints, models or account details, so callers log it and show only
 * this message.
 *
 * Statuses avoid 401/403 on purpose: the SPA treats them as "your session or role is wrong", while a bad provider
 * key is a configuration problem (502).
 */
final class AiProviderErrorClassifier
{
    public const string CATEGORY_QUOTA = 'quota';
    public const string CATEGORY_RATE_LIMIT = 'rate_limit';
    public const string CATEGORY_TOO_LONG = 'too_long';
    public const string CATEGORY_FILE_TOO_LARGE = 'file_too_large';
    public const string CATEGORY_UNSUPPORTED_FORMAT = 'unsupported_format';
    public const string CATEGORY_UPLOAD_FAILED = 'upload_failed';
    public const string CATEGORY_CONTENT_REFUSED = 'content_refused';
    public const string CATEGORY_TIMEOUT = 'timeout';
    public const string CATEGORY_CONFIGURATION = 'configuration';
    public const string CATEGORY_EMPTY = 'empty_response';
    public const string CATEGORY_UNKNOWN = 'unknown';

    // Order matters: the first rule that matches wins, so the specific ones come first.
    private const array RULES = [
        [self::CATEGORY_QUOTA, 402, 'The AI provider has no credit or quota left. Please contact the platform administrator.', ['insufficient_quota', 'quota', 'billing', 'insufficient balance', 'insufficient credit', 'credit balance', 'payment required']],
        [self::CATEGORY_RATE_LIMIT, 429, 'The AI provider is receiving too many requests or its usage limit was reached. Please try again in a few minutes.', ['rate limit', 'rate_limit', 'too many requests', 'tokens per min', 'requests per min', 'overloaded', 'try again later']],
        [self::CATEGORY_TOO_LONG, 413, 'The document is too long for the AI model. Use a shorter document or fewer pages.', ['context length', 'context_length', 'context window', 'maximum context', 'too many tokens', 'token limit', 'max_tokens', 'prompt is too long', 'input is too long', 'too long']],
        [self::CATEGORY_FILE_TOO_LARGE, 413, 'The file is too large for the AI provider. Use a smaller file.', ['too large', 'file size', 'exceeds', 'payload too large', 'request entity too large', '413']],
        [self::CATEGORY_UNSUPPORTED_FORMAT, 415, 'The AI provider cannot read this type of file. Use a PDF with text or a plain text file.', ['unsupported', 'not supported', 'file type', 'mime', 'media type', 'invalid file', 'cannot be parsed', 'could not be parsed', 'password']],
        [self::CATEGORY_UPLOAD_FAILED, 502, 'The document could not be sent to the AI provider. Please try again later.', ['failed to upload', 'upload']],
        [self::CATEGORY_CONTENT_REFUSED, 422, 'The AI provider refused to process this content.', ['safety', 'content policy', 'content_filter', 'content filter', 'blocked', 'moderation', 'refus']],
        [self::CATEGORY_TIMEOUT, 504, 'The AI provider took too long to answer. Please try again.', ['timeout', 'timed out', 'time out', 'deadline']],
        [self::CATEGORY_CONFIGURATION, 502, 'The AI service is not configured correctly. Please contact the platform administrator.', ['api key', 'api_key', 'unauthorized', 'authentication', 'permission', 'forbidden', 'not authenticated', 'model not found', 'does not exist', 'configuration', 'invalid url', 'could not resolve host']],
        [self::CATEGORY_EMPTY, 502, 'The AI provider returned an empty answer. Please try again.', ['empty response', 'empty content', 'empty output', 'invalid json']],
    ];

    /**
     * @return array{category: string, status: int, message: string}
     */
    public function classify(string $rawMessage): array
    {
        $haystack = strtolower(trim($rawMessage));

        foreach (self::RULES as [$category, $status, $message, $needles]) {
            foreach ($needles as $needle) {
                if ('' !== $haystack && str_contains($haystack, $needle)) {
                    return ['category' => $category, 'status' => $status, 'message' => $message];
                }
            }
        }

        return [
            'category' => self::CATEGORY_UNKNOWN,
            'status' => 500,
            'message' => 'The AI provider could not process the request. Please try again later or contact the platform administrator.',
        ];
    }
}
