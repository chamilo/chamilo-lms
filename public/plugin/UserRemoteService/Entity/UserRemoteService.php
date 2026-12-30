<?php
/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\PluginBundle\UserRemoteService;

use Doctrine\ORM\Mapping as ORM;
use Exception;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

#[ORM\Table(name: 'plugin_user_remote_service')]
#[ORM\Entity]
class UserRemoteService
{
    /**
     * How long a signed user URL stays valid for, in seconds, once issued.
     */
    private const TOKEN_TTL_SECONDS = 300;

    #[ORM\Column(name: 'id', type: 'integer')]
    #[ORM\Id]
    #[ORM\GeneratedValue]
    protected ?int $id = null;

    #[ORM\Column(name: 'title', type: 'text', nullable: false)]
    protected string $title = '';

    #[ORM\Column(name: 'url', type: 'text', nullable: false)]
    protected string $url = '';

    /**
     * JSON list of the role codes allowed to see the service (e.g. ["ROLE_TEACHER"]); null for every user.
     */
    #[ORM\Column(name: 'roles', type: 'text', nullable: true)]
    protected ?string $roles = null;

    /**
     * MDI class shown before the title in the sidebar menu (e.g. "mdi-web"); null for the default one.
     */
    #[ORM\Column(name: 'icon', type: 'string', length: 100, nullable: true)]
    protected ?string $icon = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function setId(int $id): self
    {
        $this->id = $id;

        return $this;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function getURL(): string
    {
        return $this->url;
    }

    public function setURL(string $url): self
    {
        $this->url = $url;

        return $this;
    }

    /**
     * @return list<string> the allowed role codes, empty for every user
     */
    public function getRoles(): array
    {
        $roles = null === $this->roles ? [] : json_decode($this->roles, true);

        return \is_array($roles) ? array_values(array_filter($roles, 'is_string')) : [];
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): self
    {
        $roles = array_values(array_unique($roles));
        $this->roles = [] === $roles ? null : json_encode($roles);

        return $this;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function setIcon(?string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function getAccessURL(string $pluginName): string
    {
        return api_get_path(WEB_PLUGIN_PATH).$pluginName.'/redirect.php?serviceId='.(int) $this->getId();
    }

    /**
     * Returns a user-specific URL with username, uid, expires and hash parameters.
     *
     * @throws Exception
     */
    public function getCustomUserURL(string $username, int $userId, string $salt): string
    {
        $expiresAt = time() + self::TOKEN_TTL_SECONDS;
        $hash = $this->signedHash($salt, $userId, $username, $expiresAt);

        return sprintf(
            '%s%s%s',
            $this->url,
            false === strpos($this->url, '?') ? '?' : '&',
            http_build_query(
                [
                    'username' => $username,
                    'uid' => $userId,
                    'expires' => $expiresAt,
                    'hash' => $hash,
                ]
            )
        );
    }

    /**
     * Returns a user-specific URL with uid, username, expires and hash parameters.
     *
     * @throws Exception
     */
    public function getCustomUserRedirectURL(int $userId, string $username, string $salt): string
    {
        $expiresAt = time() + self::TOKEN_TTL_SECONDS;
        $hash = $this->signedHash($salt, $userId, $username, $expiresAt);

        return sprintf(
            '%s%s%s',
            $this->url,
            false === strpos($this->url, '?') ? '?' : '&',
            http_build_query(
                [
                    'uid' => $userId,
                    'username' => $username,
                    'expires' => $expiresAt,
                    'hash' => $hash,
                ]
            )
        );
    }

    /**
     * The key a remote service must use to verify its own signed user URLs: derived from the
     * platform-wide salt and this service's own id, never the salt itself.
     *
     * Every service sharing the one configured salt directly (the previous scheme) meant a single
     * malicious service could forge a signature valid for every OTHER configured service too - the
     * salt is the one secret Chamilo itself must keep, so a service is only ever given this derived
     * key, which only verifies THIS service's own hashes.
     *
     * @throws Exception when the salt is not configured - an empty salt would derive a fixed,
     *                   guessable key, which is unsafe to display or sign with
     */
    public function getVerificationKey(string $salt): string
    {
        if ('' === $salt) {
            throw new Exception('Hash generation failed');
        }

        return hash_hmac('sha256', 'user-remote-service|'.($this->getId() ?? 0), $salt);
    }

    /**
     * HMAC over a JSON-encoded [uid, username, serviceId, expiry] tuple, signed with this
     * service's own derived verification key (never the shared salt directly - see
     * getVerificationKey()).
     *
     * Unlike a bare password_hash($salt.$userId) (the previous scheme), this is
     * AUDIENCE-BOUND (a hash issued for one service cannot be verified, let alone forged, with a
     * different service's key) and TIME-LIMITED (a captured hash stops validating after
     * TOKEN_TTL_SECONDS). username is part of the signed payload too, so it cannot be swapped
     * independently of the hash the way it previously could (e.g. in iframe.php's URL).
     *
     * The payload is JSON-encoded, not naively delimiter-joined ("$a|$b|$c"): a plain join is
     * ambiguous whenever a field value could itself contain the delimiter (here, username), which
     * would let two different field combinations produce the identical signed string. JSON's own
     * string quoting/escaping makes each field's boundary unambiguous.
     *
     * @throws Exception
     */
    private function signedHash(string $salt, int $userId, string $username, int $expiresAt): string
    {
        if ('' === $salt) {
            throw new Exception('Hash generation failed');
        }

        $serviceId = $this->getId() ?? 0;
        $payload = (string) json_encode([$userId, $username, $serviceId, $expiresAt], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', $payload, $this->getVerificationKey($salt));
    }
}
