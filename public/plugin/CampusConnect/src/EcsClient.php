<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\CampusConnect;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

use const FILTER_VALIDATE_URL;
use const JSON_THROW_ON_ERROR;

/** ECS course exchange. Never follows resource URLs or consumes event queues. */
final class EcsClient
{
    private const MAX_BYTES = 524288;
    private readonly string $baseUrl;

    public function __construct(
        private readonly HttpClientInterface $client,
        string $baseUrl,
        private readonly string $username,
        #[SensitiveParameter]
        private readonly string $password,
    ) {
        $parts = parse_url($baseUrl);
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL)
            || false === $parts
            || 'https' !== ($parts['scheme'] ?? '')
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f]/', $baseUrl)
            || str_contains($baseUrl, '\\')
            || '' === trim($username)
            || str_contains($username, ':')
            || '' === $password
            || preg_match('/[\x00-\x1f\x7f]/', $username.$password)
        ) {
            throw new InvalidArgumentException('Invalid ECS connection configuration.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
    }

    /**
     * Bind local assignments to the configured ECS endpoint and authenticated participant.
     */
    public function assignmentScope(int $pid): string
    {
        if ($pid <= 0) {
            throw new InvalidArgumentException('Invalid ECS participant.');
        }

        return hash('sha256', json_encode([$this->baseUrl, $this->username, $pid], JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<array{community: string, cid: int, participant: string, mid: int, pid: int, self: bool}>
     */
    public function memberships(): array
    {
        return self::parseMemberships($this->read('/sys/memberships', 'application/json'));
    }

    /**
     * @return list<string>
     */
    public function receivedCourseLinks(): array
    {
        return self::parseCourseLinks($this->read('/campusconnect/courselinks', 'text/uri-list'));
    }

    /**
     * @return list<string>
     */
    public function sentCourseLinks(): array
    {
        return self::parseCourseLinks($this->read('/campusconnect/courselinks?sender=true', 'text/uri-list'));
    }

    /**
     * @return array{name: string, url: string, courseID: string, description: string, status: string, lang: string}
     */
    public function courseLink(string $id): array
    {
        return self::parseCourse($this->read(self::coursePath($id), 'application/json'));
    }

    /**
     * @return array{ownerPid: int, owned: bool, receiverMids: list<int>, received: bool}
     */
    public function courseLinkDetails(string $id): array
    {
        return self::parseDetails($this->read(self::coursePath($id).'/details', 'application/json'), $id);
    }

    /**
     * @param array{name: string, url: string, courseID: string, description: string, status: string, lang: string} $course
     */
    public function publishCourse(array $course, int $mid): string
    {
        $payload = self::encodeCourse($course);
        $course = self::parseCourse($payload);
        $this->assertReceiver($mid);
        $result = $this->request('POST', '/campusconnect/courselinks', 'application/json', 201, $payload, $mid);

        $id = self::parseCreatedLocation($result['headers']['location'][0] ?? '');
        $this->assertPublication($id, $course, $mid);

        return $id;
    }

    /**
     * @param array{name: string, url: string, courseID: string, description: string, status: string, lang: string} $course
     */
    public function updateCourse(string $id, array $course, int $mid): void
    {
        $payload = self::encodeCourse($course);
        $course = self::parseCourse($payload);
        $this->assertReceiver($mid);
        $this->assertOwnedCourse($id, $course['courseID'], $course['url']);
        $this->request('PUT', self::coursePath($id), 'application/json', 200, $payload, $mid);
        $this->assertPublication($id, $course, $mid);
    }

    public function withdrawCourse(string $id, string $courseKey, string $courseUrl): void
    {
        $this->assertOwnedCourse($id, $courseKey, $courseUrl);
        $this->request('DELETE', self::coursePath($id), 'application/json', 200);
        if (\in_array($id, $this->sentCourseLinks(), true)) {
            throw new RuntimeException('ECS withdrawal could not be confirmed.');
        }
    }

    /**
     * Check that the configured recipient and sender belong to the same community.
     */
    public function verifyEnrolmentRoute(array $route): void
    {
        $self = $target = false;
        $selfPids = [];
        foreach ($this->memberships() as $row) {
            if ($row['self']) {
                $selfPids[$row['pid']] = true;
                $self = $self || ($row['mid'] === $route['sender_mid'] && $row['cid'] === $route['community_id']
                    && $this->assignmentScope($row['pid']) === $route['ecs_scope']);
            } else {
                $target = $target || ($row['pid'] === $route['owner_pid'] && $row['mid'] === $route['receiver_mid'] && $row['cid'] === $route['community_id']);
            }
        }
        if (!$self || !$target || 1 !== \count($selfPids)) {
            throw new RuntimeException('ECS enrolment route is not available.');
        }
    }

    public function verifyCmsCourse(array $route): void
    {
        $path = self::enrolmentPath('courses', $route['cms_id']);
        $data = self::jsonObject($this->read($path, 'application/json'));
        if (($data->lectureID ?? null) !== $route['lecture_id']) {
            throw new RuntimeException('CMS course identity changed.');
        }
        $this->verifyOwnedTransfer('courses', $route['cms_id'], $route);
    }

    /**
     * @return list<string>
     */
    public function sentMemberships(): array
    {
        $body = $this->read('/campusconnect/course_members?sender=true', 'text/uri-list');
        $ids = [];
        foreach (preg_split('/\r\n|\n|\r/', $body) ?: [] as $line) {
            $line = trim($line);
            if ('' === $line || str_starts_with($line, '#')) {
                continue;
            }
            if (!preg_match('~\A/?(?:campusconnect/)?course_members/([1-9][0-9]{0,19})\z~D', $line, $matches)) {
                throw new RuntimeException('Invalid ECS membership reference.');
            }
            $ids[] = $matches[1];
        }

        return array_values(array_unique($ids));
    }

    public function publishMembership(array $route): string
    {
        $payload = json_encode(RemoteEnrolment::payload($route), JSON_THROW_ON_ERROR);
        $response = $this->request('POST', '/campusconnect/course_members', 'application/json', 201, $payload, $route['receiver_mid']);
        $location = $response['headers']['location'][0] ?? '';
        $parts = parse_url($location);
        if (false === $parts || (isset($parts['scheme']) && !\in_array($parts['scheme'], ['http', 'https'], true))
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass']) || preg_match('/[\x00-\x20\x7f]/', $location) || str_contains($location, '\\')
            || !preg_match('~(?:^|/)campusconnect/course_members/([1-9][0-9]{0,19})\z~D', $parts['path'] ?? '', $matches)) {
            throw new RuntimeException('Membership creation could not be confirmed. Reconcile before retrying.');
        }

        return $matches[1];
    }

    public function membershipMatches(string $id, array $route): bool
    {
        $data = self::jsonObject($this->read(self::enrolmentPath('course_members', $id), 'application/json'));
        if (2 !== \count(get_object_vars($data)) || ($data->lectureID ?? null) !== $route['lecture_id']
            || !\is_array($data->members ?? null) || 1 !== \count($data->members) || !\is_object($data->members[0])) {
            return false;
        }
        $member = $data->members[0];
        if (3 !== \count(get_object_vars($member)) || ($member->personID ?? null) !== $route['person_id']
            || ($member->personIDtype ?? null) !== 'ecs_loginUID' || ($member->role ?? null) !== 1) {
            return false;
        }
        $this->verifyOwnedTransfer('course_members', $id, $route);

        return true;
    }

    public function withdrawMembership(string $id, array $route): void
    {
        if (!$this->membershipMatches($id, $route)) {
            throw new RuntimeException('Membership identity changed.');
        }
        $this->request('DELETE', self::enrolmentPath('course_members', $id), 'application/json', 200);
        if (\in_array($id, $this->sentMemberships(), true)) {
            throw new RuntimeException('ECS membership withdrawal is not confirmed.');
        }
    }

    private static function enrolmentPath(string $kind, string $id): string
    {
        if (!\in_array($kind, ['courses', 'course_members'], true) || !preg_match('~\A[1-9][0-9]{0,19}\z~D', $id)) {
            throw new InvalidArgumentException('Invalid ECS enrolment resource.');
        }

        return '/campusconnect/'.$kind.'/'.$id;
    }

    private function verifyOwnedTransfer(string $kind, string $id, array $route): void
    {
        $data = self::jsonObject($this->read(self::enrolmentPath($kind, $id).'/details', 'application/json'));
        $owner = $data->owner ?? null;
        $senders = $data->senders ?? null;
        $receivers = $data->receivers ?? null;
        if (!\is_object($owner) || true !== ($owner->itsyou ?? null) || !\is_int($owner->pid ?? null)
            || $this->assignmentScope($owner->pid) !== $route['ecs_scope'] || ($data->url ?? null) !== $kind.'/'.$id
            || !\is_array($senders) || 1 !== \count($senders) || ($senders[0]->mid ?? null) !== $route['sender_mid']
            || !\is_array($receivers) || 1 !== \count($receivers) || ($receivers[0]->mid ?? null) !== $route['receiver_mid']
            || ($receivers[0]->pid ?? null) !== $route['owner_pid'] || ($receivers[0]->cid ?? null) !== $route['community_id']
            || false !== ($receivers[0]->itsyou ?? null)) {
            throw new RuntimeException('ECS enrolment resource ownership or routing changed.');
        }
    }

    private function assertPublication(string $id, array $course, int $mid): void
    {
        $details = $this->courseLinkDetails($id);
        if (!$details['owned'] || $details['received'] || [$mid] !== $details['receiverMids'] || $course !== $this->courseLink($id)) {
            throw new RuntimeException('ECS publication could not be confirmed. Refresh sent courses before retrying.');
        }
    }

    private function assertReceiver(int $mid): void
    {
        foreach ($this->memberships() as $row) {
            if ($row['mid'] === $mid && !$row['self']) {
                return;
            }
        }

        throw new RuntimeException('Invalid ECS recipient membership.');
    }

    private function assertOwnedCourse(string $id, string $courseKey, string $courseUrl): void
    {
        $details = $this->courseLinkDetails($id);
        // ECS permits receivers to delete their receipt. Never use DELETE as a receiver.
        if (!$details['owned'] || $details['received']) {
            throw new RuntimeException('Only an owned publication can be changed.');
        }
        $course = $this->courseLink($id);
        if ($courseKey !== $course['courseID'] || $courseUrl !== $course['url']) {
            throw new RuntimeException('Publication does not belong to the selected local course.');
        }
    }

    private static function coursePath(string $id): string
    {
        if (!preg_match('~\A[1-9][0-9]{0,19}\z~D', $id)) {
            throw new InvalidArgumentException('Invalid ECS resource ID.');
        }

        return '/campusconnect/courselinks/'.$id;
    }

    /**
     * Extract an ID only; never request the Location URL or trust its origin.
     */
    public static function parseCreatedLocation(string $location): string
    {
        $parts = parse_url($location);
        if (false === $parts || (isset($parts['scheme']) && !\in_array($parts['scheme'], ['http', 'https'], true))
            || isset($parts['query']) || isset($parts['fragment'])
            || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/[\x00-\x20\x7f]/', $location) || str_contains($location, '\\')
            || !preg_match('~(?:^|/)campusconnect/courselinks/([1-9][0-9]{0,19})\z~D', $parts['path'] ?? '', $matches)
        ) {
            throw new RuntimeException('ECS creation could not be confirmed. Refresh sent courses before retrying.');
        }

        return $matches[1];
    }

    /**
     * @return array{name: string, url: string, courseID: string, description: string, status: string, lang: string}
     */
    public static function parseCourse(string $body): array
    {
        $course = self::jsonObject($body);
        $name = $course->name ?? $course->title ?? null;
        if (!\is_string($name) || '' === trim($name) || \strlen($name) > 4096
            || !\is_string($course->url ?? null) || !self::isCourseUrl($course->url)
        ) {
            throw new RuntimeException('Invalid ECS course metadata.');
        }
        $key = $course->courseID ?? '';
        if (!\is_string($key) && !\is_int($key)) {
            throw new RuntimeException('Invalid ECS course metadata.');
        }
        $result = ['name' => $name, 'url' => $course->url, 'courseID' => (string) $key];
        foreach (['description', 'status', 'lang'] as $field) {
            $value = $course->{$field} ?? ('description' === $field ? ($course->abstract ?? '') : '');
            if (!\is_string($value)) {
                throw new RuntimeException('Invalid ECS course metadata.');
            }
            $result[$field] = $value;
        }

        return $result;
    }

    private static function isCourseUrl(string $url): bool
    {
        $parts = parse_url($url);

        return \strlen($url) <= 8192 && false !== filter_var($url, FILTER_VALIDATE_URL)
            && false !== $parts && \in_array($parts['scheme'] ?? '', ['https', 'http'], true)
            && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
            && !preg_match('/[\x00-\x20\x7f]/', $url) && !str_contains($url, '\\');
    }

    private static function encodeCourse(array $course): string
    {
        try {
            $json = json_encode($course, JSON_THROW_ON_ERROR);
            $normalized = self::parseCourse($json);
            if (!str_starts_with($normalized['url'], 'https://') || '' === $normalized['courseID']) {
                throw new RuntimeException('Invalid local course metadata.');
            }
            // Keep the local canonical fields and include ECSA courselink metadata aliases.
            $json = json_encode($normalized + [
                'id' => $normalized['courseID'],
                'title' => $normalized['name'],
                'abstract' => $normalized['description'],
            ], JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid local course metadata.');
        }
        if (\strlen($json) > self::MAX_BYTES) {
            throw new RuntimeException('ECS course metadata exceeds the size limit.');
        }

        return $json;
    }

    /**
     * @return array{ownerPid: int, owned: bool, receiverMids: list<int>, received: bool}
     */
    public static function parseDetails(string $body, string $id): array
    {
        self::coursePath($id);
        $data = self::jsonObject($body);
        if (!\is_object($data->owner ?? null) || !\is_bool($data->owner->itsyou ?? null)
            || !\is_int($data->owner->pid ?? null) || $data->owner->pid <= 0
            || !\is_array($data->receivers ?? null) || !\is_string($data->url ?? null)
            || 'courselinks/'.$id !== $data->url
        ) {
            throw new RuntimeException('Invalid ECS resource details.');
        }
        $mids = [];
        $received = false;
        foreach ($data->receivers as $receiver) {
            if (!\is_object($receiver) || !\is_int($receiver->mid ?? null) || $receiver->mid <= 0
                || !\is_bool($receiver->itsyou ?? null)) {
                throw new RuntimeException('Invalid ECS resource details.');
            }
            $mids[] = $receiver->mid;
            $received = $received || $receiver->itsyou;
        }

        return ['ownerPid' => $data->owner->pid, 'owned' => $data->owner->itsyou, 'receiverMids' => array_values(array_unique($mids)), 'received' => $received];
    }

    private static function jsonObject(string $body): object
    {
        try {
            $value = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid ECS JSON response.');
        }
        if (!\is_object($value)) {
            throw new RuntimeException('Invalid ECS JSON response.');
        }

        return $value;
    }

    /**
     * @return list<array{community: string, cid: int, participant: string, mid: int, pid: int, self: bool}>
     */
    public static function parseMemberships(string $body): array
    {
        // ECS8 returns HTTP 200 with an empty body when there are no memberships.
        if ('' === $body) {
            return [];
        }

        try {
            $communities = json_decode($body, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid ECS membership response.');
        }

        if (!\is_array($communities)) {
            throw new RuntimeException('Invalid ECS membership response.');
        }

        $rows = [];
        foreach ($communities as $item) {
            if (!\is_object($item) || !\is_object($item->community ?? null)
                || !\is_array($item->participants ?? null)
                || !\is_string($item->community->name ?? null)
                || !\is_int($item->community->cid ?? null) || $item->community->cid <= 0
            ) {
                throw new RuntimeException('Invalid ECS membership response.');
            }

            foreach ($item->participants as $participant) {
                if (!\is_object($participant)
                    || !\is_string($participant->name ?? null)
                    || !\is_int($participant->mid ?? null) || $participant->mid <= 0
                    || !\is_int($participant->pid ?? null) || $participant->pid <= 0
                    || !\is_bool($participant->itsyou ?? null)
                ) {
                    throw new RuntimeException('Invalid ECS membership response.');
                }

                $rows[] = [
                    'community' => $item->community->name,
                    'cid' => $item->community->cid,
                    'participant' => $participant->name,
                    'mid' => $participant->mid,
                    'pid' => $participant->pid,
                    'self' => $participant->itsyou,
                ];
            }
        }

        return $rows;
    }

    /**
     * @return list<string>
     */
    public static function parseCourseLinks(string $body): array
    {
        $ids = [];
        foreach (preg_split('/\r\n|\n|\r/', $body) ?: [] as $line) {
            $line = trim($line);
            if ('' === $line || str_starts_with($line, '#')) {
                continue;
            }

            // ECS supplies relative references. Never resolve or request these URLs.
            if (!preg_match('~\A/?(?:campusconnect/)?courselinks/([1-9][0-9]{0,19})\z~D', $line, $matches)) {
                throw new RuntimeException('Invalid ECS course link list.');
            }

            $ids[] = $matches[1];
        }

        return array_values(array_unique($ids));
    }

    public function issueLaunchTicket(array $claims, #[SensitiveParameter] string $proof, string $destination): string
    {
        $payload = LaunchTicket::payload($claims, $proof, $destination);
        $response = $this->request('POST', '/sys/auths', 'application/json', 201, json_encode($payload, JSON_THROW_ON_ERROR), $claims['receiver_mid']);

        try {
            $ticket = json_decode($response['body'], true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Invalid ECS launch response.');
        }
        if ('application/json' !== strtolower(trim(explode(';', $response['headers']['content-type'][0] ?? '')[0])) || !\is_array($ticket) || !\is_string($ticket['hash'] ?? null)) {
            throw new RuntimeException('Invalid ECS launch response.');
        }
        LaunchTicket::validate($ticket, $claims, $proof, $ticket['hash'], time(), $destination);

        return $ticket['hash'];
    }

    private function read(string $path, string $mediaType): string
    {
        return $this->request('GET', $path, $mediaType, 200)['body'];
    }

    private function request(string $method, string $path, string $mediaType, int $expectedStatus, ?string $payload = null, ?int $mid = null): array
    {
        $response = null;
        $requestHeaders = ['Accept' => $mediaType];
        $options = [];
        if (null !== $payload) {
            $requestHeaders['Content-Type'] = 'application/json';
            $options['body'] = $payload;
        }
        if (null !== $mid) {
            $requestHeaders['X-EcsReceiverMemberships'] = (string) $mid;
        }

        try {
            $response = $this->client->request($method, $this->baseUrl.$path, $options + [
                'auth_basic' => [$this->username, $this->password],
                'headers' => $requestHeaders,
                'max_redirects' => 0,
                'verify_peer' => true,
                'verify_host' => true,
                'timeout' => 5,
                'max_duration' => 10,
                'buffer' => false,
            ]);
            $status = $response->getStatusCode();
            if ($expectedStatus !== $status) {
                throw new RuntimeException('ECS returned an unsuccessful HTTP status.');
            }

            $headers = $response->getHeaders(false);
            $contentType = strtolower(trim(explode(';', $headers['content-type'][0] ?? '')[0]));
            $body = '';
            foreach ($this->client->stream($response) as $chunk) {
                if ($chunk->isTimeout()) {
                    throw new RuntimeException('ECS request timed out.');
                }

                $body .= $chunk->getContent();
                if (\strlen($body) > self::MAX_BYTES) {
                    throw new RuntimeException('ECS response exceeds the size limit.');
                }
            }

            // An empty course link list is valid even if the server omits Content-Type.
            if ('GET' === $method && $mediaType !== $contentType && !('text/uri-list' === $mediaType && '' === $body && '' === $contentType)) {
                throw new RuntimeException('Unexpected ECS response format.');
            }

            return ['body' => $body, 'headers' => $headers];
        } catch (ExceptionInterface) {
            // Transport exceptions can contain credentials or internal connection information.
            throw new RuntimeException('ECS request failed.');
        } finally {
            $response?->cancel();
        }
    }
}
