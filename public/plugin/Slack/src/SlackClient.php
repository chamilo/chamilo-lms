<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\Slack;

use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

use const PHP_URL_HOST;
use const PHP_URL_SCHEME;

/**
 * Minimal Slack client: incoming webhooks and the three Web API methods V1 needs.
 *
 * Every failure is logged and swallowed, so a Slack outage never breaks the user's action.
 * Neither the token nor the webhook URL is ever logged.
 */
class SlackClient
{
    private const TIMEOUT = 3.0;
    private const MAX_DURATION = 5.0;
    private const ALLOWED_HOSTS = ['slack.com', 'hooks.slack.com', 'slack-gov.com', 'hooks.slack-gov.com'];
    // Incoming webhooks only live on these hosts, under /services/. The API hosts above are not webhooks.
    private const WEBHOOK_HOSTS = ['hooks.slack.com', 'hooks.slack-gov.com'];

    /**
     * @var array<string, string|null> e-mail => DM channel ID (null when the user is not in Slack)
     */
    private array $dmChannels = [];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly LoggerInterface $logger,
        private readonly string $webhookUrl,
        private readonly string $botToken,
        private readonly string $channel,
        private readonly string $apiBaseUrl = 'https://slack.com/api',
        private readonly bool $allowCustomEndpoints = false,
    ) {}

    /**
     * Posts to the configured channel: chat.postMessage with the bot token, or the webhook.
     *
     * $channel replaces the configured channel (a course's own one). A webhook is bound to the channel
     * it was created for, so the override only applies with the bot token.
     *
     * @param array{text: string, blocks?: array<int, array<string, mixed>>} $message
     */
    public function postToChannel(array $message, string $channel = ''): bool
    {
        $channel = '' !== $channel ? $channel : $this->channel;
        if ('' !== $this->botToken && '' !== $channel) {
            return null !== $this->callApi('chat.postMessage', ['channel' => $channel] + $message);
        }

        if ('' === $this->webhookUrl) {
            return false;
        }

        if (!$this->isAllowedEndpoint($this->webhookUrl, true)) {
            $this->logger->warning('Slack: the webhook URL is not a Slack URL; message not sent.');

            return false;
        }

        try {
            $response = $this->httpClient->request('POST', $this->webhookUrl, [
                'json' => $message,
                'timeout' => self::TIMEOUT,
                'max_duration' => self::MAX_DURATION,
                // A redirect would send the message (and, for the API, the bot token) to another host.
                'max_redirects' => 0,
            ]);
            $status = $response->getStatusCode();
            if (200 !== $status) {
                // The body can echo the request, and the webhook URL itself is a secret. Keep both out of the log.
                $this->logger->warning('Slack: webhook returned HTTP {status}.', [
                    'status' => $status,
                ]);

                return false;
            }

            return true;
        } catch (Throwable $exception) {
            $this->logger->warning('Slack: webhook request failed: {class}', ['class' => $exception::class]);

            return false;
        }
    }

    /**
     * Sends a direct message from the app to the Slack user that has this e-mail address.
     *
     * @param array{text: string, blocks?: array<int, array<string, mixed>>} $message
     */
    public function postToUserByEmail(string $email, array $message): bool
    {
        $email = strtolower(trim($email));
        if ('' === $this->botToken || '' === $email) {
            return false;
        }

        if (!\array_key_exists($email, $this->dmChannels)) {
            $this->dmChannels[$email] = $this->openDirectMessage($email);
        }

        $channel = $this->dmChannels[$email];
        if (null === $channel) {
            return false;
        }

        return null !== $this->callApi('chat.postMessage', ['channel' => $channel] + $message);
    }

    private function openDirectMessage(string $email): ?string
    {
        $lookup = $this->callApi('users.lookupByEmail', ['email' => $email], 'GET', ['users_not_found']);
        $userId = $lookup['user']['id'] ?? null;
        if (!\is_string($userId) || '' === $userId) {
            return null;
        }

        $open = $this->callApi('conversations.open', ['users' => $userId]);
        $channelId = $open['channel']['id'] ?? null;

        return \is_string($channelId) && '' !== $channelId ? $channelId : null;
    }

    /**
     * @param array<string, mixed> $arguments
     * @param array<int, string>   $quietErrors Slack error codes that are expected and not worth a warning
     *
     * @return array<string, mixed>|null the decoded response when Slack answered ok, null otherwise
     */
    private function callApi(string $method, array $arguments, string $httpMethod = 'POST', array $quietErrors = []): ?array
    {
        $url = $this->apiBaseUrl.'/'.$method;
        if (!$this->isAllowedEndpoint($url)) {
            $this->logger->warning('Slack: the API base URL is not a Slack URL; {method} not called.', ['method' => $method]);

            return null;
        }

        $options = [
            'auth_bearer' => $this->botToken,
            'timeout' => self::TIMEOUT,
            'max_duration' => self::MAX_DURATION,
            'max_redirects' => 0,
        ];
        if ('GET' === $httpMethod) {
            $options['query'] = $arguments;
        } else {
            $options['json'] = $arguments;
        }

        try {
            $response = $this->httpClient->request($httpMethod, $url, $options);
            if (429 === $response->getStatusCode()) {
                $this->logger->warning('Slack: {method} rate limited, retry after {seconds}s; message dropped.', [
                    'method' => $method,
                    'seconds' => $response->getHeaders(false)['retry-after'][0] ?? '?',
                ]);

                return null;
            }

            $data = $response->toArray(false);
        } catch (Throwable $exception) {
            $this->logger->warning('Slack: {method} failed: {class}', ['method' => $method, 'class' => $exception::class]);

            return null;
        }

        if (true !== ($data['ok'] ?? false)) {
            $error = \is_string($data['error'] ?? null) ? $data['error'] : 'unknown_error';
            if (!\in_array($error, $quietErrors, true)) {
                $this->logger->warning('Slack: {method} returned {error}', ['method' => $method, 'error' => $error]);
            }

            return null;
        }

        return $data;
    }

    /**
     * @param bool $webhook Incoming webhooks are only https://hooks.slack.com/services/... (or GovSlack)
     */
    private function isAllowedEndpoint(string $url, bool $webhook = false): bool
    {
        if ($this->allowCustomEndpoints) {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
            $host = (string) parse_url($url, PHP_URL_HOST);

            return \in_array($scheme, ['http', 'https'], true) && '' !== $host;
        }

        // @, backslash and control characters are where parse_url and HTTP clients disagree.
        if (1 === preg_match('/[\x00-\x20\\\@]/', $url)) {
            return false;
        }

        $parts = parse_url($url);
        if (!\is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ('https' !== $scheme || '' === $host || str_contains($host, '%') || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if ($webhook) {
            return \in_array($host, self::WEBHOOK_HOSTS, true)
                && str_starts_with((string) ($parts['path'] ?? ''), '/services/');
        }

        return \in_array($host, self::ALLOWED_HOSTS, true);
    }
}
