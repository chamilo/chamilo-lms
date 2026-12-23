<?php

declare(strict_types=1);

namespace Chamilo\CoreBundle\AiProvider;

use Chamilo\CoreBundle\Entity\AiRequests;
use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Exception;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

class OpenAiProvider implements AiProviderInterface, AiImageProviderInterface, AiVideoJobProviderInterface, AiDocumentProviderInterface, AiDocumentProcessProviderInterface, AiSearchMediaTextProviderInterface
{
    private array $providerConfig;
    private string $apiKey;
    private string $organizationId;
    private int $monthlyTokenLimit;

    // OpenAI Videos API constraints (validate early to avoid avoidable 400s).
    private const array ALLOWED_VIDEO_MODELS = ['sora-2', 'sora-2-pro'];
    private const array ALLOWED_VIDEO_SECONDS = ['4', '8', '12'];
    private const array ALLOWED_VIDEO_SIZES = ['720x1280', '1280x720', '1024x1792', '1792x1024'];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        SettingsManager $settingsManager,
        private readonly AiRequestsRepository $aiRequestsRepository,
        private readonly Security $security
    ) {
        $configJson = $settingsManager->getSetting('ai_helpers.ai_providers', true);
        $config = \is_string($configJson) ? (json_decode($configJson, true) ?? []) : (\is_array($configJson) ? $configJson : []);

        if (!isset($config['openai']) || !\is_array($config['openai'])) {
            throw new RuntimeException('OpenAI configuration is missing.');
        }

        $this->providerConfig = $config['openai'];

        $this->apiKey = (string) ($this->providerConfig['api_key'] ?? '');
        $this->organizationId = (string) ($this->providerConfig['organization_id'] ?? '');
        $this->monthlyTokenLimit = (int) ($this->providerConfig['monthly_token_limit'] ?? 0);

        if ('' === trim($this->apiKey)) {
            throw new RuntimeException('OpenAI API key is missing.');
        }
    }

    /**
     * Chat completion entrypoint for AiTutorChatService.
     *
     * @param array<int, array{role:string,content:string}> $messages
     * @param array<string, mixed>                          $options
     */
    public function chat(array $messages, array $options = []): string
    {
        $userId = $this->getUserId();
        if (!$userId) {
            error_log('[AI][OpenAI][chat] User not authenticated.');

            return 'Error: User is not authenticated.';
        }

        $cfg = $this->getTypeConfig('text');
        if (empty($cfg)) {
            error_log('[AI][OpenAI][chat] Missing config for type: text');

            return 'Error: OpenAI text configuration is missing.';
        }

        $url = (string) ($cfg['url'] ?? 'https://api.openai.com/v1/chat/completions');
        $model = (string) ($options['model'] ?? ($cfg['model'] ?? 'gpt-6-luna'));
        $temperature = (float) ($options['temperature'] ?? ($cfg['temperature'] ?? 0.7));
        $maxTokensOpt = $options['max_tokens'] ?? ($options['max_output_tokens'] ?? null);
        $maxTokens = (int) ($maxTokensOpt ?? ($cfg['max_tokens'] ?? 1000));

        $normalizedMessages = $this->normalizeChatMessages($messages);
        if (empty($normalizedMessages)) {
            error_log('[AI][OpenAI][chat] Empty messages payload.');

            return 'Error: Empty chat messages.';
        }

        $payload = [
            'model' => $model,
            'messages' => $normalizedMessages,
        ] + $this->chatLimits($model, $temperature, $maxTokens);

        // Optional overrides (safe)
        if (isset($options['top_p'])) {
            $payload['top_p'] = (float) $options['top_p'];
        }
        if (isset($options['presence_penalty'])) {
            $payload['presence_penalty'] = (float) $options['presence_penalty'];
        }
        if (isset($options['frequency_penalty'])) {
            $payload['frequency_penalty'] = (float) $options['frequency_penalty'];
        }

        $logPreview = $this->messagesForLog($normalizedMessages, 900);

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => $this->buildAuthHeaders(true),
                'json' => $payload,
            ]);

            $data = $response->toArray(false);

            // Handle API-level error payloads.
            if (\is_array($data) && isset($data['error'])) {
                $msg = $data['error']['message'] ?? null;
                $msg = \is_string($msg) && '' !== trim($msg) ? trim($msg) : 'OpenAI returned an error response.';
                error_log('[AI][OpenAI][chat] Error response: '.$msg);

                return 'Error: '.$msg;
            }

            $generatedContent = $data['choices'][0]['message']['content'] ?? null;
            if (!\is_string($generatedContent) || '' === trim($generatedContent)) {
                error_log('[AI][OpenAI][chat] Empty content returned.');

                return 'Error: Empty response from OpenAI.';
            }

            $this->saveAiRequest(
                $userId,
                'chat',
                $logPreview,
                'openai',
                (int) ($data['usage']['prompt_tokens'] ?? 0),
                (int) ($data['usage']['completion_tokens'] ?? 0),
                (int) ($data['usage']['total_tokens'] ?? 0)
            );

            return trim($generatedContent);
        } catch (Throwable $e) {
            error_log('[AI][OpenAI][chat] Exception: '.$e->getMessage());

            return 'Error: '.$e->getMessage();
        }
    }

    /**
     * Optional fallback used by DefaultAiChatCompletionClient when a provider does not implement chat().
     * Keeping this for compatibility.
     */
    public function generateText(string $prompt, array $options = []): string
    {
        $prompt = trim($prompt);
        if ('' === $prompt) {
            return 'Error: Empty prompt.';
        }

        $userId = $this->getUserId();
        if (!$userId) {
            error_log('[AI][OpenAI][generateText] User not authenticated.');

            return 'Error: User is not authenticated.';
        }

        $cfg = $this->getTypeConfig('text');
        if (empty($cfg)) {
            error_log('[AI][OpenAI][generateText] Missing config for type: text');

            return 'Error: OpenAI text configuration is missing.';
        }

        $url = (string) ($cfg['url'] ?? 'https://api.openai.com/v1/chat/completions');
        $model = (string) ($options['model'] ?? ($cfg['model'] ?? 'gpt-6-luna'));
        $temperature = (float) ($options['temperature'] ?? ($cfg['temperature'] ?? 0.7));
        $maxTokensOpt = $options['max_tokens'] ?? ($options['max_output_tokens'] ?? null);
        $maxTokens = (int) ($maxTokensOpt ?? ($cfg['max_tokens'] ?? 1000));

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => 'You are a helpful assistant.'],
                ['role' => 'user', 'content' => $prompt],
            ],
        ] + $this->chatLimits($model, $temperature, $maxTokens);

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => $this->buildAuthHeaders(true),
                'json' => $payload,
            ]);

            $data = $response->toArray(false);

            if (\is_array($data) && isset($data['error'])) {
                $msg = $data['error']['message'] ?? null;
                $msg = \is_string($msg) && '' !== trim($msg) ? trim($msg) : 'OpenAI returned an error response.';
                error_log('[AI][OpenAI][generateText] Error response: '.$msg);

                return 'Error: '.$msg;
            }

            $generatedContent = $data['choices'][0]['message']['content'] ?? null;
            if (!\is_string($generatedContent) || '' === trim($generatedContent)) {
                error_log('[AI][OpenAI][generateText] Empty content returned.');

                return 'Error: Empty response from OpenAI.';
            }

            $this->saveAiRequest(
                $userId,
                'generateText',
                mb_substr($prompt, 0, 900),
                'openai',
                (int) ($data['usage']['prompt_tokens'] ?? 0),
                (int) ($data['usage']['completion_tokens'] ?? 0),
                (int) ($data['usage']['total_tokens'] ?? 0)
            );

            return trim($generatedContent);
        } catch (Throwable $e) {
            error_log('[AI][OpenAI][generateText] Exception: '.$e->getMessage());

            return 'Error: '.$e->getMessage();
        }
    }

    /**
     * Process a document through the Responses API using file_id (upload first).
     *
     * Note: We upload via /v1/files (purpose=user_data) and then reference file_id in /v1/responses.
     */
    public function processDocument(
        string $prompt,
        string $toolName,
        string $filename,
        string $mimeType,
        string $binaryContent,
        array $options = []
    ): ?string {
        $userId = $this->getUserId();
        if (!$userId) {
            error_log('[AI][OpenAI][document_process] User not authenticated.');

            return 'Error: User is not authenticated.';
        }

        $promptTrimmed = trim($prompt);
        if ('' === $promptTrimmed) {
            return 'Error: Empty prompt.';
        }

        if ('' === trim($filename) || '' === trim($mimeType) || '' === $binaryContent) {
            return 'Error: Missing document payload.';
        }

        // Upload the file and obtain file_id
        $fileId = $this->uploadFileForResponses($filename, $mimeType, $binaryContent);
        if (!\is_string($fileId) || '' === trim($fileId)) {
            return 'Error: Failed to upload document for processing.';
        }

        // Call /v1/responses with input_file(file_id)
        $cfg = $this->getTypeConfig('document_process');
        if (empty($cfg)) {
            // allow to reuse text config if document_process isn't explicitly defined
            $cfg = $this->getTypeConfig('text');
        }

        if (empty($cfg)) {
            error_log('[AI][OpenAI][document_process] Missing config for type: document_process/text');

            $this->deleteUploadedFile($fileId);

            return 'Error: OpenAI document processing configuration is missing.';
        }

        $url = (string) ($cfg['url'] ?? 'https://api.openai.com/v1/responses');
        $model = (string) ($options['model'] ?? ($cfg['model'] ?? 'gpt-6-luna'));
        $maxOutputTokens = (int) ($options['max_output_tokens'] ?? ($cfg['max_output_tokens'] ?? 900));
        $temperature = (float) ($options['temperature'] ?? ($cfg['temperature'] ?? 0.2));

        $payload = [
            'model' => $model,
            ...$this->responsesLimits($model, $temperature, $maxOutputTokens),
            // Do not keep the prompt and the answer (which quote the course document) in the OpenAI project.
            'store' => false,
            'input' => [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_file',
                            'file_id' => $fileId,
                        ],
                        [
                            'type' => 'input_text',
                            'text' => $promptTrimmed,
                        ],
                    ],
                ],
            ],
        ];

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => $this->buildAuthHeaders(true),
                'json' => $payload,
            ]);

            $raw = (string) $response->getContent(false);
            $data = json_decode($raw, true);

            if (!\is_array($data)) {
                error_log('[AI][OpenAI][document_process] Invalid JSON response: '.mb_substr($raw, 0, 1200));

                return 'Error: Invalid JSON response from OpenAI.';
            }

            if (isset($data['error'])) {
                $msg = $data['error']['message'] ?? 'OpenAI returned an error response.';
                $msg = \is_string($msg) ? trim($msg) : 'OpenAI returned an error response.';
                error_log('[AI][OpenAI][document_process] Error response: '.$msg);

                return 'Error: '.$msg;
            }

            $text = $this->extractResponsesApiText($data);
            if ('' === trim($text)) {
                error_log('[AI][OpenAI][document_process] Empty output_text.');

                return 'Error: Empty response from OpenAI.';
            }

            $usage = \is_array($data['usage'] ?? null) ? $data['usage'] : [];
            $this->saveAiRequest(
                $userId,
                $toolName,
                mb_substr($promptTrimmed, 0, 900),
                'openai',
                (int) ($usage['input_tokens'] ?? 0),
                (int) ($usage['output_tokens'] ?? 0),
                (int) ($usage['total_tokens'] ?? 0)
            );

            return trim($text);
        } catch (Throwable $e) {
            error_log('[AI][OpenAI][document_process] Exception: '.$e->getMessage());

            return 'Error: '.$e->getMessage();
        } finally {
            // The copy of the course document must not stay in the OpenAI project once the answer is known.
            $this->deleteUploadedFile($fileId);
        }
    }

    /**
     * Extract searchable media text for the Xapian indexer.
     *
     * Images are described through the Responses API. Audio and video files are sent
     * to the transcription endpoint when the provider supports it.
     *
     * @param array<string, mixed> $options
     */
    public function extractSearchableMediaText(
        string $filename,
        string $mimeType,
        string $binaryContent,
        string $mediaType,
        array $options = []
    ): ?string {
        $mediaType = strtolower(trim($mediaType));
        if (!\in_array($mediaType, ['image', 'audio', 'video'], true)) {
            return null;
        }

        if ('image' === $mediaType) {
            return $this->describeImageForSearch($filename, $mimeType, $binaryContent, $options);
        }

        return $this->transcribeMediaForSearch($filename, $mimeType, $binaryContent, $mediaType, $options);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function describeImageForSearch(
        string $filename,
        string $mimeType,
        string $binaryContent,
        array $options = []
    ): ?string {
        $userId = $this->getUserId();
        if (!$userId) {
            error_log('[AI][OpenAI][search_image_description] User not authenticated.');

            return null;
        }

        $cfg = $this->getTypeConfig('document_process');
        if (empty($cfg)) {
            $cfg = $this->getTypeConfig('text');
        }

        if (empty($cfg)) {
            error_log('[AI][OpenAI][search_image_description] Missing config for type: document_process/text');

            return null;
        }

        $prompt = trim((string) ($options['prompt'] ?? 'Describe this image for full-text search indexing. Return only concise searchable plain text. Include visible text if any.'));
        $url = (string) ($cfg['url'] ?? 'https://api.openai.com/v1/responses');
        $model = (string) ($options['model'] ?? ($cfg['model'] ?? 'gpt-6-luna'));
        $maxOutputTokens = (int) ($options['max_output_tokens'] ?? ($cfg['max_output_tokens'] ?? 500));
        $temperature = (float) ($options['temperature'] ?? ($cfg['temperature'] ?? 0.1));

        $payload = [
            'model' => $model,
            ...$this->responsesLimits($model, $temperature, $maxOutputTokens),
            // Do not keep the prompt and the answer (which quote the course document) in the OpenAI project.
            'store' => false,
            'input' => [
                [
                    'role' => 'user',
                    'content' => [
                        [
                            'type' => 'input_text',
                            'text' => $prompt,
                        ],
                        [
                            'type' => 'input_image',
                            'image_url' => 'data:'.$mimeType.';base64,'.base64_encode($binaryContent),
                        ],
                    ],
                ],
            ],
        ];

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => $this->buildAuthHeaders(true),
                'json' => $payload,
            ]);

            $raw = (string) $response->getContent(false);
            $data = json_decode($raw, true);

            if (!\is_array($data)) {
                error_log('[AI][OpenAI][search_image_description] Invalid JSON response: '.mb_substr($raw, 0, 1200));

                return null;
            }

            if (isset($data['error'])) {
                $msg = $data['error']['message'] ?? 'OpenAI returned an error response.';
                $msg = \is_string($msg) ? trim($msg) : 'OpenAI returned an error response.';
                error_log('[AI][OpenAI][search_image_description] Error response: '.$msg);

                return null;
            }

            $text = trim($this->extractResponsesApiText($data));
            if ('' === $text) {
                error_log('[AI][OpenAI][search_image_description] Empty output_text.');

                return null;
            }

            $usage = \is_array($data['usage'] ?? null) ? $data['usage'] : [];
            $this->saveAiRequest(
                $userId,
                'search_image_description',
                mb_substr($filename.' '.$prompt, 0, 900),
                'openai',
                (int) ($usage['input_tokens'] ?? 0),
                (int) ($usage['output_tokens'] ?? 0),
                (int) ($usage['total_tokens'] ?? 0)
            );

            return $text;
        } catch (Throwable $e) {
            error_log('[AI][OpenAI][search_image_description] Exception: '.$e->getMessage());

            return null;
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function transcribeMediaForSearch(
        string $filename,
        string $mimeType,
        string $binaryContent,
        string $mediaType,
        array $options = []
    ): ?string {
        $userId = $this->getUserId();
        if (!$userId) {
            error_log('[AI][OpenAI][search_media_transcript] User not authenticated.');

            return null;
        }

        $cfg = $this->getTypeConfig('document_process');
        if (empty($cfg)) {
            $cfg = $this->getTypeConfig('text');
        }

        $url = (string) ($options['url'] ?? ($cfg['transcription_url'] ?? 'https://api.openai.com/v1/audio/transcriptions'));
        $model = (string) ($options['model'] ?? ($cfg['transcription_model'] ?? 'whisper-1'));
        $prompt = trim((string) ($options['prompt'] ?? ''));

        try {
            $formFields = [
                'model' => $model,
                'file' => new DataPart($binaryContent, $filename, $mimeType),
            ];

            if ('' !== $prompt) {
                $formFields['prompt'] = $prompt;
            }

            $formData = new FormDataPart($formFields);
            $headers = array_merge(
                $this->buildAuthHeaders(false),
                $formData->getPreparedHeaders()->toArray(),
                ['Accept' => 'application/json']
            );

            $response = $this->httpClient->request('POST', $url, [
                'headers' => $headers,
                'body' => $formData->bodyToIterable(),
            ]);

            $raw = (string) $response->getContent(false);
            $data = json_decode($raw, true);

            if (!\is_array($data)) {
                error_log('[AI][OpenAI][search_media_transcript] Invalid JSON response: '.mb_substr($raw, 0, 1200));

                return null;
            }

            if (isset($data['error'])) {
                $msg = $data['error']['message'] ?? 'OpenAI returned an error response.';
                $msg = \is_string($msg) ? trim($msg) : 'OpenAI returned an error response.';
                error_log('[AI][OpenAI][search_media_transcript] Error response: '.$msg);

                return null;
            }

            $text = $data['text'] ?? null;
            if (!\is_string($text) || '' === trim($text)) {
                error_log('[AI][OpenAI][search_media_transcript] Empty transcript.');

                return null;
            }

            $this->saveAiRequest(
                $userId,
                'search_'.$mediaType.'_transcript',
                mb_substr($filename, 0, 900),
                'openai'
            );

            return trim($text);
        } catch (Throwable $e) {
            error_log('[AI][OpenAI][search_media_transcript] Exception: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Upload a file to /v1/files to obtain file_id for Responses API.
     */
    private function uploadFileForResponses(string $filename, string $mimeType, string $binaryContent): ?string
    {
        $cfg = $this->getTypeConfig('files');
        $url = (string) ($cfg['url'] ?? 'https://api.openai.com/v1/files');

        try {
            $filePart = new DataPart($binaryContent, $filename, $mimeType);

            $formData = new FormDataPart([
                'purpose' => 'user_data',
                // Safety net when the delete call after processing fails (1 hour is the minimum OpenAI accepts).
                'expires_after' => ['anchor' => 'created_at', 'seconds' => '3600'],
                'file' => $filePart,
            ]);

            $headers = array_merge(
                $this->buildAuthHeaders(false),
                $formData->getPreparedHeaders()->toArray(),
                ['Accept' => 'application/json']
            );

            $response = $this->httpClient->request('POST', $url, [
                'headers' => $headers,
                'body' => $formData->bodyToIterable(),
            ]);

            $raw = (string) $response->getContent(false);
            $data = json_decode($raw, true);

            if (!\is_array($data)) {
                error_log('[AI][OpenAI][files] Invalid JSON response: '.mb_substr($raw, 0, 1200));

                return null;
            }

            if (isset($data['error'])) {
                $msg = $data['error']['message'] ?? 'OpenAI returned an error response.';
                $msg = \is_string($msg) ? trim($msg) : 'OpenAI returned an error response.';
                error_log('[AI][OpenAI][files] Error response: '.$msg);

                return null;
            }

            $fileId = $data['id'] ?? null;
            if (!\is_string($fileId) || '' === trim($fileId)) {
                error_log('[AI][OpenAI][files] Missing file id in response.');

                return null;
            }

            return $fileId;
        } catch (Throwable $e) {
            error_log('[AI][OpenAI][files] Upload exception: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Delete a file uploaded with uploadFileForResponses(). Failures are only logged: the upload already carries
     * an expiry, so the file does not stay forever.
     */
    private function deleteUploadedFile(string $fileId): void
    {
        $cfg = $this->getTypeConfig('files');
        $url = rtrim((string) ($cfg['url'] ?? 'https://api.openai.com/v1/files'), '/').'/'.rawurlencode($fileId);

        try {
            $response = $this->httpClient->request('DELETE', $url, [
                'headers' => $this->buildAuthHeaders(false),
            ]);
            $response->getStatusCode();
        } catch (Throwable $e) {
            error_log('[AI][OpenAI][files] Delete exception: '.$e->getMessage());
        }
    }

    /**
     * Extract assistant text from Responses API payload.
     */
    private function extractResponsesApiText(array $data): string
    {
        if (isset($data['output_text']) && \is_string($data['output_text'])) {
            return $data['output_text'];
        }

        if (!isset($data['output']) || !\is_array($data['output'])) {
            return '';
        }

        $parts = [];
        foreach ($data['output'] as $item) {
            if (!\is_array($item) || !isset($item['content']) || !\is_array($item['content'])) {
                continue;
            }
            foreach ($item['content'] as $c) {
                if (!\is_array($c)) {
                    continue;
                }
                if (
                    isset($c['type']) && 'output_text' === $c['type']
                    && isset($c['text']) && \is_string($c['text'])
                ) {
                    $parts[] = $c['text'];
                }
            }
        }

        return trim(implode("\n", $parts));
    }

    /**
     * @param array<int, array{role:string,content:string}> $messages
     *
     * @return array<int, array{role:string,content:string}>
     */
    private function normalizeChatMessages(array $messages): array
    {
        $out = [];

        foreach ($messages as $m) {
            if (!\is_array($m)) {
                continue;
            }

            $role = isset($m['role']) ? trim((string) $m['role']) : '';
            $content = isset($m['content']) ? trim((string) $m['content']) : '';

            if ('' === $role || '' === $content) {
                continue;
            }

            $role = strtolower($role);
            if (!\in_array($role, ['system', 'user', 'assistant', 'tool'], true)) {
                $role = 'user';
            }

            $out[] = [
                'role' => $role,
                'content' => $content,
            ];
        }

        return $out;
    }

    /**
     * @param array<int, array{role:string,content:string}> $messages
     */
    private function messagesForLog(array $messages, int $maxChars = 900): string
    {
        $parts = [];
        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';
            $content = $m['content'] ?? '';
            $content = trim((string) $content);

            if ('' === $content) {
                continue;
            }

            $parts[] = strtoupper((string) $role).': '.mb_substr($content, 0, 300);
        }

        $s = implode(' | ', $parts);

        return mb_substr($s, 0, $maxChars);
    }

    public function generateQuestions(string $topic, int $numQuestions, string $questionType, string $language): ?string
    {
        $prompt = \sprintf(
            'Generate %d "%s" questions in Aiken format in the %s language about "%s".
            Ensure each question follows this format:

            1. The question text.
            A. Option A
            B. Option B
            C. Option C
            D. Option D
            ANSWER: (Correct answer letter)

            The output should be plain text without additional symbols or markdown.',
            $numQuestions,
            $questionType,
            $language,
            $topic
        );

        return $this->requestChatCompletion($prompt, 'quiz', 'text');
    }

    public function generateLearnPath(string $topic, int $chaptersCount, string $language, int $wordsCount, bool $addTests, int $numQuestions): ?array
    {
        $tableOfContentsPrompt = \sprintf(
            'Generate a structured table of contents for a course in "%s" with %d chapters on "%s".
            Return a numbered list, each chapter on a new line. No conclusion.',
            $language,
            $chaptersCount,
            $topic
        );

        $lpStructure = $this->requestChatCompletion($tableOfContentsPrompt, 'learnpath', 'text');
        if (!$lpStructure) {
            return ['success' => false, 'message' => 'OpenAI failed to generate the course structure.'];
        }

        if (str_starts_with($lpStructure, 'Error:')) {
            return ['success' => false, 'message' => trim(substr($lpStructure, 6))];
        }

        $lpItems = [];
        $chapters = explode("\n", trim($lpStructure));
        foreach ($chapters as $chapterTitle) {
            $chapterTitle = trim($chapterTitle);
            if ('' === $chapterTitle) {
                continue;
            }

            $chapterPrompt = \sprintf(
                'Create a learning chapter in HTML for "%s" in "%s" with %d words.
                Title: "%s". Assume the reader already knows the context. Return raw HTML without Markdown code fences or a language label.',
                $topic,
                $language,
                $wordsCount,
                $chapterTitle
            );

            $chapterContent = $this->requestChatCompletion($chapterPrompt, 'learnpath', 'text');
            if (!$chapterContent) {
                continue;
            }

            $chapterContent = LearningPathChapterHtml::normalize($chapterContent);

            $lpItems[] = [
                'title' => $chapterTitle,
                'content' => "<html><head><title>{$chapterTitle}</title></head><body>{$chapterContent}</body></html>",
            ];
        }

        $quizItems = [];
        if ($addTests) {
            foreach ($lpItems as $chapter) {
                $quizPrompt = \sprintf(
                    'Generate %d multiple-choice questions in Aiken format in %s about "%s".
            Ensure each question follows this format:

            1. The question text.
            A. Option A
            B. Option B
            C. Option C
            D. Option D
            ANSWER: (Correct answer letter)

            Each question must have exactly 4 options and one answer line.
            Return only valid questions without extra text.',
                    $numQuestions,
                    $language,
                    $chapter['title']
                );

                $quizContent = $this->requestChatCompletion($quizPrompt, 'learnpath', 'text');

                if ($quizContent) {
                    $validQuestions = $this->filterValidAikenQuestions($quizContent);

                    if (!empty($validQuestions)) {
                        $quizItems[] = [
                            'title' => 'Quiz: '.$chapter['title'],
                            'content' => implode("\n\n", $validQuestions),
                        ];
                    }
                }
            }
        }

        return [
            'success' => true,
            'topic' => $topic,
            'lp_items' => $lpItems,
            'quiz_items' => $quizItems,
        ];
    }

    public function gradeOpenAnswer(string $prompt, string $toolName): ?string
    {
        return $this->requestChatCompletion($prompt, $toolName, 'text');
    }

    public function generateDocument(string $prompt, string $toolName, ?array $options = []): ?string
    {
        return $this->requestChatCompletion($prompt, $toolName, 'document');
    }

    public function generateImage(string $prompt, string $toolName, ?array $options = []): array|string|null
    {
        $userId = $this->getUserId();
        if (!$userId) {
            throw new RuntimeException('User not authenticated.');
        }

        $cfg = $this->getTypeConfig('image');
        $url = (string) ($cfg['url'] ?? 'https://api.openai.com/v1/images/generations');
        $model = (string) ($cfg['model'] ?? 'gpt-image-2.6-flare');
        $normalizedModel = strtolower(trim($model));
        $size = (string) ($cfg['size'] ?? '1024x1024');
        $requestedFormat = strtolower(trim((string) ($options['format'] ?? '')));
        if (\in_array($requestedFormat, ['square', 'landscape', 'portrait'], true)) {
            $size = match ($requestedFormat) {
                'landscape' => 'dall-e-3' === $normalizedModel ? '1792x1024' : '1536x1024',
                'portrait' => 'dall-e-3' === $normalizedModel ? '1024x1792' : '1024x1536',
                default => '1024x1024',
            };

            if ('dall-e-2' === $normalizedModel) {
                $size = '1024x1024';
            }
        }
        $configuredQuality = isset($cfg['quality']) ? trim((string) $cfg['quality']) : '';
        $quality = '' !== $configuredQuality ? $configuredQuality : ($this->isGptImageModel($normalizedModel) ? 'auto' : 'standard');
        if ($this->isGptImageModel($normalizedModel) && 'standard' === strtolower($quality)) {
            $quality = 'auto';
        }
        $n = (int) ($options['n'] ?? ($cfg['n'] ?? 1));

        $promptTrimmed = trim($prompt);
        $promptForLog = mb_substr($promptTrimmed, 0, 200);

        if ('dall-e-3' === $model && 1 !== $n) {
            error_log(\sprintf('[AI][OpenAI][image] Model "%s" only supports n=1. Forcing n from %d to 1.', $model, $n));
            $n = 1;
        }

        $payload = [
            'model' => $model,
            'prompt' => $promptTrimmed,
            'size' => $size,
            'quality' => $quality,
            'n' => $n,
        ];

        // response_format is deliberately absent. New OpenAI image models reject it,
        // and the provider already supports both b64_json and url responses.

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => $this->buildAuthHeaders(true),
                'json' => $payload,
            ]);

            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $requestId = $this->extractRequestId($headers);

            $raw = $response->getContent(false);
            $rawForLog = mb_substr((string) $raw, 0, 2000);

            if ($status >= 400) {
                $decoded = json_decode((string) $raw, true);
                $msg = $decoded['error']['message'] ?? null;
                $type = $decoded['error']['type'] ?? null;
                $code = $decoded['error']['code'] ?? null;
                $param = $decoded['error']['param'] ?? null;

                $finalMsg = $msg ?: 'OpenAI returned an error response.';

                return 'Error: '.$finalMsg;
            }

            $data = json_decode((string) $raw, true);
            if (!\is_array($data)) {
                return 'Error: Invalid JSON response from OpenAI.';
            }

            if (!isset($data['data'][0]) || !\is_array($data['data'][0])) {
                return 'Error: OpenAI response missing image data.';
            }

            $item = $data['data'][0];

            $result = [
                'content' => null,
                'url' => null,
                'is_base64' => false,
                'content_type' => 'image/png',
                'revised_prompt' => $item['revised_prompt'] ?? null,
            ];

            if (isset($item['b64_json']) && \is_string($item['b64_json']) && '' !== $item['b64_json']) {
                $result['content'] = $item['b64_json'];
                $result['is_base64'] = true;
            } elseif (isset($item['url']) && \is_string($item['url']) && '' !== $item['url']) {
                $result['url'] = $item['url'];
                $result['is_base64'] = false;
            } else {
                return 'Error: OpenAI response did not include image content.';
            }

            $this->saveAiRequest(
                $userId,
                $toolName,
                $promptTrimmed,
                'openai',
                (int) ($data['usage']['prompt_tokens'] ?? 0),
                (int) ($data['usage']['completion_tokens'] ?? 0),
                (int) ($data['usage']['total_tokens'] ?? 0)
            );

            return $result;
        } catch (Exception $e) {
            error_log('[AI][OpenAI][image] Exception: '.$e->getMessage());

            return 'Error: '.$e->getMessage();
        }
    }

    public function generateVideo(string $prompt, string $toolName, ?array $options = []): array|string|null
    {
        $userId = $this->getUserId();
        if (!$userId) {
            throw new RuntimeException('User not authenticated.');
        }

        $cfg = $this->getTypeConfig('video');
        $url = (string) ($cfg['url'] ?? 'https://api.openai.com/v1/videos');
        $model = (string) ($cfg['model'] ?? 'sora-2');
        $seconds = (string) ($options['seconds'] ?? ($cfg['seconds'] ?? '8'));
        $size = (string) ($options['size'] ?? ($cfg['size'] ?? '720x1280'));

        $model = strtolower(trim($model));
        $seconds = trim((string) $seconds);
        $size = trim((string) $size);

        if (!\in_array($model, self::ALLOWED_VIDEO_MODELS, true)) {
            return 'Error: Invalid value for model. Expected one of: '.implode(', ', self::ALLOWED_VIDEO_MODELS).'.';
        }

        if (!\in_array($seconds, self::ALLOWED_VIDEO_SECONDS, true)) {
            return 'Error: Invalid value for seconds. Expected one of: '.implode(', ', self::ALLOWED_VIDEO_SECONDS).'.';
        }

        if (!\in_array($size, self::ALLOWED_VIDEO_SIZES, true)) {
            return 'Error: Invalid value for size. Expected one of: '.implode(', ', self::ALLOWED_VIDEO_SIZES).'.';
        }

        $promptTrimmed = trim($prompt);
        $promptForLog = mb_substr($promptTrimmed, 0, 200);

        try {
            $fields = [
                'model' => $model,
                'prompt' => $promptTrimmed,
                'seconds' => $seconds,
                'size' => $size,
            ];

            if (
                isset($options['input_reference_path'])
                && \is_string($options['input_reference_path'])
                && '' !== $options['input_reference_path']
            ) {
                $path = $options['input_reference_path'];
                if (is_readable($path)) {
                    $fields['input_reference'] = DataPart::fromPath($path);
                } else {
                    error_log('[AI][OpenAI][video] input_reference_path is not readable: '.$path);
                }
            }

            $formData = new FormDataPart($fields);

            $headers = array_merge(
                $this->buildAuthHeaders(false),
                $formData->getPreparedHeaders()->toArray(),
                [
                    'Accept' => 'application/json',
                ]
            );

            $response = $this->httpClient->request('POST', $url, [
                'headers' => $headers,
                'body' => $formData->bodyToIterable(),
            ]);

            $status = $response->getStatusCode();
            $respHeaders = $response->getHeaders(false);
            $requestId = $this->extractRequestId($respHeaders);

            $raw = (string) $response->getContent(false);
            $rawForLog = mb_substr($raw, 0, 2000);

            if ($status >= 400) {
                $err = $this->decodeOpenAiError($raw);
                $finalMsg = (string) ($err['message'] ?? '');

                if ('' === trim($finalMsg)) {
                    $finalMsg = \sprintf(
                        'OpenAI returned HTTP %d. Ensure your project/org has access to model "%s" and the organization is verified if required.',
                        $status,
                        $model
                    );
                }

                return 'Error: '.$finalMsg;
            }

            $data = json_decode($raw, true);
            if (!\is_array($data)) {
                return 'Error: Invalid JSON response from OpenAI.';
            }

            if (!isset($data['id']) || !\is_string($data['id']) || '' === trim($data['id'])) {
                return 'Error: OpenAI response missing "id".';
            }

            $result = [
                'id' => $data['id'],
                'status' => (string) ($data['status'] ?? ''),
                'content' => null,
                'url' => null,
                'is_base64' => false,
                'content_type' => 'video/mp4',
                'revised_prompt' => null,
                'job' => $data,
            ];

            $this->saveAiRequest($userId, $toolName, $promptTrimmed, 'openai', 0, 0, 0);

            return $result;
        } catch (Exception $e) {
            error_log('[AI][OpenAI][video] Exception: '.$e->getMessage());

            return 'Error: '.$e->getMessage();
        }
    }

    public function getVideoJobStatus(string $jobId): ?array
    {
        $cfg = $this->getTypeConfig('video');
        $statusUrlTpl = (string) ($cfg['status_url'] ?? 'https://api.openai.com/v1/videos/{id}');
        $statusUrl = str_replace('{id}', rawurlencode($jobId), $statusUrlTpl);

        try {
            $response = $this->httpClient->request('GET', $statusUrl, [
                'headers' => $this->buildAuthHeaders(false),
            ]);

            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $requestId = $this->extractRequestId($headers);

            $raw = (string) $response->getContent(false);

            if ($status >= 400) {
                $msg = $this->extractOpenAiErrorMessage($raw);

                return [
                    'id' => $jobId,
                    'status' => 'failed',
                    'error' => $msg,
                    'job' => null,
                ];
            }

            $data = json_decode($raw, true);
            if (!\is_array($data)) {
                return [
                    'id' => $jobId,
                    'status' => '',
                    'error' => 'Invalid JSON response from OpenAI.',
                    'job' => null,
                ];
            }

            return [
                'id' => (string) ($data['id'] ?? $jobId),
                'status' => (string) ($data['status'] ?? ''),
                'error' => null,
                'job' => $data,
            ];
        } catch (Exception $e) {
            error_log('[AI][OpenAI][video] getVideoJobStatus exception: '.$e->getMessage());

            return [
                'id' => $jobId,
                'status' => '',
                'error' => $e->getMessage(),
                'job' => null,
            ];
        }
    }

    public function getVideoJobContentAsBase64(string $jobId, int $maxBytes = 15728640): ?array
    {
        $cfg = $this->getTypeConfig('video');
        $contentUrlTpl = (string) ($cfg['content_url'] ?? 'https://api.openai.com/v1/videos/{id}/content');
        $contentUrl = str_replace('{id}', rawurlencode($jobId), $contentUrlTpl);

        // Optional query variant (e.g. "preview") if you want smaller payloads for UI previews.
        // Keep empty by default.
        $variant = isset($cfg['content_variant']) ? trim((string) $cfg['content_variant']) : '';
        if ('' !== $variant) {
            $separator = (str_contains($contentUrl, '?')) ? '&' : '?';
            $contentUrl .= $separator.'variant='.rawurlencode($variant);
        }

        try {
            $response = $this->httpClient->request('GET', $contentUrl, [
                'headers' => array_merge($this->buildAuthHeaders(false), [
                    'Accept' => '*/*',
                ]),
            ]);

            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            $requestId = $this->extractRequestId($headers);

            $contentType = (string) ($headers['content-type'][0] ?? 'video/mp4');
            $raw = (string) $response->getContent(false);

            if ($status >= 400) {
                $msg = $this->extractOpenAiErrorMessage($raw);

                return [
                    'is_base64' => false,
                    'content' => null,
                    'url' => null,
                    'content_type' => $contentType,
                    'error' => $msg,
                ];
            }

            // Sometimes the content endpoint can return JSON with a URL.
            if ('' !== $raw && ('{' === $raw[0] || '[' === $raw[0])) {
                $json = json_decode($raw, true);
                if (\is_array($json)) {
                    $url = $json['url'] ?? ($json['data']['url'] ?? null);
                    if (\is_string($url) && '' !== trim($url)) {
                        return [
                            'is_base64' => false,
                            'content' => null,
                            'url' => trim($url),
                            'content_type' => 'video/mp4',
                            'error' => null,
                        ];
                    }
                }

                return [
                    'is_base64' => false,
                    'content' => null,
                    'url' => null,
                    'content_type' => 'video/mp4',
                    'error' => 'Content endpoint returned JSON but no URL was found.',
                ];
            }

            if (\strlen($raw) > $maxBytes) {
                return [
                    'is_base64' => false,
                    'content' => null,
                    'url' => null,
                    'content_type' => $contentType,
                    'error' => 'Video exceeded the maximum allowed size.',
                ];
            }

            return [
                'is_base64' => true,
                'content' => base64_encode($raw),
                'url' => null,
                'content_type' => $contentType,
                'error' => null,
            ];
        } catch (Exception $e) {
            error_log('[AI][OpenAI][video] getVideoJobContentAsBase64 exception: '.$e->getMessage());

            return [
                'is_base64' => false,
                'content' => null,
                'url' => null,
                'content_type' => 'video/mp4',
                'error' => $e->getMessage(),
            ];
        }
    }

    private function requestChatCompletion(string $prompt, string $toolName, string $type): ?string
    {
        $userId = $this->getUserId();
        if (!$userId) {
            throw new RuntimeException('User not authenticated.');
        }

        $cfg = $this->getTypeConfig($type);
        if ('document' === $type && empty($cfg)) {
            $cfg = $this->getTypeConfig('text');
        }

        if (empty($cfg)) {
            error_log('[AI][OpenAI] Missing config for type: '.$type);

            return 'Error: OpenAI configuration is missing for type '.$type.'.';
        }

        $url = (string) ($cfg['url'] ?? 'https://api.openai.com/v1/chat/completions');
        $model = (string) ($cfg['model'] ?? 'gpt-6-luna');
        $temperature = (float) ($cfg['temperature'] ?? 0.7);

        $isResponses = str_contains($url, '/responses');

        // Normalize token option across endpoints
        $maxTokens = (int) ($cfg['max_tokens'] ?? 1000);
        $maxOutputTokens = (int) ($cfg['max_output_tokens'] ?? $maxTokens);

        $system = 'You are a helpful AI assistant that generates structured educational content.';

        $payload = $isResponses
            ? [
                'model' => $model,
                ...$this->responsesLimits($model, $temperature, $maxOutputTokens),
                'input' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $prompt],
                ],
            ]
            : [
                'model' => $model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $prompt],
                ],
            ] + $this->chatLimits($model, $temperature, $maxTokens);

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => $this->buildAuthHeaders(true),
                'json' => $payload,
            ]);

            $status = $response->getStatusCode();
            $raw = (string) $response->getContent(false);
            $data = json_decode($raw, true);

            if (!\is_array($data)) {
                error_log('[AI][OpenAI] Invalid JSON response (status='.$status.'): '.mb_substr($raw, 0, 1200));

                return 'Error: Invalid JSON response from OpenAI.';
            }

            if (isset($data['error'])) {
                $msg = $data['error']['message'] ?? 'OpenAI returned an error response.';
                $msg = \is_string($msg) ? trim($msg) : 'OpenAI returned an error response.';
                error_log('[AI][OpenAI] Error response (status='.$status.'): '.$msg);

                return 'Error: '.$msg;
            }

            $generatedContent = null;

            if ($isResponses) {
                $generatedContent = $this->extractResponsesApiText($data);
            } else {
                $generatedContent = $data['choices'][0]['message']['content'] ?? ($data['choices'][0]['text'] ?? null);
            }

            if (!\is_string($generatedContent) || '' === trim($generatedContent)) {
                error_log('[AI][OpenAI] Empty content returned (type='.$type.', status='.$status.'). Raw: '.mb_substr($raw, 0, 1200));

                return 'Error: Empty response from OpenAI.';
            }

            $usage = \is_array($data['usage'] ?? null) ? $data['usage'] : [];

            // Chat Completions usage
            $promptTokens = (int) ($usage['prompt_tokens'] ?? 0);
            $completionTokens = (int) ($usage['completion_tokens'] ?? 0);
            $totalTokens = (int) ($usage['total_tokens'] ?? ($promptTokens + $completionTokens));

            // Responses usage (if present)
            if (isset($usage['input_tokens']) || isset($usage['output_tokens'])) {
                $promptTokens = (int) ($usage['input_tokens'] ?? $promptTokens);
                $completionTokens = (int) ($usage['output_tokens'] ?? $completionTokens);
                $totalTokens = (int) ($usage['total_tokens'] ?? ($promptTokens + $completionTokens));
            }

            $this->saveAiRequest(
                $userId,
                $toolName,
                $prompt,
                'openai',
                $promptTokens,
                $completionTokens,
                $totalTokens
            );

            return trim((string) $generatedContent);
        } catch (Throwable $e) {
            error_log('[AI][OpenAI] Exception: '.$e->getMessage());

            return 'Error: '.$e->getMessage();
        }
    }

    private function filterValidAikenQuestions(string $quizContent): array
    {
        $questions = preg_split('/\n{2,}/', trim($quizContent));

        $validQuestions = [];
        foreach ($questions as $questionBlock) {
            $lines = explode("\n", trim($questionBlock));

            if (\count($lines) < 6) {
                continue;
            }

            $options = \array_slice($lines, 1, 4);
            $validOptions = array_filter($options, static fn ($line) => (bool) preg_match('/^[A-D]\. .+/', $line));

            $answerLine = end($lines);
            if (4 === \count($validOptions) && \is_string($answerLine) && preg_match('/^ANSWER: [A-D]$/', $answerLine)) {
                $validQuestions[] = implode("\n", $lines);
            }
        }

        return $validQuestions;
    }

    private function isGptImageModel(string $model): bool
    {
        return str_starts_with(strtolower(trim($model)), 'gpt-image-');
    }

    private function getTypeConfig(string $type): array
    {
        $cfg = $this->providerConfig[$type] ?? null;

        return \is_array($cfg) ? $cfg : [];
    }

    private function buildAuthHeaders(bool $json): array
    {
        $headers = [
            'Authorization' => 'Bearer '.$this->apiKey,
        ];

        if ('' !== trim($this->organizationId)) {
            $headers['OpenAI-Organization'] = $this->organizationId;
        }

        $projectId = (string) ($this->providerConfig['project_id'] ?? '');
        if ('' !== trim($projectId)) {
            $headers['OpenAI-Project'] = $projectId;
        }

        if ($json) {
            $headers['Content-Type'] = 'application/json';
        }

        return $headers;
    }

    private function saveAiRequest(
        int $userId,
        string $toolName,
        string $requestText,
        string $provider,
        int $promptTokens = 0,
        int $completionTokens = 0,
        int $totalTokens = 0
    ): void {
        try {
            $aiRequest = new AiRequests();
            $aiRequest
                ->setUserId($userId)
                ->setToolName($toolName)
                ->setRequestText($requestText)
                ->setPromptTokens($promptTokens)
                ->setCompletionTokens($completionTokens)
                ->setTotalTokens($totalTokens)
                ->setAiProvider($provider)
            ;

            $this->aiRequestsRepository->save($aiRequest);
        } catch (Exception $e) {
            error_log('[AI] Failed to save AiRequests record: '.$e->getMessage());
        }
    }

    private function getUserId(): ?int
    {
        $user = $this->security->getUser();

        return $user instanceof UserInterface ? $user->getId() : null;
    }

    private function extractRequestId(array $headers): string
    {
        return (string) ($headers['x-request-id'][0] ?? $headers['request-id'][0] ?? '');
    }

    private function extractOpenAiErrorMessage(string $raw): string
    {
        $decoded = json_decode($raw, true);
        if (\is_array($decoded)) {
            $msg = $decoded['error']['message'] ?? null;
            if (\is_string($msg) && '' !== trim($msg)) {
                return trim($msg);
            }
        }

        return 'OpenAI returned an error response.';
    }

    private function safeTruncate(string $s, int $max = 2000): string
    {
        return mb_substr($s, 0, $max);
    }

    private function decodeOpenAiError(string $raw): array
    {
        $decoded = json_decode($raw, true);

        if (!\is_array($decoded)) {
            return [
                'message' => null,
                'type' => null,
                'code' => null,
                'param' => null,
            ];
        }

        $err = $decoded['error'] ?? null;
        if (!\is_array($err)) {
            return [
                'message' => null,
                'type' => null,
                'code' => null,
                'param' => null,
            ];
        }

        return [
            'message' => isset($err['message']) && \is_string($err['message']) ? $err['message'] : null,
            'type' => isset($err['type']) && \is_string($err['type']) ? $err['type'] : null,
            'code' => isset($err['code']) && \is_string($err['code']) ? $err['code'] : null,
            'param' => isset($err['param']) && \is_string($err['param']) ? $err['param'] : null,
        ];
    }

    /**
     * gpt-6 and later are reasoning models: they only accept the default temperature, count
     * reasoning tokens against the output limit, and need max_completion_tokens on Chat
     * Completions. Effort "none" keeps the whole limit for the answer, as with earlier models.
     */
    private function isReasoningModel(string $model): bool
    {
        return 1 === preg_match('/^gpt-(?:[6-9]|\d{2,})(?:[.-]|$)/', $model);
    }

    /**
     * @return array<string, mixed>
     */
    private function chatLimits(string $model, float $temperature, int $maxTokens): array
    {
        if ($this->isReasoningModel($model)) {
            return ['max_completion_tokens' => $maxTokens, 'reasoning_effort' => 'none'];
        }

        return ['temperature' => $temperature, 'max_tokens' => $maxTokens];
    }

    /**
     * @return array<string, mixed>
     */
    private function responsesLimits(string $model, float $temperature, int $maxOutputTokens): array
    {
        if ($this->isReasoningModel($model)) {
            return ['max_output_tokens' => $maxOutputTokens, 'reasoning' => ['effort' => 'none']];
        }

        return ['temperature' => $temperature, 'max_output_tokens' => $maxOutputTokens];
    }
}
