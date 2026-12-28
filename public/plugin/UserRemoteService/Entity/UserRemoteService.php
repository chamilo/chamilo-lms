<?php
/* For licensing terms, see /license.txt */

namespace Chamilo\PluginBundle\UserRemoteService;

use Doctrine\ORM\Mapping as ORM;
use Exception;

/**
 * UserRemoteService.
 *
 * @ORM\Table(name="plugin_user_remote_service")
 * @ORM\Entity
 */
class UserRemoteService
{
    /**
     * How long a signed user URL stays valid for, in seconds, once issued.
     */
    private const TOKEN_TTL_SECONDS = 300;

    /**
     * @var int
     *
     * @ORM\Column(name="id", type="integer")
     * @ORM\Id
     * @ORM\GeneratedValue
     */
    protected $id;

    /**
     * @var string
     *
     * @ORM\Column(name="title", type="string", length=255, nullable=false)
     */
    protected $title;

    /**
     * @var string
     *
     * @ORM\Column(name="url", type="string", length=255, nullable=false)
     */
    protected $url;

    /**
     * @return int
     */
    public function getId()
    {
        return $this->id;
    }

    /**
     * @param int $id
     *
     * @return $this
     */
    public function setId($id)
    {
        $this->id = $id;

        return $this;
    }

    /**
     * @return string
     */
    public function getTitle()
    {
        return $this->title;
    }

    /**
     * @param string $title
     *
     * @return UserRemoteService
     */
    public function setTitle($title)
    {
        $this->title = $title;

        return $this;
    }

    /**
     * @return string
     */
    public function getURL()
    {
        return $this->url;
    }

    /**
     * @param string $url
     *
     * @return UserRemoteService
     */
    public function setURL($url)
    {
        $this->url = $url;

        return $this;
    }

    /**
     * @return string
     */
    public function getAccessURL($pluginName)
    {
        $accessUrl = api_get_path(WEB_PLUGIN_PATH).$pluginName."/redirect.php?serviceId=".$this->getId();

        return $accessUrl;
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
     * HMAC over uid+username+this service's own id+expiry, signed with the shared salt.
     *
     * Unlike a bare password_hash($salt.$userId) (the previous scheme), this is both
     * AUDIENCE-BOUND - a hash issued for one service cannot be replayed against a different one
     * configured with the same salt, since the service id is part of what is signed - and
     * TIME-LIMITED - a captured hash stops validating after TOKEN_TTL_SECONDS, instead of
     * remaining valid forever. username is part of the signed payload too, so it cannot be
     * swapped independently of the hash the way it previously could (e.g. in iframe.php's URL).
     *
     * @throws Exception
     */
    private function signedHash(string $salt, int $userId, string $username, int $expiresAt): string
    {
        if ('' === $salt) {
            throw new Exception('Hash generation failed');
        }

        $serviceId = $this->getId() ?? 0;
        $payload = $userId.'|'.$username.'|'.$serviceId.'|'.$expiresAt;

        return hash_hmac('sha256', $payload, $salt);
    }
}
