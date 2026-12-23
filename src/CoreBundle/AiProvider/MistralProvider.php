<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\CoreBundle\AiProvider;

use Chamilo\CoreBundle\Entity\AiRequests;
use Chamilo\CoreBundle\Repository\AiRequestsRepository;
use Chamilo\CoreBundle\Settings\SettingsManager;
use Exception;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

final class MistralProvider implements AiProviderInterface, AiDocumentProviderInterface, AiTextDocumentInputInterface
{
    private string $apiKey;
    private ?string $lastTextError = null;

    // Text defaults
    private string $textApiUrl;
    private string $textModel;
    private float $textTemperature;
    private int $textMaxTokens;

    // Document defaults (fallbacks to text if missing)
    private string $documentApiUrl;
    private string $documentModel;
    private float $documentTemperature;
    private int $documentMaxTokens;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly SettingsManager $settingsManager,
        private readonly AiRequestsRepository $aiRequestsRepository,
        private readonly Security $security
    ) {
        $config = $this->readProvidersConfig();

        if (!isset($config['mistral']) || !\is_array($config['mistral'])) {
            throw new RuntimeException('Mistral configuration is missing.');
        }

        $providerConfig = $config['mistral'];

        $this->apiKey = (string) ($providerConfig['api_key'] ?? '');
        if ('' === $this->apiKey) {
            throw new RuntimeException('Mistral API key is missing.');
        }

        $textCfg = $providerConfig['text'] ?? null;
        if (!\is_array($textCfg)) {
            throw new RuntimeException('Mistral configuration for text processing is missing.');
        }

        $this->textApiUrl = (string) ($textCfg['url'] ?? 'https://api.mistral.ai/v1/chat/completions');
        $this->textModel = (string) ($textCfg['model'] ?? 'mistral-small-latest');
        $this->textTemperature = (float) ($textCfg['temperature'] ?? 0.7);
        $this->textMaxTokens = (int) ($textCfg['max_tokens'] ?? 1000);

        $docCfg = $providerConfig['document'] ?? null;

        $this->documentApiUrl = \is_array($docCfg) ? (string) ($docCfg['url'] ?? $this->textApiUrl) : $this->textApiUrl;
        $this->documentModel = \is_array($docCfg) ? (string) ($docCfg['model'] ?? $this->textModel) : $this->textModel;
        $this->documentTemperature = \is_array($docCfg) ? (float) ($docCfg['temperature'] ?? $this->textTemperature) : $this->textTemperature;
        $this->documentMaxTokens = \is_array($docCfg) ? (int) ($docCfg['max_tokens'] ?? $this->textMaxTokens) : $this->textMaxTokens;
    }

    /**
     * Chat-style entrypoint (OpenAI-compatible).
     *
     * @param array<int, array{role:string,content:string}> $messages
     * @param array<string,mixed>                           $options
     */
    public function chat(array $messages, array $options = []): string
    {
        $userId = $this->getUserId();
        if (!$userId) {
            error_log('[AI][Mistral][chat] User not authenticated.');

            return 'Error: User is not authenticated.';
        }

        $normalized = $this->normalizeChatMessages($messages);
        if (empty($normalized)) {
            error_log('[AI][Mistral][chat] Empty messages payload.');

            return 'Error: Empty chat messages.';
        }

        $resolved = $this->resolveTextOptions($options);

        $payload = [
            'model' => $resolved['model'],
            'messages' => $normalized,
            'temperature' => $resolved['temperature'],
            'max_tokens' => $resolved['max_tokens'],
        ];

        // Optional safe overrides
        if (isset($options['top_p'])) {
            $payload['top_p'] = (float) $options['top_p'];
        }

        try {
            $response = $this->httpClient->request('POST', $resolved['url'], [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
            ]);

            $statusCode = $response->getStatusCode();
            $data = $response->toArray(false);

            if (200 !== $statusCode) {
                error_log('[AI][Mistral][chat] Invalid response (status='.$statusCode.').');

                return 'Error: Invalid response from Mistral.';
            }

            if (\is_array($data) && isset($data['error'])) {
                $msg = $data['error']['message'] ?? 'Mistral returned an error response.';
                $msg = \is_string($msg) ? trim($msg) : 'Mistral returned an error response.';
                error_log('[AI][Mistral][chat] Error response: '.$msg);

                return 'Error: '.$msg;
            }

            $generated = $data['choices'][0]['message']['content'] ?? null;
            if (!\is_string($generated) || '' === trim($generated)) {
                error_log('[AI][Mistral][chat] Empty content returned.');

                return 'Error: Empty response from Mistral.';
            }

            $usage = $data['usage'] ?? [];
            $promptTokens = (int) ($usage['prompt_tokens'] ?? 0);
            $completionTokens = (int) ($usage['completion_tokens'] ?? 0);
            $totalTokens = (int) ($usage['total_tokens'] ?? ($promptTokens + $completionTokens));

            $aiRequest = new AiRequests();
            $aiRequest
                ->setUserId($userId)
                ->setToolName('chat')
                ->setRequestText($this->messagesForLog($normalized, 900))
                ->setPromptTokens($promptTokens)
                ->setCompletionTokens($completionTokens)
                ->setTotalTokens($totalTokens)
                ->setAiProvider('mistral')
            ;

            $this->aiRequestsRepository->save($aiRequest);

            return trim($generated);
        } catch (Exception $e) {
            error_log('[AI][Mistral][chat] Exception: '.$e->getMessage());

            return 'Error: '.$e->getMessage();
        }
    }

    /**
     * Prompt-style entrypoint used by TaskGrader text mode and other features.
     *
     * @param array<string,mixed> $options
     */
    public function generateText(string $prompt, array $options = []): string
    {
        $prompt = trim($prompt);
        if ('' === $prompt) {
            return 'Error: Empty prompt.';
        }

        $messages = [
            ['role' => 'system', 'content' => 'You are a helpful assistant.'],
            ['role' => 'user', 'content' => $prompt],
        ];

        return $this->chat($messages, $options);
    }

    /**
     * Send a PDF inline (document_url data URI) through chat/completions.
     *
     * @param array<string,mixed> $options
     */
    public function generateTextFromDocument(
        string $prompt,
        string $toolName,
        string $filename,
        string $mimeType,
        string $binaryContent,
        array $options = []
    ): ?string {
        $userId = $this->getUserId();
        if (!$userId) {
            error_log('[AI][Mistral][document_input] User not authenticated.');

            return 'Error: User is not authenticated.';
        }

        $promptTrimmed = trim($prompt);
        if ('' === $promptTrimmed) {
            return 'Error: Empty prompt.';
        }

        if ('' === trim($filename) || '' === trim($mimeType) || '' === $binaryContent) {
            return 'Error: Missing document payload.';
        }

        if ('application/pdf' !== strtolower(trim($mimeType))) {
            return 'Error: Unsupported document type.';
        }

        $resolved = $this->resolveTextOptions($options);

        $payload = [
            'model' => $resolved['model'],
            'messages' => [
                [
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $promptTrimmed],
                        [
                            'type' => 'document_url',
                            'document_url' => 'data:application/pdf;base64,'.base64_encode($binaryContent),
                        ],
                    ],
                ],
            ],
            'temperature' => $resolved['temperature'],
            'max_tokens' => $resolved['max_tokens'],
        ];

        try {
            $response = $this->httpClient->request('POST', $resolved['url'], [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
            ]);

            $statusCode = $response->getStatusCode();
            $data = $response->toArray(false);

            if (isset($data['error'])) {
                $msg = $data['error']['message'] ?? 'Mistral returned an error response.';
                $msg = \is_string($msg) ? trim($msg) : 'Mistral returned an error response.';
                error_log('[AI][Mistral][document_input] Error response: '.$msg);

                return 'Error: '.$msg;
            }

            if (200 !== $statusCode) {
                error_log('[AI][Mistral][document_input] Invalid response (status='.$statusCode.').');

                return 'Error: Invalid response from Mistral.';
            }

            $generated = $data['choices'][0]['message']['content'] ?? null;
            if (!\is_string($generated) || '' === trim($generated)) {
                error_log('[AI][Mistral][document_input] Empty content returned.');

                return 'Error: Empty response from Mistral.';
            }

            $usage = $data['usage'] ?? [];
            $promptTokens = (int) ($usage['prompt_tokens'] ?? 0);
            $completionTokens = (int) ($usage['completion_tokens'] ?? 0);

            $aiRequest = new AiRequests();
            $aiRequest
                ->setUserId($userId)
                ->setToolName($toolName)
                ->setRequestText(mb_substr($promptTrimmed, 0, 900))
                ->setPromptTokens($promptTokens)
                ->setCompletionTokens($completionTokens)
                ->setTotalTokens((int) ($usage['total_tokens'] ?? ($promptTokens + $completionTokens)))
                ->setAiProvider('mistral')
            ;
            $this->aiRequestsRepository->save($aiRequest);

            return trim($generated);
        } catch (Throwable $e) {
            error_log('[AI][Mistral][document_input] Exception: '.$e->getMessage());

            return 'Error: '.$e->getMessage();
        }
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

        return $this->requestMistral($this->textApiUrl, $this->textModel, $this->textTemperature, $this->textMaxTokens, $prompt, 'quiz');
    }

    public function generateLearnPath(string $topic, int $chaptersCount, string $language, int $wordsCount, bool $addTests, int $numQuestions): ?array
    {
        $tocPrompt = \sprintf(
            'Generate a structured table of contents for a course in "%s" with %d chapters on "%s".
            Return a numbered list, each chapter on a new line. No conclusion.',
            $language,
            $chaptersCount,
            $topic
        );

        $this->lastTextError = null;
        $lpStructure = $this->requestMistral($this->textApiUrl, $this->textModel, $this->textTemperature, $this->textMaxTokens, $tocPrompt, 'learnpath');
        if (!$lpStructure) {
            return ['success' => false, 'message' => $this->buildTextFailureMessage('Mistral')];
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

            $chapterContent = $this->requestMistral($this->textApiUrl, $this->textModel, $this->textTemperature, $this->textMaxTokens, $chapterPrompt, 'learnpath');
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

                $quizContent = $this->requestMistral($this->textApiUrl, $this->textModel, $this->textTemperature, $this->textMaxTokens, $quizPrompt, 'learnpath');
                if (!$quizContent) {
                    continue;
                }

                $validQuestions = $this->filterValidAikenQuestions($quizContent);
                if (!empty($validQuestions)) {
                    $quizItems[] = [
                        'title' => 'Quiz: '.$chapter['title'],
                        'content' => implode("\n\n", $validQuestions),
                    ];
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
        return $this->requestMistral($this->textApiUrl, $this->textModel, $this->textTemperature, $this->textMaxTokens, $prompt, $toolName);
    }

    public function generateDocument(string $prompt, string $toolName, ?array $options = []): ?string
    {
        $format = isset($options['format']) ? (string) $options['format'] : '';
        if ('' !== $format) {
            $prompt .= "\n\nOutput format: {$format}.";
        }

        return $this->requestMistral(
            $this->documentApiUrl,
            $this->documentModel,
            $this->documentTemperature,
            $this->documentMaxTokens,
            $prompt,
            $toolName
        );
    }

    private function requestMistral(string $url, string $model, float $temperature, int $maxTokens, string $prompt, string $toolName): ?string
    {
        $this->lastTextError = null;

        $userId = $this->getUserId();
        if (!$userId) {
            $this->lastTextError = 'User is not authenticated.';

            return null;
        }

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => 'You are a helpful AI assistant that generates structured educational content.'],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
        ];

        try {
            $response = $this->httpClient->request('POST', $url, [
                'headers' => [
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Content-Type' => 'application/json',
                ],
                'json' => $payload,
            ]);

            $statusCode = $response->getStatusCode();
            $data = $response->toArray(false);

            if (200 !== $statusCode || !isset($data['choices'][0]['message']['content'])) {
                $message = $data['message'] ?? ($data['error']['message'] ?? 'Invalid or empty response.');
                $message = \is_string($message) ? trim($message) : 'Invalid or empty response.';
                $this->lastTextError = 'HTTP '.$statusCode.': '.$message;
                error_log('[AI][Mistral] Invalid response (status='.$statusCode.'): '.$message);

                return null;
            }

            $generatedContent = (string) $data['choices'][0]['message']['content'];

            $usage = $data['usage'] ?? [];
            $promptTokens = (int) ($usage['prompt_tokens'] ?? 0);
            $completionTokens = (int) ($usage['completion_tokens'] ?? 0);
            $totalTokens = (int) ($usage['total_tokens'] ?? ($promptTokens + $completionTokens));

            $aiRequest = new AiRequests();
            $aiRequest
                ->setUserId($userId)
                ->setToolName($toolName)
                ->setRequestText($prompt)
                ->setPromptTokens($promptTokens)
                ->setCompletionTokens($completionTokens)
                ->setTotalTokens($totalTokens)
                ->setAiProvider('mistral')
            ;

            $this->aiRequestsRepository->save($aiRequest);

            return $generatedContent;
        } catch (Exception $e) {
            $this->lastTextError = $e->getMessage();
            error_log('[AI][Mistral] Exception: '.$e->getMessage());

            return null;
        }
    }

    private function buildTextFailureMessage(string $provider): string
    {
        $detail = trim((string) $this->lastTextError);
        if ('' === $detail) {
            return $provider.' failed to generate the course structure.';
        }

        return $provider.' failed to generate the course structure: '.mb_substr($detail, 0, 1000);
    }

    private function filterValidAikenQuestions(string $quizContent): array
    {
        $questions = preg_split('/\n{2,}/', trim($quizContent)) ?: [];

        $validQuestions = [];
        foreach ($questions as $questionBlock) {
            $lines = explode("\n", trim($questionBlock));

            if (\count($lines) < 6) {
                continue;
            }

            $options = \array_slice($lines, 1, 4);
            $validOptions = array_filter($options, static fn ($line) => (bool) preg_match('/^[A-D]\. .+/', $line));

            $answerLine = (string) end($lines);
            if (4 === \count($validOptions) && preg_match('/^ANSWER: [A-D]$/', $answerLine)) {
                $validQuestions[] = implode("\n", $lines);
            }
        }

        return $validQuestions;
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
            $content = trim((string) ($m['content'] ?? ''));

            if ('' === $content) {
                continue;
            }

            $parts[] = strtoupper((string) $role).': '.mb_substr($content, 0, 300);
        }

        $s = implode(' | ', $parts);

        return mb_substr($s, 0, $maxChars);
    }

    /**
     * @param array<string,mixed> $options
     *
     * @return array{url:string,model:string,temperature:float,max_tokens:int}
     */
    private function resolveTextOptions(array $options): array
    {
        $url = (string) ($options['url'] ?? $this->textApiUrl);
        $model = (string) ($options['model'] ?? $this->textModel);
        $temperature = (float) ($options['temperature'] ?? $this->textTemperature);

        $maxTokens = $options['max_tokens'] ?? ($options['max_output_tokens'] ?? null);
        $maxTokens = (int) ($maxTokens ?? $this->textMaxTokens);

        if ($maxTokens <= 0) {
            $maxTokens = $this->textMaxTokens > 0 ? $this->textMaxTokens : 1000;
        }

        return [
            'url' => $url,
            'model' => $model,
            'temperature' => $temperature,
            'max_tokens' => $maxTokens,
        ];
    }

    private function getUserId(): ?int
    {
        $user = $this->security->getUser();

        return $user instanceof UserInterface ? $user->getId() : null;
    }

    private function readProvidersConfig(): array
    {
        $configJson = $this->settingsManager->getSetting('ai_helpers.ai_providers', true);

        if (\is_string($configJson)) {
            return json_decode($configJson, true) ?? [];
        }

        if (\is_array($configJson)) {
            return $configJson;
        }

        return [];
    }
}
