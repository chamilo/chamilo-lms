<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

namespace Chamilo\CoreBundle\Helpers;

use Chamilo\CoreBundle\Exception\NotAllowedException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Ldap\Entry;
use Symfony\Component\Ldap\Exception\InvalidCredentialsException;
use Symfony\Component\Ldap\Ldap;
use Symfony\Component\Ldap\Security\LdapUser;

use const LDAP_ESCAPE_DN;
use const LDAP_ESCAPE_FILTER;

readonly class LdapAuthenticatorHelper
{
    protected array $ldapConfig;

    public function __construct(
        private RequestStack $requestStack,
        private Ldap $ldap,
        AuthenticationConfigHelper $authConfigHelper,
        private NameConventionHelper $nameConventionHelper,
    ) {
        $this->ldapConfig = $authConfigHelper->getLdapConfig();
    }

    /**
     * Build the base LDAP filter combining objectClass with the optional config filter.
     * Mirrors the logic in LdapSyncUsersCommand so listing and sync always target the same set.
     *
     * Examples with filter = "memberOf=CN=chamilo-users,DC=domain,DC=name":
     *   → (&(objectClass=person)(memberOf=CN=chamilo-users,DC=domain,DC=name))
     *
     * With a compound filter = "|(memberOf=CN=g1,...)(memberOf=CN=g2,...)":
     *   → (&(objectClass=person)(|(memberOf=CN=g1,...)(memberOf=CN=g2,...)))
     */
    private function buildBaseFilter(): string
    {
        $objectClassFilter = "(objectClass={$this->ldapConfig['object_class']})";
        $configFilter = $this->ldapConfig['filter'] ?? '';

        if (!empty($configFilter)) {
            return '(&'.$objectClassFilter.'('.$configFilter.'))';
        }

        return $objectClassFilter;
    }

    private function bindOrFail(): void
    {
        try {
            $this->ldap->bind($this->ldapConfig['search_dn'], $this->ldapConfig['search_password']);
        } catch (InvalidCredentialsException) {
            throw new NotAllowedException();
        }
    }

    /**
     * @return array<int, Entry>
     */
    private function queryAllUsers(): array
    {
        $this->bindOrFail();

        $request = $this->requestStack->getCurrentRequest();
        $dataCorrespondence = $this->ldapConfig['data_correspondence'];

        $keywordFirstname = trim($request->query->get('keyword_firstname', ''));
        $keywordLastname = trim($request->query->get('keyword_lastname', ''));
        $keywordUsername = trim($request->query->get('keyword_username', ''));
        $keywordType = trim($request->query->get('keyword_type', ''));

        $ldapQuery = [$this->buildBaseFilter()];

        if ($keywordUsername) {
            $ldapQuery[] = '(uid='.ldap_escape($keywordUsername, '', LDAP_ESCAPE_FILTER).')';
        }

        if ($keywordLastname) {
            $ldapQuery[] = '('.$dataCorrespondence['lastname'].'='.ldap_escape($keywordLastname, '', LDAP_ESCAPE_FILTER).'*)';
        }

        if ($keywordFirstname) {
            $ldapQuery[] = '('.$dataCorrespondence['firstname'].'='.ldap_escape($keywordFirstname, '', LDAP_ESCAPE_FILTER).'*)';
        }

        if ($keywordType && 'all' !== $keywordType) {
            $ldapQuery[] = '(employeeType='.ldap_escape($keywordType, '', LDAP_ESCAPE_FILTER).')';
        }

        $query = \count($ldapQuery) > 1 ? '(&'.implode('', $ldapQuery).')' : $ldapQuery[0];

        return $this->ldap
            ->query($this->ldapConfig['base_dn'], $query)
            ->execute()
            ->toArray()
        ;
    }

    /**
     * @return array<int, Entry>
     */
    private function queryByOu(string $ou, array $options = []): array
    {
        $this->bindOrFail();

        return $this->ldap
            ->query(
                'ou='.ldap_escape($ou, '', LDAP_ESCAPE_DN).','.$this->ldapConfig['base_dn'],
                $this->buildBaseFilter(),
                $options
            )
            ->execute()
            ->toArray()
        ;
    }

    /**
     * @param array{username: string, firstname: string, lastname: string, type: string} $filters
     *
     * @return list<array{username: string, firstname: string, lastname: string, email: string, entry: Entry}>
     */
    public function searchAdministrativeUsers(array $filters): array
    {
        $config = $this->ldapConfig;
        $attributes = self::administrativeAttributes($config);
        $query = [$this->buildBaseFilter()];
        if ('' !== $filters['username']) {
            $query[] = '('.$config['uid_key'].'='.ldap_escape($filters['username'], '', LDAP_ESCAPE_FILTER).')';
        }
        foreach (['firstname', 'lastname'] as $key) {
            if ('' === $filters[$key]) {
                continue;
            }
            $attribute = $config['data_correspondence'][$key] ?? null;
            if (!$attribute) {
                return [];
            }
            if (str_starts_with($attribute, '=')) {
                if (!str_starts_with(mb_strtolower(substr($attribute, 1)), mb_strtolower($filters[$key]))) {
                    return [];
                }

                continue;
            }
            $query[] = '('.$attribute.'='.ldap_escape($filters[$key], '', LDAP_ESCAPE_FILTER).'*)';
        }
        if ('all' !== $filters['type']) {
            $query[] = '(employeeType='.ldap_escape($filters['type'], '', LDAP_ESCAPE_FILTER).')';
        }
        $filter = \count($query) > 1 ? '(&'.implode('', $query).')' : $query[0];
        $this->bindOrFail();
        $entries = $this->ldap->query($config['base_dn'], $filter, ['filter' => $attributes])->execute()->toArray();

        return self::administrativeUsersFromEntries($entries, $config);
    }

    /**
     * Only request mapped profile attributes, never directory credentials.
     *
     * @return list<string>
     */
    public static function administrativeAttributes(array $config): array
    {
        $attributes = [$config['uid_key']];
        foreach ($config['data_correspondence'] as $attribute) {
            if (\is_string($attribute) && '' !== $attribute && !str_starts_with($attribute, '=')) {
                $attributes[] = $attribute;
            }
        }
        $forbidden = array_map('strtolower', array_filter([
            'userPassword', 'unicodePwd', 'authPassword', 'sambaNTPassword', 'sambaLMPassword',
            'supplementalCredentials', 'krbPrincipalKey', 'msDS-ManagedPassword', $config['password_attribute'] ?? null,
        ]));
        foreach ($attributes as $attribute) {
            if (!\is_string($attribute) || \in_array(strtolower($attribute), $forbidden, true) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.\-]*$/D', $attribute)) {
                throw new InvalidArgumentException('Invalid LDAP attribute mapping.');
            }
        }

        return array_values(array_unique($attributes));
    }

    /**
     * @param Entry[] $entries
     *
     * @return list<array{username: string, firstname: string, lastname: string, email: string, entry: Entry}>
     */
    public static function administrativeUsersFromEntries(array $entries, array $config): array
    {
        if (\count($entries) > 1000) {
            throw new InvalidArgumentException('Too many LDAP users. Refine your search.');
        }
        $mapping = $config['data_correspondence'];
        $rows = [];
        $seen = [];
        foreach ($entries as $entry) {
            $identifiers = $entry->getAttribute($config['uid_key']) ?? [];
            if (1 !== \count($identifiers) || !\is_string($identifiers[0]) || !preg_match('/^[^\x00-\x1F\x7F]{1,255}$/uD', $identifiers[0]) || trim($identifiers[0]) !== $identifiers[0]) {
                throw new InvalidArgumentException('Invalid LDAP user identifier.');
            }
            $username = $identifiers[0];
            $key = mb_strtolower($username);
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Duplicate LDAP user identifier.');
            }
            $seen[$key] = true;
            $field = static function (string $name) use ($entry, $mapping): string {
                $attribute = $mapping[$name] ?? null;
                if (!$attribute) {
                    return '';
                }

                return str_starts_with($attribute, '=') ? substr($attribute, 1) : ($entry->getAttribute($attribute)[0] ?? '');
            };
            $rows[] = [
                'username' => $username,
                'firstname' => $field('firstname'),
                'lastname' => $field('lastname'),
                'email' => $field('email'),
                'entry' => $entry,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['lastname'], $b['lastname']) ?: strcasecmp($a['firstname'], $b['firstname']) ?: strcmp($a['username'], $b['username']));

        return $rows;
    }

    public function countUsers(array $params): int
    {
        return \count($this->queryAllUsers());
    }

    public function getAllUsers(int $from, int $numberOfItems, int $column, string $direction, array $params): array
    {
        $isWesternNameOrder = $this->nameConventionHelper->isFirstNameFirst();
        $ldapUsers = $this->queryAllUsers();
        $userIdentifier = $this->ldapConfig['uid_key'];
        $dataCorrespondence = $this->ldapConfig['data_correspondence'];

        $users = [];

        foreach ($ldapUsers as $ldapUser) {
            $user = [];

            $uid = $this->getAttr($ldapUser, $userIdentifier);
            $user[] = $uid;
            $user[] = $uid;

            if ($isWesternNameOrder) {
                $user[] = $this->getAttr($ldapUser, $dataCorrespondence['firstname'] ?? null);
                $user[] = $this->getAttr($ldapUser, $dataCorrespondence['lastname'] ?? null);
            } else {
                $user[] = $this->getAttr($ldapUser, $dataCorrespondence['lastname'] ?? null);
                $user[] = $this->getAttr($ldapUser, $dataCorrespondence['firstname'] ?? null);
            }

            $user[] = $this->getAttr($ldapUser, $dataCorrespondence['email'] ?? null);
            $user[] = $uid;

            $users[] = $user;
        }

        return $users;
    }

    /**
     * Find a single LDAP user by their identifier (uid) and return a LdapUser ready for createUser().
     * Uses the same explicit bind + search pattern as queryAllUsers() so it works reliably.
     * The config filter (objectClass + optional filter) is applied so only allowed users can be imported.
     */
    public function findLdapUserByIdentifier(string $identifier): ?LdapUser
    {
        $this->bindOrFail();

        $uidKey = $this->ldapConfig['uid_key'];
        $escaped = ldap_escape($identifier, '', LDAP_ESCAPE_FILTER);
        $uidFilter = '('.$uidKey.'='.$escaped.')';
        $filter = '(&'.$this->buildBaseFilter().$uidFilter.')';

        $entries = $this->ldap
            ->query($this->ldapConfig['base_dn'], $filter)
            ->execute()
            ->toArray()
        ;

        if (0 === \count($entries)) {
            return null;
        }

        $entry = $entries[0];
        $dataCorrespondence = array_filter($this->ldapConfig['data_correspondence']);

        $extraFields = [];
        foreach ($dataCorrespondence as $ldapAttr) {
            $values = $entry->getAttribute((string) $ldapAttr);
            if (null !== $values) {
                $extraFields[(string) $ldapAttr] = $values;
            }
        }

        return new LdapUser($entry, $identifier, null, ['ROLE_STUDENT'], $extraFields);
    }

    public function getUsersByOu(string $ou): array
    {
        $ldapUsers = $this->queryByOu($ou);
        $userIdentifier = $this->ldapConfig['uid_key'];
        $passwordAttribute = $this->ldapConfig['password_attribute'];
        $dataCorrespondence = $this->ldapConfig['data_correspondence'];

        $users = [];

        foreach ($ldapUsers as $ldapUser) {
            $users[] = [
                'username' => $this->getAttr($ldapUser, $userIdentifier),
                'firstname' => $this->getAttr($ldapUser, $dataCorrespondence['firstname'] ?? null),
                'lastname' => $this->getAttr($ldapUser, $dataCorrespondence['lastname'] ?? null),
                'email' => $this->getAttr($ldapUser, $dataCorrespondence['email'] ?? null),
                'password' => $this->getAttr($ldapUser, $passwordAttribute),
            ];
        }

        return $users;
    }

    /**
     * Active learner entries for administrative course import. Never request password attributes.
     *
     * @return list<array{username: string, firstname: string, lastname: string, email: string, entry: Entry}>
     */
    public function getAdministrativeLearnersByOu(string $ou): array
    {
        $config = $this->ldapConfig;
        $entries = $this->queryByOu($ou, ['filter' => self::administrativeAttributes($config)]);

        return self::sessionLearnersFromEntries($entries, $config);
    }

    /**
     * Directory entries for the session import only. Never request password attributes.
     * The Entry objects are server-side only and must not be serialized to the client.
     */
    public function getSessionLearnersByOu(string $ou): array
    {
        $config = $this->ldapConfig;
        $attributes = [$config['uid_key']];
        foreach ($config['data_correspondence'] as $value) {
            if (\is_string($value) && '' !== $value && !str_starts_with($value, '=')) {
                $attributes[] = $value;
            }
        }
        $forbidden = array_map('strtolower', array_filter(['userPassword', 'unicodePwd', 'authPassword', 'sambaNTPassword', 'sambaLMPassword', $config['password_attribute']]));
        foreach ($attributes as $attribute) {
            if (\in_array(strtolower($attribute), $forbidden, true) || !preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.\-]*$/D', $attribute)) {
                throw new InvalidArgumentException('Invalid LDAP attribute mapping.');
            }
        }
        $entries = $this->queryByOu($ou, ['filter' => array_values(array_unique($attributes))]);

        return self::sessionLearnersFromEntries($entries, $config);
    }

    /**
     * @internal used by administrative LDAP imports; kept separate from authentication
     *
     * @param Entry[] $entries
     *
     * @return list<array{username: string, firstname: string, lastname: string, email: string, entry: Entry}>
     */
    public static function sessionLearnersFromEntries(array $entries, array $config): array
    {
        if (\count($entries) > 1000) {
            throw new InvalidArgumentException('Too many LDAP users. Select a smaller organizational unit.');
        }
        $mapping = $config['data_correspondence'];
        $learners = [];
        $seen = [];
        foreach ($entries as $entry) {
            $identifiers = $entry->getAttribute($config['uid_key']) ?? [];
            if (1 !== \count($identifiers) || !\is_string($identifiers[0]) || !preg_match('/^[^\x00-\x1F\x7F]{1,255}$/uD', $identifiers[0]) || trim($identifiers[0]) !== $identifiers[0]) {
                throw new InvalidArgumentException('Invalid LDAP user identifier.');
            }
            $username = $identifiers[0];
            $key = mb_strtolower($username);
            if (isset($seen[$key])) {
                throw new InvalidArgumentException('Duplicate LDAP user identifier.');
            }
            $seen[$key] = true;
            $field = static function (string $name, string $default = '') use ($entry, $mapping): string {
                $attribute = $mapping[$name] ?? null;
                if (!$attribute) {
                    return $default;
                }

                return str_starts_with($attribute, '=') ? substr($attribute, 1) : ($entry->getAttribute($attribute) ?? [''])[0];
            };
            if ('ROLE_STUDENT' !== strtoupper($field('role', 'ROLE_STUDENT')) || 1 !== (int) $field('active', '1')) {
                continue;
            }
            $learners[] = [
                'username' => $username,
                'firstname' => $field('firstname'),
                'lastname' => $field('lastname'),
                'email' => $field('email'),
                'entry' => $entry,
            ];
        }
        usort($learners, static fn (array $a, array $b): int => strcasecmp($a['lastname'], $b['lastname']) ?: strcasecmp($a['firstname'], $b['firstname']) ?: strcmp($a['username'], $b['username']));

        return $learners;
    }

    /**
     * Safely reads the first value of an LDAP entry attribute.
     * Returns an empty string when the attribute name is null/empty or the entry doesn't carry it.
     */
    private function getAttr(Entry $entry, ?string $attrName): string
    {
        if (null === $attrName || '' === $attrName) {
            return '';
        }

        return ($entry->getAttribute($attrName) ?? [''])[0];
    }
}
