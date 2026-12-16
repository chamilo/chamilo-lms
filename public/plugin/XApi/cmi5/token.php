<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

// As in lrs.php: the AU calls without the course access check, which would answer an HTML page, not a cmi5 error.
$cidReset = true;

require_once __DIR__.'/../../../main/inc/global.inc.php';

// cmi5 8.2.3: the fetch URL always answers HTTP 200; a failure carries an "error-code"/"error-text" body.
// Codes: 1 already used or expired, 2 security, 3 application.
$sendCmi5Error = static function (string $code, string $text): never {
    $response = new JsonResponse(['error-code' => $code, 'error-text' => $text], Response::HTTP_OK);
    $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    $response->send();

    exit;
};

try {
    if (!XApiPlugin::create()->isEnabled()) {
        $sendCmi5Error('3', 'The xAPI plugin is not enabled.');
    }

    $request = Container::getRequest();
    // Without a session the AU gets the cmi5 error, not the login page that api_block_anonymous_users() sends.
    $user = api_is_anonymous() ? null : api_get_user_entity();

    if (null === $user) {
        $sendCmi5Error('2', 'Authenticated user required.');
    }

    if ('POST' !== $request->getMethod()) {
        $sendCmi5Error('3', 'The fetch URL must be requested with POST.');
    }

    $launchSessionId = trim((string) $request->query->get('session'));

    if ('' === $launchSessionId) {
        $sendCmi5Error('3', 'Missing launch session identifier.');
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        @session_start();
    }

    // cmi5 8.2.3.1: the fetch URL is one-time use, so a second request must not return the token again.
    if (isset($_SESSION['xapi_cmi5_tokens'][$launchSessionId])) {
        $sendCmi5Error('1', 'The authorization token has already been returned.');
    }

    // Only a launch that cmi5/launch.php started for this user gets a token, limited to that launch.
    $launch = $_SESSION['xapi_cmi5_launches'][$launchSessionId] ?? null;

    if (!is_array($launch) || (int) ($launch['user_id'] ?? 0) !== (int) $user->getId()) {
        $sendCmi5Error('2', 'Unknown launch session.');
    }

    if ((int) ($launch['expires_at'] ?? 0) < time()) {
        $sendCmi5Error('1', 'The launch session has expired.');
    }

    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

    if (!isset($_SESSION['xapi_cmi5_tokens']) || !is_array($_SESSION['xapi_cmi5_tokens'])) {
        $_SESSION['xapi_cmi5_tokens'] = [];
    }

    $_SESSION['xapi_cmi5_tokens'][$launchSessionId] = [
        'token' => $token,
        'user_id' => (int) $user->getId(),
        'course_id' => (int) $request->query->getInt('cid', 0),
        'session_id' => (int) $request->query->getInt('sid', 0),
        'group_id' => (int) $request->query->getInt('gid', 0),
        'agent' => $launch['agent'],
        'activity' => (string) $launch['activity'],
        'registration' => (string) $launch['registration'],
        'created_at' => time(),
        'expires_at' => time() + 3600,
    ];

    $response = new JsonResponse(
        ['auth-token' => $token],
        Response::HTTP_OK
    );
    $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    $response->send();

    exit;
} catch (Throwable $exception) {
    error_log('cmi5 token.php: '.$exception->getMessage());

    $sendCmi5Error('3', 'Unable to issue the authorization token.');
}
