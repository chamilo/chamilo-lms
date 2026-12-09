<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\AccessUrlRelUser;
use Chamilo\CoreBundle\Entity\ExtraField as EntityExtraField;
use Chamilo\CoreBundle\Entity\ExtraFieldOptions;
use Chamilo\CoreBundle\Entity\ExtraFieldValues as EntityExtraFieldValues;
use Chamilo\CoreBundle\Entity\GradebookCategory;
use Chamilo\CoreBundle\Entity\AccessUrlRelCourse;
use Chamilo\CoreBundle\Entity\AccessUrlRelSession;
use Chamilo\CoreBundle\Entity\CourseRelUser;
use Chamilo\CoreBundle\Entity\GradebookCertificate;
use Chamilo\CoreBundle\Entity\Session as SessionEntity;
use Chamilo\CoreBundle\Entity\SessionRelCourse;
use Chamilo\CoreBundle\Entity\SessionRelCourseRelUser;
use Chamilo\CoreBundle\Entity\SessionRelUser;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\Tag;
use Chamilo\CoreBundle\Entity\TrackEOnline;
use Chamilo\CoreBundle\Entity\UserApiKey;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Security\TemporaryPasswordPolicy;
use Chamilo\CoreBundle\Entity\UserCareer;
use Chamilo\CoreBundle\Entity\UserRelTag;
use Chamilo\CoreBundle\Entity\UserRelUser;
use Chamilo\CoreBundle\Event\AbstractEvent;
use Chamilo\CoreBundle\Event\Events;
use Chamilo\CoreBundle\Event\UserCreatedEvent;
use Chamilo\CoreBundle\Event\UserDeletedEvent;
use Chamilo\CoreBundle\Event\UserUpdatedEvent;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Repository\LanguageRepository;
use Chamilo\CoreBundle\Repository\Node\UserRepository;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilter;
use Chamilo\CoreBundle\Helpers\ExtraFieldFilterApplier;
use Chamilo\CoreBundle\Helpers\NameConventionHelper;
use ChamiloSession as Session;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Types\Type;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * This library provides functions for user management.
 * Include/require it in your code to use its functionality.
 *
 * @author Julio Montoya <gugli100@gmail.com> Social network groups added 2009/12
 */
class UserManager
{
    // These constants are deprecated use the constants located in ExtraField
    public const USER_FIELD_TYPE_TEXT = 1;
    public const USER_FIELD_TYPE_TEXTAREA = 2;
    public const USER_FIELD_TYPE_RADIO = 3;
    public const USER_FIELD_TYPE_SELECT = 4;
    public const USER_FIELD_TYPE_SELECT_MULTIPLE = 5;
    public const USER_FIELD_TYPE_DATE = 6;
    public const USER_FIELD_TYPE_DATETIME = 7;
    public const USER_FIELD_TYPE_DOUBLE_SELECT = 8;
    public const USER_FIELD_TYPE_DIVIDER = 9;
    public const USER_FIELD_TYPE_TAG = 10;
    public const USER_FIELD_TYPE_TIMEZONE = 11;
    public const USER_FIELD_TYPE_SOCIAL_PROFILE = 12;
    public const USER_FIELD_TYPE_FILE = 13;
    public const USER_FIELD_TYPE_MOBILE_PHONE_NUMBER = 14;

    public function __construct()
    {
    }

    /**
     * Every column of the user table, as [column name => DQL property]: the allowlist for the free-form
     * column names legacy callers pass in (conditions, order by).
     *
     * @return array<string, string>
     */
    private static function userColumnProperties(): array
    {
        static $columns = null;
        if (null !== $columns) {
            return $columns;
        }
        $metadata = Container::getEntityManager()->getClassMetadata(User::class);
        $columns = [];
        foreach ($metadata->getFieldNames() as $field) {
            $columns[$metadata->getColumnName($field)] = $field;
        }

        return $columns;
    }

    /**
     * DQL property of a user column given as "column" or "user.column"; null when it is no user column.
     */
    private static function userColumnProperty(string $field): ?string
    {
        $field = trim($field);
        if (str_starts_with($field, 'user.')) {
            $field = substr($field, 5);
        }

        return self::userColumnProperties()[$field] ?? null;
    }

    /**
     * Every column of an entity's table, aliased to the column names the legacy callers read (SELECT alias.*).
     * Scalar fields are selected by property, owning to-one associations through IDENTITY().
     */
    private static function entityRowsQueryBuilder(string $class, string $alias): QueryBuilder
    {
        $metadata = Container::getEntityManager()->getClassMetadata($class);
        $select = [];
        foreach ($metadata->getFieldNames() as $field) {
            $select[] = $alias.'.'.$field.' AS '.$metadata->getColumnName($field);
        }
        foreach ($metadata->getAssociationMappings() as $name => $association) {
            if ($metadata->isAssociationInverseSide($name) || !$metadata->isSingleValuedAssociation($name)) {
                continue;
            }
            $select[] = 'IDENTITY('.$alias.'.'.$name.') AS '.$association->joinColumns[0]->name;
        }

        return Container::getEntityManager()->createQueryBuilder()
            ->select(...$select)
            ->from($class, $alias)
        ;
    }

    /**
     * The raw table row used to come back with the database representation of every value: bring the hydrated
     * values of an entityRowsQueryBuilder() row back to that shape.
     */
    private static function toLegacyEntityRow(string $class, array $row): array
    {
        $em = Container::getEntityManager();
        $metadata = $em->getClassMetadata($class);
        $platform = $em->getConnection()->getDatabasePlatform();
        foreach ($metadata->getFieldNames() as $field) {
            $column = $metadata->getColumnName($field);
            if (isset($row[$column])) {
                $row[$column] = Type::getType($metadata->getTypeOfField($field))
                    ->convertToDatabaseValue($row[$column], $platform);
            }
        }
        foreach ($metadata->getAssociationMappings() as $name => $association) {
            if ($metadata->isAssociationInverseSide($name) || !$metadata->isSingleValuedAssociation($name)) {
                continue;
            }
            $column = $association->joinColumns[0]->name;
            if (isset($row[$column])) {
                $row[$column] = (int) $row[$column];
            }
        }

        return $row;
    }

    /**
     * The user table row (all columns by default), aliased to the column names the legacy callers read
     * (SELECT user.*, plus user_id when $withUserId).
     *
     * @param string[]|null $columns Column names to select; null selects every column
     */
    private static function userRowsQueryBuilder(?array $columns = null, bool $withUserId = false): QueryBuilder
    {
        $select = [];
        foreach (self::userColumnProperties() as $column => $field) {
            if (null === $columns) {
                $select[] = 'user.'.$field.' AS '.$column;
            }
        }
        foreach ($columns ?? [] as $column) {
            $select[] = 'user.'.self::userColumnProperties()[$column].' AS '.$column;
        }
        if (null === $columns) {
            $select[] = 'IDENTITY(user.resourceNode) AS resource_node_id';
        }
        if ($withUserId) {
            $select[] = 'user.id AS user_id';
        }

        return Container::getEntityManager()->createQueryBuilder()
            ->select(...$select)
            ->from(User::class, 'user')
        ;
    }

    /**
     * Sort entries ("[user.]column [ASC|DESC]", possibly several separated by commas) as DQL ORDER BY.
     * Anything that is not a user column is rejected ($strict) or dropped.
     */
    private static function applyUserOrderBy(QueryBuilder $qb, array $items, bool $strict = true): void
    {
        foreach ($items as $item) {
            foreach (explode(',', (string) $item) as $piece) {
                if (1 !== preg_match('/^\s*(?:user\.)?([A-Za-z_][A-Za-z0-9_]*)(?:\s+(ASC|DESC))?\s*$/i', $piece, $matches)
                    || null === ($property = self::userColumnProperty($matches[1]))
                ) {
                    if ($strict) {
                        throw new InvalidArgumentException('Invalid sort entry: '.$piece);
                    }

                    continue;
                }
                $qb->addOrderBy('user.'.$property, strtoupper($matches[2] ?? 'ASC'));
            }
        }
    }

    /**
     * Equality conditions [column => value] on the user table, the value compared as a string like the
     * quoted SQL literal used to be.
     */
    private static function applyUserConditions(QueryBuilder $qb, array $conditions): void
    {
        $i = 0;
        foreach ($conditions as $field => $value) {
            if (null === ($property = self::userColumnProperty((string) $field))) {
                throw new InvalidArgumentException('Unknown user column: '.$field);
            }
            $qb->andWhere('user.'.$property.' = :condition'.$i)->setParameter('condition'.$i, (string) $value);
            ++$i;
        }
    }

    /**
     * The raw table row used to come back with the database representation of every value (integers as
     * integers, dates and JSON as strings): bring the hydrated values back to that shape.
     */
    private static function toLegacyUserRow(array $row): array
    {
        $metadata = Container::getEntityManager()->getClassMetadata(User::class);
        $platform = Container::getEntityManager()->getConnection()->getDatabasePlatform();
        foreach (self::userColumnProperties() as $column => $field) {
            if (!isset($row[$column])) {
                continue;
            }
            $value = Type::getType($metadata->getTypeOfField($field))->convertToDatabaseValue($row[$column], $platform);
            $row[$column] = $value;
        }
        if (isset($row['resource_node_id'])) {
            $row['resource_node_id'] = (int) $row['resource_node_id'];
        }

        return $row;
    }

    /**
     * Rows as Database::fetch_array() used to return them: every value under its column name and under its
     * position.
     */
    private static function withNumericKeys(array $row): array
    {
        foreach ($row as $value) {
            $row[] = $value;
        }

        return $row;
    }

    /**
     * Insert one row (DBAL query builder, bound parameters) and return the id the database generated for it.
     *
     * @param array<string, mixed> $values column => value
     */
    private static function insertRow(string $table, array $values): int
    {
        $connection = Container::getEntityManager()->getConnection();
        $qb = $connection->createQueryBuilder()->insert($table);
        foreach ($values as $column => $value) {
            $qb->setValue($column, ':'.$column)->setParameter($column, $value);
        }
        $qb->executeStatement();

        return (int) $connection->lastInsertId();
    }

    /**
     * Restrict a user query to the users of one access URL (INNER JOIN access_url_rel_user).
     */
    private static function restrictUserQueryToUrl(QueryBuilder $qb, int $urlId): void
    {
        $qb
            ->innerJoin(AccessUrlRelUser::class, 'url_user', 'WITH', 'url_user.user = user')
            ->andWhere('IDENTITY(url_user.url) = :urlId')
            ->setParameter('urlId', $urlId)
        ;
    }

    /**
     * Validates the password.
     */
    public static function isPasswordValid(User $user, string $plainPassword): bool
    {
        /**
         * @psalm-suppress PrivateService
         */
        $hasher = Container::$container->get('security.user_password_hasher');

        return $hasher->isPasswordValid($user, $plainPassword);
    }

    /**
     * Columns of the user table that the profile page lets a user write on his own row.
     */
    public const SELF_EDITABLE_PROFILE_COLUMNS = [
        'firstname', 'lastname', 'username', 'email', 'phone', 'address', 'official_code', 'picture_uri',
        'locale', 'openid', 'competences', 'diplomas', 'openarea', 'teach', 'website', 'biography',
        'timezone', 'theme', 'gender', 'date_of_birth',
    ];

    /**
     * Writes the given columns on the row of the user (the profile page). Anything that is not a column a user may
     * edit by himself (password, status, active, ...) is dropped, whatever the caller passed.
     *
     * @param array<string, mixed> $values column => value
     */
    public static function updateOwnProfileFields(int $userId, array $values): void
    {
        $data = [];
        foreach ($values as $column => $value) {
            if (in_array($column, self::SELF_EDITABLE_PROFILE_COLUMNS, true) && is_scalar($value)) {
                $data[$column] = (string) $value;
            }
        }
        if ([] === $data) {
            return;
        }

        Database::getManager()->getConnection()->update('user', $data, ['id' => $userId]);
    }

    /**
     * @param int    $userId
     * @param string $password
     */
    public static function updatePassword($userId, $password)
    {
        $user = api_get_user_entity($userId);
        $user->setPlainPassword($password);
        Container::getUserRepository()->updateUser($user, true);
    }

    /**
     * Creates a new user for the platform.
     *
     * @param string $firstName
     * @param string $lastName
     * @param int    $status (1 for course tutor, 5 for student, 6 for anonymous)
     * @param string $email
     * @param string $loginName
     * @param string $password
     * @param string $officialCode Any official code (optional)
     * @param string $language User language    (optional)
     * @param string $phone Phone number    (optional)
     * @param string|null $pictureUri Picture URI        (optional, unused)
     * @param ?array $authSources Authentication source (defaults to 'platform', dependind on constant)
     * @param string $expirationDate Account expiration date (optional, defaults to null)
     * @param int    $active Whether the account is enabled or disabled by default
     * @param int    $hrDeptId The department of HR in which the user is registered (defaults to 0)
     * @param array  $extra Extra fields (labels must be prefixed by "extra_")
     * @param string $encryptMethod Used if password is given encrypted. Set to an empty string by default
     * @param bool   $sendMail
     * @param bool   $isAdmin
     * @param string $address
     * @param bool   $sendEmailToAllAdmins
     * @param null   $form
     * @param int    $creatorId
     * @param array  $emailTemplate
     * @param string $redirectToURLAfterLogin
     *
     * @return mixed new user id - if the new user creation succeeds, false otherwise
     * @throws \Doctrine\DBAL\Exception
     * @throws \Doctrine\ORM\Exception\ORMException
     * @throws \Twig\Error\LoaderError
     * @throws \Twig\Error\RuntimeError
     * @throws \Twig\Error\SyntaxError
     * @desc The function tries to retrieve user id from the session.
     * If it exists, the current user id is the creator id. If a problem arises,
     * @assert ('Sam','Gamegie',5,'sam@example.com','jo','jo') > 1
     * @assert ('Pippin','Took',null,null,'jo','jo') === false
     * @author Hugues Peeters <peeters@ipm.ucl.ac.be>,
     * @author Roan Embrechts <roan_embrechts@yahoo.com>
     */
    public static function create_user(
        $firstName,
        $lastName,
        $status,
        $email,
        $loginName,
        $password,
        $officialCode = '',
        $language = '',
        $phone = '',
        $pictureUri = '',
        ?array $authSources = [],
        $expirationDate = null,
        $active = 1,
        $hrDeptId = 0,
        $extra = [],
        $encryptMethod = '',
        $sendMail = false,
        $isAdmin = false,
        $address = '',
        $sendEmailToAllAdmins = false,
        $form = null,
        $creatorId = 0,
        $emailTemplate = [],
        $redirectToURLAfterLogin = '',
        bool $applyTemporaryPasswordPolicy = false
    ) {
        $authSources = !empty($authSources) ? $authSources : [UserAuthSource::PLATFORM];
        $creatorId = empty($creatorId) ? api_get_user_id() : $creatorId;

        if (0 === $creatorId) {
            Display::addFlash(
                Display::return_message(get_lang('A user creator is required'))
            );

            return false;
        }

        // Defense in depth against privilege mass-assignment (CWE-915):
        // when the effective requester is anonymous (self-registration path)
        // never allow elevated platform roles to be assigned. Only STUDENT
        // and COURSEMANAGER are acceptable for self-service flows.
        if (api_is_anonymous()
            && !in_array((int) $status, [STUDENT, COURSEMANAGER], true)
        ) {
            $status = STUDENT;
            $isAdmin = false;
        }

        $creatorInfo = api_get_user_info($creatorId);
        $creatorEmail = $creatorInfo['email'] ?? '';

        // First check if the login exists.
        if (!Container::getUserRepository()->isUsernameAvailable($loginName)) {
            Display::addFlash(
                Display::return_message(get_lang('This login is already taken !'))
            );

            return false;
        }

        Container::getEventDispatcher()
            ->dispatch(
                new UserCreatedEvent([], AbstractEvent::TYPE_PRE),
                Events::USER_CREATED
            )
        ;

        $original_password = $password;

        $accessUrl = Container::getAccessUrlUtil()->getCurrent();
        $access_url_id = $accessUrl->getId();

        $hostingLimitUsers = get_hosting_limit($access_url_id, 'users');

        if ($hostingLimitUsers !== null && $hostingLimitUsers > 0) {
            $num = self::get_number_of_users();
            if ($num >= $hostingLimitUsers) {
                api_warn_hosting_contact('users');
                Display::addFlash(
                    Display::return_message(
                        get_lang('Sorry, this installation has a users limit, which has now been reached. To increase the number of users allowed on this Chamilo installation, please contact your hosting provider or, if available, upgrade to a superior hosting plan.'),
                        'warning'
                    )
                );

                return false;
            }
        }

        if (1 === $status) {
            $hostingLimitTeachers = get_hosting_limit($access_url_id, 'teachers');

            if ($hostingLimitTeachers !== null && $hostingLimitTeachers > 0) {
                $num = self::get_number_of_users(1);
                if ($num >= $hostingLimitTeachers) {
                    Display::addFlash(
                        Display::return_message(
                            get_lang('Sorry, this installation has a teachers limit, which has now been reached. To increase the number of teachers allowed on this Chamilo installation, please contact your hosting provider or, if available, upgrade to a superior hosting plan.'),
                            'warning'
                        )
                    );
                    api_warn_hosting_contact('hosting_limit_teachers');

                    return false;
                }
            }
        }

        if (empty($password)) {
            if (in_array(UserAuthSource::PLATFORM, $authSources)) {
                Display::addFlash(
                    Display::return_message(
                        get_lang('Required field').': '.get_lang('Password'),
                        'warning'
                    )
                );

                return false;
            }
            // Use authSource as pseudo-password (validated by external auth).
            $password = $authSources;
        }

        // Checking the user language
        $languages = api_get_languages();
        if (!in_array($language, array_keys($languages), true)) {
            $language = api_get_platform_default_isocode();
            if (empty($language) || !in_array($language, array_keys($languages), true)) {
                $language = 'en_US'; // last resort default
            }
        }

        $now = new DateTime();
        if (empty($expirationDate) || '0000-00-00 00:00:00' === $expirationDate) {
            $expirationDate = null;
        } else {
            $expirationDate = api_get_utc_datetime($expirationDate, true, true);
        }

        $repo = Container::getUserRepository();
        $user = $repo->createUser()
            ->setLastname($lastName)
            ->setFirstname($firstName)
            ->setUsername($loginName)
            ->setStatus($status)
            ->setPlainPassword($password)
            ->setEmail($email)
            ->setOfficialCode($officialCode)
            ->setCreatorId($creatorId)
            ->setPhone($phone)
            ->setAddress($address)
            ->setLocale($language)
            ->setHrDeptId($hrDeptId)
            ->setActive($active)
            ->setTimezone(api_get_timezone())
        ;

        foreach ($authSources as $authSource) {
            $user->addAuthSourceByAuthentication($authSource, $accessUrl);
        }

        if (null !== $expirationDate) {
            $user->setExpirationDate($expirationDate);
        }

        $user->setRoleFromStatus($status);
        $dobStr = $_POST['date_of_birth'] ?? null;
        if ($dobStr) {
            $dob = \DateTime::createFromFormat('Y-m-d', $dobStr)
                ?: \DateTime::createFromFormat('d/m/Y', $dobStr)
                    ?: \DateTime::createFromFormat('d-m-Y', $dobStr);

            if ($dob instanceof \DateTime) {
                $user->setDateOfBirth($dob);
            }
        }

        if ($applyTemporaryPasswordPolicy && in_array(UserAuthSource::PLATFORM, $authSources, true)) {
            Container::$container->get(TemporaryPasswordPolicy::class)->issue($user);
        }

        $repo->updateUser($user, true);
        $userId = $user->getId();

        if (empty($userId)) {
            Display::addFlash(
                Display::return_message(get_lang('There happened an unknown error. Please contact the platform administrator.'))
            );
            return false;
        }

        $userLocale = $user->getLocale();
        if ($isAdmin) {
            self::addUserAsAdmin($user);
        }

        if (api_get_multiple_access_url()) {
            UrlManager::add_user_to_url($userId, api_get_current_access_url_id());
        } else {
            UrlManager::add_user_to_url($userId, 1);
        }

        if (is_array($extra) && count($extra) > 0) {
            $extra['item_id'] = $userId;
            $userFieldValue = new ExtraFieldValue('user');
            /* Force saving of extra fields (otherwise fields not visible are ignored) */
            $userFieldValue->saveFieldValues(
                $extra,
                true,
                false,
                [],
                [],
                true
            );
        } else {
            // Create notify settings by default
            self::update_extra_field_value($userId, 'mail_notify_invitation', '1');
            self::update_extra_field_value($userId, 'mail_notify_message', '1');
            self::update_extra_field_value($userId, 'mail_notify_group_message', '1');
        }

        self::update_extra_field_value($userId, 'already_logged_in', 'false');

        if (!empty($redirectToURLAfterLogin) && ('true' === api_get_setting('workflows.plugin_redirection_enabled'))) {
            RedirectionPlugin::insert($userId, $redirectToURLAfterLogin);
        }

        if (!empty($email) && $sendMail) {
            $recipient_name = api_get_person_name(
                $firstName,
                $lastName,
                null,
                PERSON_NAME_EMAIL_ADDRESS
            );
            $tpl = Container::getTwig();

            $emailSubject = $tpl->render(
                '@ChamiloCore/Mailer/Legacy/subject_registration_platform.html.twig',
                ['locale' => $userLocale]
            );

            $sender_name = api_get_setting('mail.mailer_from_name');
            $email_admin = api_get_setting('mail.mailer_from_email');

            $url = api_get_path(WEB_PATH);
            if (api_is_multiple_url_enabled()) {
                $access_url_id = api_get_current_access_url_id();
                if (-1 != $access_url_id) {
                    $urlInfo = api_get_access_url($access_url_id);
                    if ($urlInfo) {
                        $url = $urlInfo['url'];
                    }
                }
            }

            // Variables for the default template
            $params = [
                'complete_name' => stripslashes(api_get_person_name($firstName, $lastName)),
                'login_name' => $loginName,
                'original_password' => (string) $original_password,
                'mailWebPath' => $url,
                'new_user' => $user,
                'search_link' => $url,
                'locale' => $userLocale,
            ];

            if ('true' === api_get_setting('session.allow_search_diagnostic')) {
                $urlSearch = api_get_path(WEB_CODE_PATH).'search/search.php';
                $linkSearch = Display::url($urlSearch, $urlSearch);
                $params['search_link'] = $linkSearch;
            }

            // Default Twig bodies: one for email (with password) and one for inbox (without password)
            $emailBodyEmail = $tpl->render(
                '@ChamiloCore/Mailer/Legacy/content_registration_platform.html.twig',
                $params + ['show_password' => true]
            );
            $emailBodyInbox = $tpl->render(
                '@ChamiloCore/Mailer/Legacy/content_registration_platform.html.twig',
                $params + ['show_password' => false]
            );

            $userInfo = api_get_user_info($userId);
            $mailTemplateManager = new MailTemplateManager();

            $emailBodyTemplate = '';
            if (!empty($emailTemplate)) {
                if (isset($emailTemplate['content_registration_platform.tpl']) &&
                    !empty($emailTemplate['content_registration_platform.tpl'])
                ) {
                    $emailBodyTemplate = $mailTemplateManager->parseTemplate(
                        $emailTemplate['content_registration_platform.tpl'],
                        $userInfo
                    );
                }
            }

            // If a custom email template is provided, use it only for the email (inbox copy stays sanitized Twig)
            if (!empty($emailBodyTemplate)) {
                $emailBodyEmail = $emailBodyTemplate;
            }

            $twoEmail = ('true' === api_get_setting('mail.send_two_inscription_confirmation_mail'));

            if (true === $twoEmail) {
                // Keep existing 2-email behavior (no structural changes)
                $emailBody = $tpl->render('@ChamiloCore/Mailer/Legacy/new_user_first_email_confirmation.html.twig');
                if (!empty($emailBodyTemplate) &&
                    isset($emailTemplate['new_user_first_email_confirmation.tpl']) &&
                    !empty($emailTemplate['new_user_first_email_confirmation.tpl'])
                ) {
                    $emailBody = $mailTemplateManager->parseTemplate(
                        $emailTemplate['new_user_first_email_confirmation.tpl'],
                        $userInfo
                    );
                }

                api_mail_html(
                    $recipient_name,
                    $email,
                    $emailSubject,
                    $emailBody,
                    $sender_name,
                    $email_admin,
                    [],
                    [],
                    false,
                    [],
                    $creatorEmail
                );

                $emailBody = $tpl->render('@ChamiloCore/Mailer/Legacy/new_user_second_email_confirmation.html.twig');
                if (!empty($emailBodyTemplate) &&
                    isset($emailTemplate['new_user_second_email_confirmation.tpl']) &&
                    !empty($emailTemplate['new_user_second_email_confirmation.tpl'])
                ) {
                    $emailBody = $mailTemplateManager->parseTemplate(
                        $emailTemplate['new_user_second_email_confirmation.tpl'],
                        $userInfo
                    );
                }

                api_mail_html(
                    $recipient_name,
                    $email,
                    $emailSubject,
                    $emailBody,
                    $sender_name,
                    $email_admin,
                    [],
                    [],
                    false,
                    [],
                    $creatorEmail
                );

                // Optional inbox copy (sanitized, and no email notification)
                $sendToInbox = ('true' === api_get_setting('registration.send_inscription_msg_to_inbox'));
                if ($sendToInbox) {
                    $adminList = self::get_all_administrators();
                    $senderId = 1;
                    if (!empty($adminList)) {
                        $adminInfo = current($adminList);
                        $senderId = $adminInfo['user_id'];
                    }

                    MessageManager::send_message_simple(
                        $userId,
                        $emailSubject,
                        $emailBodyInbox,
                        $senderId,
                        false,
                        false,
                        false,
                        [],
                        false
                    );
                }
            } else {
                // 1) Always send the registration email
                api_mail_html(
                    $recipient_name,
                    $email,
                    $emailSubject,
                    $emailBodyEmail,
                    $sender_name,
                    $email_admin,
                    [],
                    [],
                    false,
                    [],
                    $creatorEmail
                );

                // 2) Optionally copy to Chamilo inbox (sanitized, no email notification)
                $sendToInbox = ('true' === api_get_setting('registration.send_inscription_msg_to_inbox'));
                if ($sendToInbox) {
                    $adminList = self::get_all_administrators();
                    $senderId = 1;
                    if (!empty($adminList)) {
                        $adminInfo = current($adminList);
                        $senderId = $adminInfo['user_id'];
                    }

                    MessageManager::send_message_simple(
                        $userId,
                        $emailSubject,
                        $emailBodyInbox,
                        $senderId,
                        false,
                        false,
                        false,
                        [],
                        false
                    );
                }
            }

            // Admin notifications (keep behavior; use the email version as the reference body)
            $notification = api_get_setting('profile.send_notification_when_user_added', true);
            if (!empty($notification) && isset($notification['admins']) && is_array($notification['admins'])) {
                foreach ($notification['admins'] as $adminId) {
                    $emailSubjectToAdmin = get_lang('The user has been added').': '.
                        api_get_person_name($firstName, $lastName);

                    MessageManager::send_message_simple(
                        $adminId,
                        $emailSubjectToAdmin,
                        $emailBodyEmail,
                        $userId
                    );
                }
            }

            /** @var TranslatorInterface $translator */
            $translator   = Container::$container->get('translator');
            $currentLocale = $translator->getLocale();

            $visibleCoreFields = [];
            $visibleExtraVars  = [];

            if ($form) {
                $formNames = [];
                if (property_exists($form, '_elements') && is_array($form->_elements)) {
                    foreach ($form->_elements as $el) {
                        if (is_object($el) && method_exists($el, 'getName')) {
                            $formNames[] = (string) $el->getName();
                        }
                    }
                }

                $cfg = api_get_setting('registration.allow_fields_inscription', true);
                $cfgCore = (is_array($cfg) && isset($cfg['fields']) && is_array($cfg['fields']))
                    ? $cfg['fields']
                    : [];

                $visibleCoreFields = array_values(array_intersect($cfgCore, $formNames));

                foreach ($formNames as $n) {
                    if (strpos($n, 'extra_') === 0) {
                        $visibleExtraVars[] = substr($n, 6);
                    }
                }
            }

            if ($sendEmailToAllAdmins) {
                $adminList = self::get_all_administrators();
                $url = api_get_path(WEB_CODE_PATH).'admin/user_information.php?user_id='.$user->getId();

                foreach ($adminList as $adminId => $adminData) {
                    $adminLocale = $adminData['locale'] ?? 'en_US';
                    $translator->setLocale($adminLocale);

                    $profileHtml      = self::renderRegistrationProfileHtml(
                        $user,
                        $extra ?? [],
                        $adminLocale,
                        $visibleCoreFields,
                        $visibleExtraVars
                    );
                    $userLanguageName = self::resolveLanguageName($user->getLocale());

                    $paramsAdmin = [
                        'complete_name' => stripslashes(api_get_person_name($firstName, $lastName)),
                        'user_added'    => $user,
                        'link'          => Display::url($url, $url),
                        'form'          => $profileHtml,
                        'user_language' => $userLanguageName,
                    ];

                    $emailBodyAdmin = $tpl->render(
                        '@ChamiloCore/Mailer/Legacy/content_registration_platform_to_admin.html.twig',
                        $paramsAdmin
                    );

                    $subject = get_lang('The user has been added', $adminLocale);
                    MessageManager::send_message_simple(
                        $adminId,
                        $subject,
                        $emailBodyAdmin,
                        $userId
                    );

                    $translator->setLocale($currentLocale);
                }
            }
        }

        Container::getEventDispatcher()
            ->dispatch(
                new UserCreatedEvent(
                    ['return' => $user, 'originalPassword' => $original_password],
                    AbstractEvent::TYPE_POST
                ),
                Events::USER_CREATED
            )
        ;

        Event::addEvent(LOG_USER_CREATE, LOG_USER_ID, $userId, null, $creatorId);

        return $userId;
    }

    /**
     * Returns the human-readable language name for a given ISO code.
     *
     * Accepts ISO 639-1/2 codes (e.g. "en", "es", "eng"). If $iso is null or the
     * code is unknown, an empty string is returned.
     *
     * @param string|null $iso Two- or three-letter ISO 639 language code.
     * @return string          Language name in English (e.g. "English", "Spanish").
     */
    private static function resolveLanguageName(?string $iso): string
    {
        if (empty($iso)) {
            return '';
        }

        /** @var LanguageRepository $langRepo */
        $langRepo = Container::$container->get(LanguageRepository::class);
        $entity   = $langRepo->findOneBy(['isocode' => $iso]);

        return $entity ? $entity->getOriginalName() : $iso;
    }

    /**
     * Build the “profile” HTML (core + dynamic extra fields) for the admin email, located in $adminLocale.
     *
     * @param User $user
     * @param array $extraParams Raw POST values from registration (keys: "extra_*").
     * @param string $adminLocale e.g. "es_ES", "fr_FR".
     * @param array $visibleCoreFields Visible core names (email, firstname, status, date_of_birth, etc.)
     * @param array $visibleExtraVars Visible extra variables (without the "extra_" prefix)
     */
    private static function renderRegistrationProfileHtml(
        User $user,
        array $extraParams,
        string $adminLocale,
        array $visibleCoreFields = [],
        array $visibleExtraVars = []
    ): string {
        $showAllCore  = empty($visibleCoreFields);
        $showAllExtra = empty($visibleExtraVars);

        $coreVisible = array_fill_keys($visibleCoreFields, true);
        $extraVisible = array_fill_keys($visibleExtraVars, true);

        $languageName = self::resolveLanguageName($user->getLocale());

        $corePairs = [];

        if ($showAllCore || !empty($coreVisible['email'])) {
            $corePairs[get_lang('E-mail', $adminLocale)] = $user->getEmail();
        }
        if ($showAllCore || !empty($coreVisible['firstname'])) {
            $corePairs[get_lang('First name', $adminLocale)] = (string) $user->getFirstname();
        }
        if ($showAllCore || !empty($coreVisible['lastname'])) {
            $corePairs[get_lang('Last name', $adminLocale)] = (string) $user->getLastname();
        }
        if ($showAllCore || !empty($coreVisible['username'])) {
            $corePairs[get_lang('Username', $adminLocale)] = $user->getUsername();
        }
        if ($showAllCore || !empty($coreVisible['official_code'])) {
            $corePairs[get_lang('Official code', $adminLocale)] = $user->getOfficialCode() ?? '';
        }
        if ($showAllCore || !empty($coreVisible['phone'])) {
            $corePairs[get_lang('Phone', $adminLocale)] = $user->getPhone() ?? '';
        }
        if ($showAllCore || !empty($coreVisible['address'])) {
            $corePairs[get_lang('User address', $adminLocale)] = $user->getAddress() ?? '';
        }
        if ($showAllCore || !empty($coreVisible['language'])) {
            $corePairs[get_lang('Language', $adminLocale)] = $languageName;
        }

        if ($showAllCore || !empty($coreVisible['status'])) {
            $statusLabel = ((int) $user->getStatus() === COURSEMANAGER)
                ? get_lang('Teach courses', $adminLocale)
                : get_lang('Follow courses', $adminLocale);
            $corePairs[get_lang('What do you want to do?', $adminLocale)] = $statusLabel;
        }

        if (($showAllCore || !empty($coreVisible['date_of_birth'])) &&
            $user->getDateOfBirth() instanceof \DateTimeInterface
        ) {
            $corePairs[get_lang('Date of birth', $adminLocale)] = $user->getDateOfBirth()->format('Y-m-d');
        }

        $efv = new \ExtraFieldValue('user');
        $ef  = new \ExtraField('user');

        $extraPairs = [];
        $presentVars = [];
        $rows = $efv->getAllValuesByItem((int) $user->getId());

        if (is_array($rows)) {
            foreach ($rows as $row) {
                $fieldId   = (int)$row['id'];
                $variable  = (string)$row['variable'];
                $presentVars[$variable] = true;

                if (!$showAllExtra && empty($extraVisible[$variable])) {
                    continue;
                }

                $tr = $efv->get_values_by_handler_and_field_id((int) $user->getId(), $fieldId, true);
                $val = null;

                if ($tr && array_key_exists('value', $tr)) {
                    $val = $tr['value'];
                } else {
                    $val = $row['value'];
                }

                $type = (int)$row['value_type'];
                if ($type === \ExtraField::FIELD_TYPE_CHECKBOX) {
                    $val = ((string)$val === '1') ? get_lang('Yes', $adminLocale) : get_lang('No', $adminLocale);
                }
                if ($type === \ExtraField::FIELD_TYPE_TAG && is_array($val)) {
                    $val = implode(', ', array_map(fn($t) => is_array($t) ? (string)($t['value'] ?? '') : (string)$t, $val));
                }
                if (is_string($val)) {
                    $val = str_replace(['<br />','<br>','<br/>'], ', ', $val);
                }

                $label = !empty($row['display_text'])
                    ? get_lang($row['display_text'], $adminLocale)
                    : get_lang(ucwords(str_replace('_',' ',$variable)), $adminLocale);

                if ($val !== '' && $val !== null) {
                    $extraPairs[$label] = (string)$val;
                }
            }
        }

        foreach ($extraParams as $k => $v) {
            if (strpos($k, 'extra_') !== 0) continue;
            $variable = substr($k, 6);
            if (isset($presentVars[$variable])) continue;
            if (!$showAllExtra && empty($extraVisible[$variable])) continue;

            $def = $ef->get_handler_field_info_by_field_variable($variable);
            $label = $def && !empty($def['display_text'])
                ? get_lang($def['display_text'], $adminLocale)
                : get_lang(ucwords(str_replace('_',' ',$variable)), $adminLocale);

            $val = $v;
            if (is_array($val)) {
                $val = implode(', ', array_map('strval', $val));
            } elseif ($val === '1') {
                $val = get_lang('Yes', $adminLocale);
            } elseif ($val === '0') {
                $val = get_lang('No', $adminLocale);
            }

            if ($val !== '' && $val !== null) {
                $extraPairs[$label] = (string)$val;
            }
        }

        $html = '<div class="form-horizontal">';
        foreach ($corePairs as $k => $v) {
            if ($v === '' || $v === null) continue;
            $html .= '<div>'.$k.': '.\Security::remove_XSS((string)$v).'</div>';
        }
        foreach ($extraPairs as $k => $v) {
            $html .= '<div>'.$k.': '.\Security::remove_XSS((string)$v).'</div>';
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * Can user be deleted? This function checks whether there's a course
     * in which the given user is the
     * only course administrator. If that is the case, the user can't be
     * deleted because the course would remain without a course admin.
     *
     * @param int $user_id The user id
     *
     * @return bool true if user can be deleted
     *
     * @assert (null) === false
     * @assert (-1) === false
     * @assert ('abc') === false
     */
    public static function canDeleteUser($user_id)
    {
        $deny = api_get_env_variable('DENY_DELETE_USERS', false);

        if ($deny) {
            return false;
        }

        $user_id = (int) $user_id;

        if (empty($user_id)) {
            return false;
        }

        $em = Container::getEntityManager();
        $courseIds = $em->createQueryBuilder()
            ->select('IDENTITY(cru.course) AS c_id')
            ->from(CourseRelUser::class, 'cru')
            ->where('cru.status = 1')
            ->andWhere('cru.user = :userId')
            ->setParameter('userId', $user_id)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        foreach ($courseIds as $courseId) {
            $teachers = $em->createQueryBuilder()
                ->select('COUNT(cru.id)')
                ->from(CourseRelUser::class, 'cru')
                ->where('cru.status = 1')
                ->andWhere('cru.course = :courseId')
                ->setParameter('courseId', (int) $courseId)
                ->getQuery()
                ->getSingleScalarResult()
            ;
            if (1 === (int) $teachers) {
                return false;
            }
        }

        return true;
    }

    /**
     * Store the "extended profile" text fields (competences, diplomas, teach, openarea) of a user, as the
     * registration form does. Unknown keys are ignored. Returns false when nothing was stored.
     *
     * @param array<string, mixed> $fields
     */
    public static function saveExtendedProfileFields(int $userId, array $fields): bool
    {
        $allowed = ['competences', 'diplomas', 'teach', 'openarea'];
        $fields = array_intersect_key($fields, array_flip($allowed));
        if ($userId <= 0 || empty($fields)) {
            return false;
        }

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->update(User::class, 'u')
            ->where('u.id = :id')
            ->setParameter('id', $userId)
        ;
        foreach ($fields as $name => $value) {
            $qb->set('u.'.$name, ':'.$name)->setParameter($name, (string) $value);
        }
        $qb->getQuery()->execute();

        return true;
    }

    /**
     * Deletes a user from the system or marks the user as deleted based on the $destroy flag.
     * If $destroy is false, the user is only marked as deleted (e.g., active = -2) but not actually removed from the database.
     * This allows for the possibility of restoring the user at a later time. If $destroy is true, the user and all their relations
     * are permanently removed from the database.
     *
     * Note: When $destroy is false, the user's relations are not removed, allowing for potential restoration. When $destroy is true,
     * the function proceeds to remove all the user's relations, effectively cleaning up all references to the user in the system.
     */
    public static function delete_user(int $user_id, bool $destroy = false): bool
    {
        $user_id = (int) $user_id;

        if (empty($user_id)) {
            return false;
        }

        if (!self::canDeleteUser($user_id)) {
            return false;
        }

        $repository = Container::getUserRepository();

        /** @var User $user */
        $user = $repository->find($user_id);

        if (!$user) {
            return false;
        }

        $fallbackUser = $repository->getFallbackUser();
        $fallbackId = (int) $fallbackUser->getId();
        $affectedIds = [];
        if ($destroy && $fallbackId && $fallbackId !== $user_id) {
            $em = Database::getManager();
            $rows = $em->createQuery(
                'SELECT u.id
                     FROM ' . User::class . ' u
                     WHERE u.creatorId = :oldCreator AND u.id <> :fallbackId'
            )
                ->setParameter('oldCreator', $user_id)
                ->setParameter('fallbackId', $fallbackId)
                ->getScalarResult();

            $affectedIds = array_map(
                static fn(array $r): int => (int) $r['id'],
                $rows
            );

            $em->createQuery(
                'UPDATE ' . User::class . ' u
                 SET u.creatorId = :newCreator
                 WHERE u.creatorId = :oldCreator AND u.id <> :fallbackId'
            )
                ->setParameter('newCreator', $fallbackId)
                ->setParameter('oldCreator', $user_id)
                ->setParameter('fallbackId', $fallbackId)
                ->execute();
        }

        $deleteType = $destroy ? UserDeletedEvent::DELETE_TYPE_HARD : UserDeletedEvent::DELETE_TYPE_SOFT;
        $eventDispatcher = Container::getEventDispatcher();

        $eventDispatcher->dispatch(
            new UserDeletedEvent(
                ['user' => $user, 'deleteType' => $deleteType],
                AbstractEvent::TYPE_PRE
            ),
            Events::USER_DELETED
        );

        $deletedUserId = $user->getId();
        $deletedEmail = $user->getEmail();
        $deletedUsername = $user->getUsername();
        $userInfo = $destroy ? api_get_user_info($user_id) : [];
        $actorId = api_get_user_id();

        if ($destroy) {
            // A soft delete keeps the ticket history on the (still existing) user. A permanent one must first
            // detach the user: tickets assigned to him would be removed by the foreign key cascade.
            TicketManager::deleteUserFromTicketSystem($user_id);
        }

        $repository->deleteUser($user, $destroy);

        $postData = ['deleteType' => $deleteType];

        if ($destroy) {
            $postData['userId'] = $deletedUserId;
            $postData['email'] = $deletedEmail;
            $postData['username'] = $deletedUsername;
            $postData['userInfo'] = $userInfo;
            $postData['affectedIds'] = $affectedIds;
            $postData['fallbackId'] = $fallbackId;
            $postData['actorId'] = $actorId;
        } else {
            $postData['user'] = $user;
        }

        $eventDispatcher->dispatch(
            new UserDeletedEvent($postData, AbstractEvent::TYPE_POST),
            Events::USER_DELETED
        );

        return true;
    }

    /**
     * Deletes users completely. Can be called either as:
     * - UserManager::delete_users(1, 2, 3); or
     * - UserManager::delete_users(array(1, 2, 3));.
     *
     * @param array|int $ids
     *
     * @return bool True if at least one user was successfuly deleted. False otherwise.
     *
     * @author Laurent Opprecht
     *
     * @uses \UserManager::delete_user() to actually delete each user
     * @assert (null) === false
     * @assert (-1) === false
     * @assert (array(-1)) === false
     */
    public static function delete_users($ids = [])
    {
        $result = false;
        $ids = is_array($ids) ? $ids : func_get_args();
        if (!is_array($ids) || 0 == count($ids)) {
            return false;
        }
        $ids = array_map('intval', $ids);
        foreach ($ids as $id) {
            if (empty($id) || $id < 1) {
                continue;
            }
            $deleted = self::delete_user($id);
            $result = $deleted || $result;
        }

        return $result;
    }

    /**
     * Disable users. Can be called either as:
     * - UserManager::deactivate_users(1, 2, 3);
     * - UserManager::deactivate_users(array(1, 2, 3));.
     *
     * @param array|int $ids
     *
     * @return bool
     *
     * @author Laurent Opprecht
     * @assert (null) === false
     * @assert (array(-1)) === false
     */
    public static function deactivate_users($ids = [])
    {
        if (empty($ids)) {
            return false;
        }

        $ids = is_array($ids) ? $ids : func_get_args();
        $ids = array_map('intval', $ids);

        Container::getEntityManager()->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.active', 0)
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute()
        ;
        $ids = implode(',', $ids);
        Event::addEvent(LOG_USER_DISABLE, LOG_USER_ID, $ids);

        return true;
    }

    /**
     * Enable users. Can be called either as:
     * - UserManager::activate_users(1, 2, 3);
     * - UserManager::activate_users(array(1, 2, 3));.
     *
     * @param array|int IDs of the users to enable
     *
     * @return bool
     *
     * @author Laurent Opprecht
     * @assert (null) === false
     * @assert (array(-1)) === false
     */
    public static function activate_users($ids = [])
    {
        if (empty($ids)) {
            return false;
        }

        $ids = is_array($ids) ? $ids : func_get_args();
        $ids = array_map('intval', $ids);

        Container::getEntityManager()->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.active', 1)
            ->where('u.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->execute()
        ;
        $ids = implode(',', $ids);
        Event::addEvent(LOG_USER_ENABLE, LOG_USER_ID, $ids);

        return true;
    }

    /**
     * Update user information with all the parameters passed to this function.
     *
     * @param int    $user_id         The ID of the user to be updated
     * @param string $firstname       The user's firstname
     * @param string $lastname        The user's lastname
     * @param string $username        The user's username (login)
     * @param string $password        The user's password
     * @param array  $auth_sources    The authentication sources (default: "platform")
     * @param string $email           The user's e-mail address
     * @param int    $status          The user's status
     * @param string $official_code   The user's official code (usually just an internal institutional code)
     * @param string $phone           The user's phone number
     * @param string|null $picture_uri The user's picture URL (internal to the Chamilo directory, unused)
     * @param string $expiration_date The date at which this user will be automatically disabled
     * @param int    $active          Whether this account needs to be enabled (1) or disabled (0)
     * @param int    $creator_id      The user ID of the person who registered this user (optional, defaults to null)
     * @param int    $hr_dept_id      The department of HR in which the user is registered (optional, defaults to 0)
     * @param array  $extra           Additional fields to add to this user as extra fields (defaults to null)
     * @param string $language        The language to which the user account will be set
     * @param string $encrypt_method  The cipher method. This parameter is deprecated. It will use the system's default
     * @param bool   $send_email      Whether to send an e-mail to the user after the update is complete
     * @param int    $reset_password  Method used to reset password (0, 1, 2 or 3 - see usage examples for details)
     * @param string $address
     * @param array  $emailTemplate
     *
     * @return bool|int False on error, or the user ID if the user information was updated
     * @assert (false, false, false, false, false, false, false, false, false, false, false, false, false) === false
     */
    public static function update_user(
        $user_id,
        $firstname,
        $lastname,
        $username,
        $password,
        array $auth_sources,
        $email,
        $status,
        $official_code,
        $phone,
        $picture_uri,
        $expiration_date,
        $active,
        $creator_id = null,
        $hr_dept_id = 0,
        $extra = null,
        $language = 'en_US',
        $encrypt_method = '',
        $send_email = false,
        $reset_password = 0,
        $address = null,
        $emailTemplate = [],
        bool $applyTemporaryPasswordPolicy = false
    ) {
        $eventDispatcher = Container::getEventDispatcher();

        $eventDispatcher->dispatch(
            new UserUpdatedEvent([], AbstractEvent::TYPE_PRE),
            Events::USER_UPDATED
        );

        $original_password = $password;
        $user_id = (int) $user_id;
        $creator_id = (int) $creator_id;

        if (empty($user_id)) {
            return false;
        }

        $user = api_get_user_entity($user_id);

        if (null === $user) {
            return false;
        }

        $accessUrl = Container::getAccessUrlUtil()->getCurrent();

        if (0 == $reset_password) {
            $password = null;
            $auth_sources = $user->getAuthSourcesAuthentications($accessUrl);
        } elseif (1 == $reset_password) {
            $original_password = $password = api_generate_password();
            $auth_sources = [UserAuthSource::PLATFORM];
        } elseif (2 == $reset_password) {
            $auth_sources = [UserAuthSource::PLATFORM];
        }

        // Checking the user language
        $languages = array_keys(api_get_languages());
        if (!in_array($language, $languages)) {
            $language = api_get_setting('platformLanguage');
        }

        $change_active = 0;
        $isUserActive = $user->isActive();
        if ($active != USER_SOFT_DELETED) {
            if ($isUserActive != $active) {
                $change_active = 1;
            }
        }

        $originalUsername = $user->getUsername();

        // If username is different from original then check if it exists.
        if ($originalUsername !== $username) {
            $available = Container::getUserRepository()->isUsernameAvailable($username);
            if (false === $available) {
                return false;
            }
        }

        if (!empty($expiration_date)) {
            $expiration_date = api_get_utc_datetime($expiration_date);
            $expiration_date = new \DateTime($expiration_date, new DateTimeZone('UTC'));
        }

        $previousStatus = $user->getStatus();
        $previousRole = $user->getRoleFromStatus($previousStatus);

        $user
            ->removeRole($previousRole)
            ->setLastname($lastname)
            ->setFirstname($firstname)
            ->setUsername($username)
            ->setStatus($status)
            ->setLocale($language)
            ->setEmail($email)
            ->setOfficialCode($official_code)
            ->setPhone($phone)
            ->setAddress($address)
            ->setExpirationDate($expiration_date)
            ->setActive($active)
            ->setHrDeptId((int) $hr_dept_id)
        ;

        // Remove auth sources only for the current URL, preserving records for other URLs.
        foreach ($user->getAuthSourcesByUrl($accessUrl) as $existingSource) {
            $user->removeAuthSource($existingSource);
        }

        foreach ($auth_sources as $authSource) {
            $user->addAuthSourceByAuthentication($authSource, $accessUrl);
        }

        if (!is_null($password)) {
            $user->setPlainPassword($password);
            if ($applyTemporaryPasswordPolicy && in_array((int) $reset_password, [1, 2], true)
                && in_array(UserAuthSource::PLATFORM, $auth_sources, true)) {
                Container::$container->get(TemporaryPasswordPolicy::class)->issue($user);
            }
        }

        $user->setRoleFromStatus($status);
        Container::getUserRepository()->updateUser($user, true);
        Event::addEvent(LOG_USER_UPDATE, LOG_USER_ID, $user_id);

        if (1 == $change_active) {
            $event_title = LOG_USER_DISABLE;
            if (1 == $active) {
                $event_title = LOG_USER_ENABLE;
            }
            Event::addEvent($event_title, LOG_USER_ID, $user_id);
        }

        if (is_array($extra) && count($extra) > 0) {
            $res = true;
            foreach ($extra as $fname => $fvalue) {
                $res = $res && self::update_extra_field_value(
                    $user_id,
                    $fname,
                    $fvalue
                );
            }
        }

        if (!empty($email) && $send_email) {
            $recipient_name = api_get_person_name($firstname, $lastname, null, PERSON_NAME_EMAIL_ADDRESS);
            $emailsubject = '['.api_get_setting('site_name').'] '.sprintf(get_lang('Your registration on %s'), api_get_setting('site_name'));
            $url = api_get_path(WEB_PATH);
            if (api_is_multiple_url_enabled()) {
                $access_url_id = api_get_current_access_url_id();
                if (-1 != $access_url_id) {
                    $url = api_get_access_url($access_url_id);
                    $url = $url['url'];
                }
            }

            $tplContent = new Template(
                null,
                false,
                false,
                false,
                false,
                false
            );
            // variables for the default template
            $tplContent->assign('complete_name', stripslashes(api_get_person_name($firstname, $lastname)));
            $tplContent->assign('login_name', $username);

            $originalPassword = '';
            if ($reset_password > 0) {
                $originalPassword = (string) $original_password;
            }
            $tplContent->assign('original_password', $originalPassword);
            $tplContent->assign('portal_url', $url);

            $emailBody = $tplContent->fetch('@ChamiloCore/Mailer/Legacy/user_edit_content.html.twig');

            $mailTemplateManager = new MailTemplateManager();

            if (!empty($emailTemplate) &&
                isset($emailTemplate['user_edit_content.tpl']) &&
                !empty($emailTemplate['user_edit_content.tpl'])
            ) {
                $userInfo = api_get_user_info($user_id);
                $emailBody = $mailTemplateManager->parseTemplate($emailTemplate['user_edit_content.tpl'], $userInfo);
            }

            $creatorInfo = api_get_user_info($creator_id);
            $creatorEmail = $creatorInfo['email'] ?? '';

            api_mail_html(
                $recipient_name,
                $email,
                $emailsubject,
                $emailBody,
                '',
                '',
                [],
                [],
                false,
                [],
                $creatorEmail
            );
        }

        $eventDispatcher->dispatch(
            new UserUpdatedEvent(['user' => $user], AbstractEvent::TYPE_POST),
            Events::USER_UPDATED
        );

        return $user->getId();
    }

    /**
     * Disables a user.
     *
     * @param int User id
     *
     * @return bool
     *
     * @uses \UserManager::change_active_state() to actually disable the user
     * @assert (0) === false
     */
    public static function disable($user_id)
    {
        if (empty($user_id)) {
            return false;
        }
        self::change_active_state($user_id, 0);

        return true;
    }

    /**
     * Enable a user.
     *
     * @param int User id
     *
     * @return bool
     *
     * @uses \UserManager::change_active_state() to actually disable the user
     * @assert (0) === false
     */
    public static function enable($user_id)
    {
        if (empty($user_id)) {
            return false;
        }
        self::change_active_state($user_id, 1);

        return true;
    }

    /**
     * Returns the user's id based on the original id and field name in
     * the extra fields. Returns 0 if no user was found. This function is
     * mostly useful in the context of a web services-based sinchronization.
     *
     * @param string Original user id
     * @param string Original field name
     *
     * @return int User id
     * @assert ('0','---') === 0
     */
    public static function get_user_id_from_original_id(
        $original_user_id_value,
        $original_user_id_name
    ) {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('ufv.itemId AS user_id')
            ->from(EntityExtraFieldValues::class, 'ufv')
            ->innerJoin('ufv.field', 'uf')
            ->where('uf.variable = :variable')
            ->andWhere('ufv.fieldValue = :value')
            ->andWhere('uf.itemType = :itemType')
            ->setParameter('variable', (string) $original_user_id_name)
            ->setParameter('value', (string) $original_user_id_value)
            ->setParameter('itemType', EntityExtraField::USER_FIELD_TYPE)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;
        if (!empty($rows)) {
            return $rows[0]['user_id'];
        }

        return 0;
    }

    /**
     * Creates a username using person's names, i.e. creates jmontoya from Julio Montoya.
     *
     * @param string $firstname the first name of the user
     * @param string $lastname  the last name of the user
     *
     * @return string suggests a username that contains only ASCII-letters and digits,
     *                without check for uniqueness within the system
     *
     * @author Julio Montoya Armas
     * @author Ivan Tcholakov, 2009 - rework about internationalization.
     * @assert ('','') === false
     * @assert ('a','b') === 'ab'
     */
    public static function create_username($firstname, $lastname)
    {
        if (empty($firstname) && empty($lastname)) {
            return false;
        }

        // The first letter only.
        $firstname = api_substr(
            preg_replace(USERNAME_PURIFIER, '', $firstname),
            0,
            1
        );
        //Looking for a space in the lastname
        $pos = api_strpos($lastname, ' ');
        if (false !== $pos) {
            $lastname = api_substr($lastname, 0, $pos);
        }

        $lastname = preg_replace(USERNAME_PURIFIER, '', $lastname);
        $username = $firstname.$lastname;
        if (empty($username)) {
            $username = 'user';
        }

        $username = URLify::transliterate($username);

        return strtolower(substr($username, 0, User::USERNAME_MAX_LENGTH - 3));
    }

    /**
     * Creates a unique username, using:
     * 1. the first name and the last name of a user;
     * 2. an already created username but not checked for uniqueness yet.
     *
     * @param string $firstname The first name of a given user. If the second parameter $lastname is NULL, then this
     *                          parameter is treated as username which is to be checked f
     *                          or uniqueness and to be modified when it is necessary.
     * @param string $lastname  the last name of the user
     *
     * @return string Returns a username that contains only ASCII-letters and digits and that is unique in the system.
     *                Note: When the method is called several times with same parameters,
     *                its results look like the following sequence: ivan, ivan2, ivan3, ivan4, ...
     *
     * @author Ivan Tcholakov, 2009
     */
    public static function create_unique_username($firstname, $lastname = null)
    {
        if (is_null($lastname)) {
            // In this case the actual input parameter $firstname should contain ASCII-letters and digits only.
            // For making this method tolerant of mistakes,
            // let us transliterate and purify the suggested input username anyway.
            // So, instead of the sentence $username = $firstname; we place the following:
            $username = strtolower(preg_replace(USERNAME_PURIFIER, '', $firstname));
        } else {
            $username = self::create_username($firstname, $lastname);
        }
        if (!Container::getUserRepository()->isUsernameAvailable($username)) {
            $i = 2;
            $temp_username = substr($username, 0, User::USERNAME_MAX_LENGTH - strlen((string) $i)).$i;
            while (!Container::getUserRepository()->isUsernameAvailable($temp_username)) {
                $i++;
                $temp_username = substr($username, 0, User::USERNAME_MAX_LENGTH - strlen((string) $i)).$i;
            }
            $username = $temp_username;
        }

        $username = URLify::transliterate($username);

        return $username;
    }

    /**
     * Modifies a given username accordingly to the specification for valid characters and length.
     *
     * @param $username string          The input username
     * @param bool $strict (optional)   When this flag is TRUE, the result is guaranteed for full compliance,
     *                     otherwise compliance may be partial. The default value is FALSE.
     *
     * @return string the resulting purified username
     */
    public static function purify_username($username, $strict = false)
    {
        if ($strict) {
            // 1. Conversion of unacceptable letters (latinian letters with accents for example)
            // into ASCII letters in order they not to be totally removed.
            // 2. Applying the strict purifier.
            // 3. Length limitation.
            $return = 'true' === api_get_setting('login_is_email') ? substr(preg_replace(USERNAME_PURIFIER_MAIL, '', $username), 0, User::USERNAME_MAX_LENGTH) : substr(preg_replace(USERNAME_PURIFIER, '', $username), 0, User::USERNAME_MAX_LENGTH);
            $return = URLify::transliterate($return);

            // We want everything transliterate() does except converting @ to '(at)'. This is a hack to avoid this.
            $return = str_replace(' (at) ', '@', $return);

            return $return;
        }

        // 1. Applying the shallow purifier.
        // 2. Length limitation.
        return substr(
            preg_replace(USERNAME_PURIFIER_SHALLOW, '', $username),
            0,
            User::USERNAME_MAX_LENGTH
        );
    }

    /**
     * Checks whether the user id exists in the database.
     *
     * @param int $userId User id
     *
     * @return bool True if user id was found, false otherwise
     */
    public static function is_user_id_valid($userId)
    {
        $resultData = Database::select(
            'COUNT(1) AS count',
            Database::get_main_table(TABLE_MAIN_USER),
            [
                'where' => ['id = ?' => (int) $userId],
            ],
            'first'
        );

        if (false === $resultData) {
            return false;
        }

        return $resultData['count'] > 0;
    }

    /**
     * Checks whether a given username matches to the specification strictly.
     * The empty username is assumed here as invalid.
     * Mostly this function is to be used in the user interface built-in validation routines
     * for providing feedback while usernames are enterd manually.
     *
     * @param string $username the input username
     *
     * @return bool returns TRUE if the username is valid, FALSE otherwise
     */
    public static function is_username_valid($username)
    {
        return !empty($username) && $username == self::purify_username($username, true);
    }

    /**
     * Checks whether a username is empty. If the username contains whitespace characters,
     * such as spaces, tabulators, newlines, etc.,
     * it is assumed as empty too. This function is safe for validation unpurified data (during importing).
     *
     * @param string $username the given username
     *
     * @return bool returns TRUE if length of the username exceeds the limit, FALSE otherwise
     */
    public static function is_username_empty($username)
    {
        return 0 == strlen(self::purify_username($username, false));
    }

    /**
     * Checks whether a username is too long or not.
     *
     * @param string $username the given username, it should contain only ASCII-letters and digits
     *
     * @return bool returns TRUE if length of the username exceeds the limit, FALSE otherwise
     */
    public static function is_username_too_long($username)
    {
        return strlen($username) > User::USERNAME_MAX_LENGTH;
    }

    /**
     * Get the users by ID.
     *
     * @param array  $ids    student ids
     * @param bool   $active
     * @param string $order
     * @param string $limit
     *
     * @return array $result student information
     */
    public static function get_user_list_by_ids($ids = [], $active = null, $order = null, $limit = null)
    {
        if (empty($ids)) {
            return [];
        }

        $ids = is_array($ids) ? $ids : [$ids];
        $ids = array_map('intval', $ids);

        $qb = self::userRowsQueryBuilder()
            ->where('user.id IN (:ids)')
            ->setParameter('ids', $ids)
        ;
        if (!is_null($active)) {
            $qb->andWhere('user.active = :active')->setParameter('active', $active ? 1 : 0);
        }

        if (!is_null($order)) {
            self::applyUserOrderBy($qb, [$order]);
        }

        if (!is_null($limit)) {
            // "count" or "offset, count", as MySQL's LIMIT took them.
            if (1 !== preg_match('/^\s*(?:(\d+)\s*,\s*)?(\d+)\s*$/', (string) $limit, $matches)) {
                throw new InvalidArgumentException('Invalid limit: '.$limit);
            }
            $qb->setFirstResult((int) $matches[1])->setMaxResults((int) $matches[2]);
        }

        $result = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $result[] = self::withNumericKeys(self::toLegacyUserRow($row));
        }

        return $result;
    }

    /**
     * Get a list of users of which the given conditions match with an = 'cond'.
     *
     * @param array $conditions a list of condition (example : status=>STUDENT)
     * @param array $order_by   a list of fields on which sort
     *
     * @return array an array with all users of the platform
     *
     * @todo security filter order by
     */
    public static function get_user_list(
        $conditions = [],
        $order_by = [],
        $limit_from = false,
        $limit_to = false,
        $idCampus = null
    ) {
        $return_array = [];
        $qb = self::userRowsQueryBuilder(null, true);

        if (api_is_multiple_url_enabled()) {
            self::restrictUserQueryToUrl($qb, (int) ($idCampus ?: api_get_current_access_url_id()));
        }

        self::applyUserConditions($qb, $conditions);

        if (count($order_by) > 0) {
            self::applyUserOrderBy($qb, $order_by);
        }

        if (is_numeric($limit_from) && is_numeric($limit_from)) {
            $qb->setFirstResult((int) $limit_from)->setMaxResults((int) $limit_to);
        }

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $result = self::withNumericKeys(self::toLegacyUserRow($row));
            $result['complete_name'] = api_get_person_name($result['firstname'], $result['lastname']);
            $return_array[] = $result;
        }

        return $return_array;
    }

    /**
     * Get a list (or a count) of non-anonymous users matching equality conditions.
     *
     * @param array       $conditions      field => value, compared with =
     * @param string      $extraConditions Free-form SQL fragment, discouraged. It is now fully escaped (quotes
     *                                     included), so it can no longer break out of a string literal; a
     *                                     fragment containing quotes will fail instead of being executed.
     *                                     Use $createdBetween for the only filter the callers need.
     *                                     The function itself is live (inc/ajax/statistics.ajax.php).
     * @param array|null  $createdBetween  [start, end] as YYYY-MM-DD, filters on user.created_at (inclusive);
     *                                     an InvalidArgumentException is thrown on any other format
     *
     * @return array|int|string
     */
    public static function getUserListExtraConditions(
        $conditions = [],
        $order_by = [],
        $limit_from = false,
        $limit_to = false,
        $idCampus = null,
        $extraConditions = '',
        $getCount = false,
        $createdBetween = null
    ) {
        $return_array = [];
        $qb = $getCount
            ? Container::getEntityManager()->createQueryBuilder()->select('COUNT(user.id)')->from(User::class, 'user')
            : self::userRowsQueryBuilder(null, true);

        if (api_is_multiple_url_enabled()) {
            self::restrictUserQueryToUrl($qb, (int) ($idCampus ?: api_get_current_access_url_id()));
        }

        $qb->andWhere('user.status <> :anonymous')->setParameter('anonymous', ANONYMOUS);

        self::applyUserConditions($qb, $conditions);

        if (!empty($createdBetween)) {
            $createdBetween = array_values((array) $createdBetween);
            $start = (string) ($createdBetween[0] ?? '');
            $end = (string) ($createdBetween[1] ?? '');
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $start) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $end)) {
                throw new InvalidArgumentException('createdBetween expects two YYYY-MM-DD dates');
            }
            $qb
                ->andWhere('user.createdAt BETWEEN :createdStart AND :createdEnd')
                ->setParameter('createdStart', $start)
                ->setParameter('createdEnd', $end)
            ;
        }

        // Deprecated raw fragment: only "AND [user.]column = <integer>" terms are understood.
        $extraConditions = (string) $extraConditions;
        if ('' !== trim($extraConditions)) {
            $terms = preg_split('/\bAND\b/i', $extraConditions);
            if ('' !== trim((string) array_shift($terms))) {
                throw new InvalidArgumentException('Unsupported extra conditions');
            }
            foreach ($terms as $i => $term) {
                if (1 !== preg_match('/^\s*(?:user\.)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(\d+)\s*$/', $term, $matches)
                    || null === ($property = self::userColumnProperty($matches[1]))
                ) {
                    throw new InvalidArgumentException('Unsupported extra conditions');
                }
                $qb->andWhere('user.'.$property.' = :extra'.$i)->setParameter('extra'.$i, $matches[2]);
            }
        }

        if ($getCount) {
            return (string) $qb->getQuery()->getSingleScalarResult();
        }

        if (!empty($order_by) && count($order_by) > 0) {
            self::applyUserOrderBy($qb, $order_by);
        }

        if (is_numeric($limit_from) && is_numeric($limit_from)) {
            $qb->setFirstResult((int) $limit_from)->setMaxResults((int) $limit_to);
        }

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $result = self::withNumericKeys(self::toLegacyUserRow($row));
            $result['complete_name'] = api_get_person_name($result['firstname'], $result['lastname']);
            $return_array[] = $result;
        }

        return $return_array;
    }

    /**
     * Get a list of users of which the given conditions match with a LIKE '%cond%'.
     *
     * @param array  $conditions       a list of condition (exemple : status=>STUDENT)
     * @param array  $order_by         a list of fields on which sort
     * @param bool   $simple_like      Whether we want a simple LIKE 'abc' or a LIKE '%abc%'
     * @param string $condition        Whether we want the filters to be combined by AND or OR
     * @param array  $onlyThisUserList
     *
     * @return array an array with all users of the platform
     *
     * @todo optional course code parameter, optional sorting parameters...
     * @todo security filter order_by
     */
    public static function getUserListLike(
        $conditions = [],
        $order_by = [],
        $simple_like = false,
        $condition = 'AND',
        $onlyThisUserList = [],
        int $limit = 0,
        int $offset = 0
    ) {
        $return_array = [];
        $qb = self::userRowsQueryBuilder(['id', 'username', 'firstname', 'lastname', 'official_code', 'status']);

        if (api_get_multiple_access_url()) {
            self::restrictUserQueryToUrl($qb, (int) api_get_current_access_url_id());
        }

        // Only AND/OR can be glued between the filters.
        $condition = 'OR' === strtoupper(trim((string) $condition)) ? 'OR' : 'AND';
        $filters = [];
        foreach ($conditions as $field => $value) {
            // Field names are user columns, optionally "user."-qualified: never a free-form expression.
            if (1 !== preg_match('/^(?:user\.)?([A-Za-z_][A-Za-z0-9_]*)$/', (string) $field, $matches)
                || null === ($property = self::userColumnProperty($matches[1]))
            ) {
                continue;
            }
            $parameter = 'like'.count($filters);
            if ($simple_like) {
                $filters[] = 'user.'.$property.' LIKE :'.$parameter;
                $qb->setParameter($parameter, $value.'%');
            } elseif (in_array($matches[1], ['id', 'status'])) {
                $filters[] = 'user.'.$property.' = :'.$parameter;
                $qb->setParameter($parameter, (string) $value);
            } else {
                $filters[] = 'user.'.$property.' LIKE :'.$parameter;
                $qb->setParameter($parameter, '%'.$value.'%');
            }
        }
        if (!empty($filters)) {
            $qb->andWhere(implode(" $condition ", $filters));
        }

        if (!empty($onlyThisUserList)) {
            $qb->andWhere('user.id IN (:onlyThisUserList)')
                ->setParameter('onlyThisUserList', array_map('intval', $onlyThisUserList));
        }

        // Sort entries must look like "[user.]column [ASC|DESC]"; anything else is dropped.
        self::applyUserOrderBy($qb, (array) $order_by, false);

        if ($limit > 0) {
            $qb->setMaxResults($limit);
            if ($offset > 0) {
                $qb->setFirstResult($offset);
            }
        }

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $return_array[] = self::withNumericKeys(self::toLegacyUserRow($row));
        }

        return $return_array;
    }

    /**
     * Get user path from user ID (returns an array).
     * The return format is a complete path to a folder ending with "/"
     * In case the first level of subdirectory of users/ does not exist, the
     * function will attempt to create it. Probably not the right place to do it
     * but at least it avoids headaches in many other places.
     *
     * @param int    $id   User ID
     * @param string $type Type of path to return (can be 'system', 'web', 'last')
     *
     * @return string User folder path (i.e. /var/www/chamilo/app/upload/users/1/1/)
     */
    public static function getUserPathById($id, $type)
    {
        $id = (int) $id;
        if (!$id) {
            return null;
        }

        $userPath = "users/$id/";
        if (api_get_setting('split_users_upload_directory') === 'true') {
            $userPath = 'users/'.substr((string) $id, 0, 1).'/'.$id.'/';
            // In exceptional cases, on some portals, the intermediate base user
            // directory might not have been created. Make sure it is before
            // going further.

            $rootPath = api_get_path(SYS_PATH).'../app/upload/users/'.substr((string) $id, 0, 1);
            if (!is_dir($rootPath)) {
                $perm = api_get_permissions_for_new_directories();
                try {
                    mkdir($rootPath, $perm);
                } catch (Exception $e) {
                    error_log($e->getMessage());
                }
            }
        }
        switch ($type) {
            case 'system': // Base: absolute system path.
                $userPath = api_get_path(SYS_PATH).'../app/upload/'.$userPath;
                break;
            case 'web': // Base: absolute web path.
                $userPath = api_get_path(WEB_PATH).'../app/upload/'.$userPath;
                break;
            case 'last': // Only the last part starting with users/
                break;
        }

        return $userPath;
    }

    /**
     * Gets the current user image.
     *
     * @param int    $userId
     * @param int    $size        it can be USER_IMAGE_SIZE_SMALL,
     *                            USER_IMAGE_SIZE_MEDIUM, USER_IMAGE_SIZE_BIG or  USER_IMAGE_SIZE_ORIGINAL
     * @param bool   $addRandomId
     * @param array  $userInfo    to avoid query the DB
     *
     * @todo add gravatar support
     * @todo replace $userId with User entity
     *
     * @return string
     */
    public static function getUserPicture(
        $userId,
        int $size = USER_IMAGE_SIZE_MEDIUM,
        $addRandomId = true,
        $userInfo = []
    ) {
        $user = api_get_user_entity($userId);
        $illustrationRepo = Container::getIllustrationRepository();

        switch ($size) {
            case USER_IMAGE_SIZE_SMALL:
                $width = 32;
                break;
            case USER_IMAGE_SIZE_MEDIUM:
                $width = 64;
                break;
            case USER_IMAGE_SIZE_BIG:
                $width = 128;
                break;
            case USER_IMAGE_SIZE_ORIGINAL:
            default:
                $width = 0;
                break;
        }

        $url = $illustrationRepo->getIllustrationUrl($user);
        $params = [];
        if (!empty($width)) {
            $params['w'] = $width;
        }

        if ($addRandomId) {
            $params['rand'] = uniqid('u_', true);
        }

        $paramsToString = '';
        if (!empty($params)) {
            $paramsToString = '?'.http_build_query($params);
        }

        return $url.$paramsToString;

        /*
        // Make sure userInfo is defined. Otherwise, define it!
        if (empty($userInfo) || !is_array($userInfo) || 0 == count($userInfo)) {
            if (empty($user_id)) {
                return '';
            } else {
                $userInfo = api_get_user_info($user_id);
            }
        }

        $imageWebPath = self::get_user_picture_path_by_id(
            $user_id,
            'web',
            $userInfo
        );
        $pictureWebFile = $imageWebPath['file'];
        $pictureWebDir = $imageWebPath['dir'];

        $pictureAnonymousSize = '128';
        $gravatarSize = 22;
        $realSizeName = 'small_';

        switch ($size) {
            case USER_IMAGE_SIZE_SMALL:
                $pictureAnonymousSize = '32';
                $realSizeName = 'small_';
                $gravatarSize = 32;
                break;
            case USER_IMAGE_SIZE_MEDIUM:
                $pictureAnonymousSize = '64';
                $realSizeName = 'medium_';
                $gravatarSize = 64;
                break;
            case USER_IMAGE_SIZE_ORIGINAL:
                $pictureAnonymousSize = '128';
                $realSizeName = '';
                $gravatarSize = 128;
                break;
            case USER_IMAGE_SIZE_BIG:
                $pictureAnonymousSize = '128';
                $realSizeName = 'big_';
                $gravatarSize = 128;
                break;
        }

        $gravatarEnabled = api_get_setting('gravatar_enabled');
        $anonymousPath = Display::returnIconPath('unknown.png', $pictureAnonymousSize);
        if ('unknown.jpg' == $pictureWebFile || empty($pictureWebFile)) {
            if ('true' === $gravatarEnabled) {
                $file = self::getGravatar(
                    $imageWebPath['email'],
                    $gravatarSize,
                    api_get_setting('gravatar_type')
                );

                if ($addRandomId) {
                    $file .= '&rand='.uniqid();
                }

                return $file;
            }

            return $anonymousPath;
        }

        if ($addRandomId) {
            $picture .= '?rand='.uniqid();
        }

        return $picture;*/
    }

    /**
     * Creates new user photos in various sizes of a user, or deletes user photos.
     * Note: This method relies on configuration setting from main/inc/conf/profile.conf.php.
     *
     * @param int    $user_id the user internal identification number
     * @param string $file    The common file name for the newly created photos.
     *                        It will be checked and modified for compatibility with the file system.
     *                        If full name is provided, path component is ignored.
     *                        If an empty name is provided, then old user photos are deleted only,
     *
     * @see     UserManager::delete_user_picture() as the prefered way for deletion.
     *
     * @param string $source_file    the full system name of the image from which user photos will be created
     * @param string $cropParameters Optional string that contents "x,y,width,height" of a cropped image format
     *
     * @return bool Returns the resulting common file name of created images which usually should be stored in database.
     *              When deletion is requested returns empty string.
     *              In case of internal error or negative validation returns FALSE.
     */
    public static function update_user_picture($userId, UploadedFile $file, string $crop = '')
    {
        if (empty($userId) || empty($file)) {
            return false;
        }

        $repo = Container::getUserRepository();
        $user = $repo->find($userId);
        if ($user) {
            $repoIllustration = Container::getIllustrationRepository();
            $repoIllustration->addIllustration($user, $user, $file, $crop);
        }
    }

    /**
     * Deletes user photos.
     *
     * @param int $userId the user internal identification number
     *
     * @return mixed returns empty string on success, FALSE on error
     */
    public static function deleteUserPicture($userId)
    {
        $repo = Container::getUserRepository();
        $user = $repo->find($userId);
        if ($user) {
            $illustrationRepo = Container::getIllustrationRepository();
            $illustrationRepo->deleteIllustration($user);
        }
    }

    /**
     * Remove a user production.
     *
     * @param int    $user_id    User id
     * @param string $production The production to remove
     *
     * @return bool
     */
    public static function remove_user_production($user_id, $production)
    {
        throw new Exception('remove_user_production');
        /*$production_path = self::get_user_picture_path_by_id($user_id, 'system');
        $production_file = $production_path['dir'].$production;
        if (is_file($production_file)) {
            unlink($production_file);

            return true;
        }

        return false;*/
    }

    /**
     * Update an extra field value for a given user.
     *
     * @param int    $userId   User ID
     * @param string $variable Field variable name
     * @param string $value    Field value
     *
     * @return bool true if field updated, false otherwise
     */
    public static function update_extra_field_value($userId, $variable, $value = '')
    {
        $extraFieldValue = new ExtraFieldValue('user');
        $params = [
            'item_id' => $userId,
            'variable' => $variable,
            'field_value' => $value,
        ];

        return $extraFieldValue->save($params);
    }

    /**
     * Get an array of extra fields with field details (type, default value and options).
     *
     * @param    int    Offset (from which row)
     * @param    int    Number of items
     * @param    int    Column on which sorting is made
     * @param    string    Sorting direction
     * @param    bool    Optional. Whether we get all the fields or just the visible ones
     * @param    int        Optional. Whether we get all the fields with field_filter 1 or 0 or everything
     *
     * @return array Extra fields details (e.g. $list[2]['type'], $list[4]['options'][2]['title']
     */
    public static function get_extra_fields(
        $from = 0,
        $number_of_items = 0,
        $column = 5,
        $direction = 'ASC',
        $all_visibility = true,
        $field_filter = null
    ) {
        $fields = [];
        // Sort columns, by index (id, variable, value_type, display_text, default_value, field_order, filter).
        $columns = ['id', 'variable', 'valueType', 'displayText', 'defaultValue', 'fieldOrder', 'filter'];
        $column = (int) $column;
        $sort_direction = 'ASC';
        if ($direction && in_array(strtoupper($direction), ['ASC', 'DESC'])) {
            $sort_direction = strtoupper($direction);
        }
        $em = Container::getEntityManager();
        $qb = $em->createQueryBuilder()
            ->select(
                'f.id AS id',
                'f.variable AS variable',
                'f.valueType AS value_type',
                'f.displayText AS display_text',
                'f.defaultValue AS default_value',
                'f.fieldOrder AS field_order',
                'f.visibleToSelf AS visible_to_self',
                'f.changeable AS changeable',
                'f.filter AS filter'
            )
            ->from(EntityExtraField::class, 'f')
            ->where('f.itemType = :itemType')
            ->setParameter('itemType', EntityExtraField::USER_FIELD_TYPE)
            ->orderBy('f.'.$columns[$column], $sort_direction)
        ;
        if (!$all_visibility) {
            $qb->andWhere('f.visibleToSelf = 1');
        }
        if (!is_null($field_filter)) {
            $qb->andWhere('f.filter = :filter')->setParameter('filter', (int) $field_filter);
        }
        if (0 != $number_of_items) {
            $qb->setFirstResult(max(0, (int) $from))->setMaxResults((int) $number_of_items);
        }
        foreach ($qb->getQuery()->getArrayResult() as $rowf) {
            $fields[$rowf['id']] = [
                0 => $rowf['id'],
                1 => $rowf['variable'],
                2 => $rowf['value_type'],
                3 => empty($rowf['display_text']) ? '' : $rowf['display_text'],
                4 => $rowf['default_value'],
                5 => $rowf['field_order'],
                6 => null === $rowf['visible_to_self'] ? null : (int) $rowf['visible_to_self'],
                7 => null === $rowf['changeable'] ? null : (int) $rowf['changeable'],
                8 => null === $rowf['filter'] ? null : (int) $rowf['filter'],
                9 => [],
                10 => '<a name="'.$rowf['id'].'"></a>',
            ];

            $options = $em->createQueryBuilder()
                ->select('o.id AS id', 'o.value AS option_value', 'o.displayText AS display_text', 'o.optionOrder AS option_order')
                ->from(ExtraFieldOptions::class, 'o')
                ->where('o.field = :fieldId')
                ->setParameter('fieldId', (int) $rowf['id'])
                ->orderBy('o.optionOrder', 'ASC')
                ->getQuery()
                ->getArrayResult()
            ;
            foreach ($options as $rowo) {
                $fields[$rowf['id']][9][$rowo['id']] = [
                    0 => $rowo['id'],
                    1 => $rowo['option_value'],
                    2 => empty($rowo['display_text']) ? '' : $rowo['display_text'],
                    3 => $rowo['option_order'],
                ];
            }
        }

        return $fields;
    }

    /**
     * Creates a new extra field.
     *
     * @param string $variable    Field's internal variable name
     * @param int    $fieldType   Field's type
     * @param string $displayText Field's language var name
     * @param string $default     Field's default value
     *
     * @return int
     */
    public static function create_extra_field(
        $variable,
        $valueType,
        $displayText,
        $default
    ) {
        $extraField = new ExtraField('user');
        $params = [
            'variable' => $variable,
            'value_type' => $valueType,
            'display_text' => $displayText,
            'default_value' => $default,
        ];

        return $extraField->save($params);
    }

    /**
     * Check if a field is available.
     *
     * @param string $variable
     *
     * @return bool
     */
    public static function is_extra_field_available($variable)
    {
        $extraField = new ExtraField('user');
        $data = $extraField->get_handler_field_info_by_field_variable($variable);

        return !empty($data) ? true : false;
    }

    /**
     * Gets user extra fields data.
     *
     * @param    int    User ID
     * @param    bool    Whether to prefix the fields indexes with "extra_" (might be used by formvalidator)
     * @param    bool    Whether to return invisible fields as well
     * @param    bool    Whether to split multiple-selection fields or not
     *
     * @return array Array of fields => value for the given user
     */
    public static function get_extra_user_data(
        $user_id,
        $prefix = false,
        $allVisibility = true,
        $splitMultiple = false,
        $fieldFilter = null
    ) {
        $user_id = (int) $user_id;

        if (empty($user_id)) {
            return [];
        }

        $extra_data = [];
        $em = Container::getEntityManager();
        $qb = $em->createQueryBuilder()
            ->select('f.id AS id', 'f.variable AS fvar', 'f.valueType AS type', 'f.defaultValue AS fval_df')
            ->from(EntityExtraField::class, 'f')
            ->where('f.itemType = :itemType')
            ->setParameter('itemType', EntityExtraField::USER_FIELD_TYPE)
            ->orderBy('f.fieldOrder', 'ASC')
        ;

        if (!$allVisibility) {
            $qb->andWhere('f.visibleToSelf = 1');
        }
        if (isset($fieldFilter)) {
            $qb->andWhere('f.filter = :filter')->setParameter('filter', (int) $fieldFilter);
        }

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            if (self::USER_FIELD_TYPE_TAG == $row['type']) {
                $tags = self::get_user_tags_to_string($user_id, $row['id'], false);
                $extra_data['extra_'.$row['fvar']] = $tags;
            } else {
                $values = $em->createQueryBuilder()
                    ->select('v.fieldValue AS fval')
                    ->from(EntityExtraFieldValues::class, 'v')
                    ->where('v.field = :fieldId')
                    ->andWhere('v.itemId = :userId')
                    ->setParameter('fieldId', (int) $row['id'])
                    ->setParameter('userId', $user_id)
                    ->setMaxResults(1)
                    ->getQuery()
                    ->getArrayResult()
                ;

                if (!empty($values)) {
                    $fval = $values[0]['fval'];
                    if (self::USER_FIELD_TYPE_SELECT_MULTIPLE == $row['type']) {
                        $fval = explode(';', $values[0]['fval']);
                    }
                } else {
                    // get default value
                    $fval = $row['fval_df'];
                }
                // We get here (and fill the $extra_data array) even if there
                // is no user with data (we fill it with default values)
                if ($prefix) {
                    if (self::USER_FIELD_TYPE_RADIO == $row['type']) {
                        $extra_data['extra_'.$row['fvar']]['extra_'.$row['fvar']] = $fval;
                    } else {
                        $extra_data['extra_'.$row['fvar']] = $fval;
                    }
                } else {
                    if (self::USER_FIELD_TYPE_RADIO == $row['type']) {
                        $extra_data['extra_'.$row['fvar']]['extra_'.$row['fvar']] = $fval;
                    } else {
                        $extra_data[$row['fvar']] = $fval;
                    }
                }
            }
        }

        return $extra_data;
    }

    /** Get extra user data by field.
     * @param int    user ID
     * @param string the internal variable name of the field
     *
     * @return array with extra data info of a user i.e array('field_variable'=>'value');
     */
    public static function get_extra_user_data_by_field(
        $user_id,
        $field_variable,
        $prefix = false,
        $all_visibility = true,
        $splitmultiple = false
    ) {
        $user_id = (int) $user_id;

        if (empty($user_id)) {
            return [];
        }

        $extra_data = [];
        $em = Container::getEntityManager();
        $qb = $em->createQueryBuilder()
            ->select('f.id AS id', 'f.variable AS fvar', 'f.valueType AS type')
            ->from(EntityExtraField::class, 'f')
            ->where('f.variable = :variable')
            ->andWhere('f.itemType = :itemType')
            ->setParameter('variable', (string) $field_variable)
            ->setParameter('itemType', EntityExtraField::USER_FIELD_TYPE)
            ->orderBy('f.fieldOrder', 'ASC')
        ;

        if (!$all_visibility) {
            $qb->andWhere('f.visibleToSelf = 1');
        }

        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $values = $em->createQueryBuilder()
                ->select('v.fieldValue AS fval')
                ->from(EntityExtraFieldValues::class, 'v')
                ->innerJoin('v.field', 'f')
                ->where('f.itemType = :itemType')
                ->andWhere('f.id = :fieldId')
                ->andWhere('v.itemId = :userId')
                ->setParameter('itemType', EntityExtraField::USER_FIELD_TYPE)
                ->setParameter('fieldId', (int) $row['id'])
                ->setParameter('userId', $user_id)
                ->setMaxResults(1)
                ->getQuery()
                ->getArrayResult()
            ;
            $fval = '';
            if (!empty($values)) {
                $fval = $values[0]['fval'];
                if (self::USER_FIELD_TYPE_SELECT_MULTIPLE == $row['type']) {
                    $fval = explode(';', $values[0]['fval']);
                }
            }
            if ($prefix) {
                $extra_data['extra_'.$row['fvar']] = $fval;
            } else {
                $extra_data[$row['fvar']] = $fval;
            }
        }

        return $extra_data;
    }

    /**
     * Get the extra field information for a certain field (the options as well).
     *
     * @param int $variable The name of the field we want to know everything about
     *
     * @return array Array containing all the information about the extra profile field
     *               (first level of array contains field details, then 'options' sub-array contains options details,
     *               as returned by the database)
     *
     * @author Julio Montoya
     *
     * @since v1.8.6
     */
    public static function get_extra_field_information_by_name($variable)
    {
        $extraField = new ExtraField('user');

        return $extraField->get_handler_field_info_by_field_variable($variable);
    }

    /**
     * Get the extra field information for user tag (the options as well).
     *
     * @param int $variable The name of the field we want to know everything about
     *
     * @return array Array containing all the information about the extra profile field
     *               (first level of array contains field details, then 'options' sub-array contains options details,
     *               as returned by the database)
     *
     * @author José Loguercio
     *
     * @since v1.11.0
     */
    public static function get_extra_field_tags_information_by_name($variable)
    {
        $extraField = new ExtraField('user');

        return $extraField->get_handler_field_info_by_tags($variable);
    }

    /**
     * Get all the extra field information of a certain field (also the options).
     *
     * @param int $fieldId the ID of the field we want to know everything of
     *
     * @return array $return containing all th information about the extra profile field
     *
     * @author Julio Montoya
     *
     * @deprecated
     * @since v1.8.6
     */
    public static function get_extra_field_information($fieldId)
    {
        $extraField = new ExtraField('user');

        return $extraField->getFieldInfoByFieldId($fieldId);
    }

    /**
     * Get extra user data by value.
     *
     * @param string $variable       the internal variable name of the field
     * @param string $value          the internal value of the field
     * @param bool   $all_visibility
     *
     * @return array with extra data info of a user i.e array('field_variable'=>'value');
     */
    public static function get_extra_user_data_by_value($variable, $value, $all_visibility = true)
    {
        $extraFieldValue = new ExtraFieldValue('user');
        $extraField = new ExtraField('user');

        $info = $extraField->get_handler_field_info_by_field_variable($variable);

        if (false === $info) {
            return [];
        }

        $data = $extraFieldValue->get_item_id_from_field_variable_and_field_value(
            $variable,
            $value,
            false,
            false,
            true
        );

        $result = [];
        if (!empty($data)) {
            foreach ($data as $item) {
                $result[] = $item['item_id'];
            }
        }

        return $result;
    }

    /**
     * Get extra user data by tags value.
     *
     * @param int    $fieldId the ID of the field we want to know everything of
     * @param string $tag     the tag name for search
     *
     * @return array with extra data info of a user
     *
     * @author José Loguercio
     *
     * @since v1.11.0
     */
    public static function get_extra_user_data_by_tags($fieldId, $tag)
    {
        $extraField = new ExtraField('user');
        $result = $extraField->getAllUserPerTag($fieldId, $tag);
        $array = [];
        foreach ($result as $index => $user) {
            $array[] = $user['user_id'];
        }

        return $array;
    }

    /**
     * Get extra user data by field variable.
     *
     * @param string $variable field variable
     *
     * @return array data
     */
    public static function get_extra_user_data_by_field_variable($variable)
    {
        $extraInfo = self::get_extra_field_information_by_name($variable);
        $field_id = (int) $extraInfo['id'];

        $extraField = new ExtraFieldValue('user');
        $data = $extraField->getValuesByFieldId($field_id);

        if (!empty($data)) {
            foreach ($data as $row) {
                $user_id = $row['item_id'];
                $data[$user_id] = $row;
            }
        }

        return $data;
    }

    /**
     * Get extra user data tags by field variable.
     *
     * @param string $variable field variable
     *
     * @return array
     */
    public static function get_extra_user_data_for_tags($variable)
    {
        $data = self::get_extra_field_tags_information_by_name($variable);

        return $data;
    }

    /**
     * Gives a list of [session_category][session_id] for the current user.
     *
     * @param int  $user_id
     * @param bool $is_time_over                 whether to fill the first element or not
     *                                           (to give space for courses out of categories)
     * @param bool $ignore_visibility_for_admins optional true if limit time from session is over, false otherwise
     * @param bool $ignoreTimeLimit              ignore time start/end
     * @param bool $getCount
     *
     * @return array list of statuses [session_category][session_id]
     *
     * @todo ensure multiple access urls are managed correctly
     */
    public static function get_sessions_by_category(
        $user_id,
        $is_time_over = true,
        $ignore_visibility_for_admins = false,
        $ignoreTimeLimit = false,
        $getCount = false
    ) {
        $user_id = (int) $user_id;

        if (empty($user_id)) {
            return [];
        }

        // Get the list of sessions per user
        $now = new DateTime('now', new DateTimeZone('UTC'));

        // LEFT JOIN is used for session_rel_course_rel_user because an inner
        // join would not catch session-courses where the user is general
        // session coach but which do not have students nor coaches registered
        $dqlSelect = ' DISTINCT s.id ';

        if (!$getCount) {
            $dqlSelect = " DISTINCT
                s.id,
                s.title,
                s.accessStartDate AS access_start_date,
                s.accessEndDate AS access_end_date,
                s.duration,
                sc.id AS session_category_id,
                sc.title AS session_category_title,
                sc.dateStart AS session_category_date_start,
                sc.dateEnd AS session_category_date_end,
                s.coachAccessStartDate AS coach_access_start_date,
                s.coachAccessEndDate AS coach_access_end_date,
                CASE WHEN s.accessEndDate IS NULL THEN 1 ELSE 0 END HIDDEN _isFieldNull
                , s.position AS position
            ";
        }

        // A single OR operation on scu.user = :user OR s.generalCoach = :user
        // is awfully inefficient for large sets of data (1m25s for 58K
        // sessions, BT#14115) but executing a similar query twice and grouping
        // the results afterwards in PHP takes about 1/1000th of the time
        // (0.1s + 0.0s) for the same set of data, so we do it this way...
        $dqlStudent = "SELECT $dqlSelect
            FROM Chamilo\CoreBundle\Entity\Session AS s
            LEFT JOIN Chamilo\CoreBundle\Entity\SessionRelCourseRelUser AS scu WITH scu.session = s
            INNER JOIN Chamilo\CoreBundle\Entity\AccessUrlRelSession AS url WITH url.session = s.id
            LEFT JOIN Chamilo\CoreBundle\Entity\SessionCategory AS sc WITH s.category = sc
            WHERE scu.user = :user AND url.url = :url ";
        $dqlCoach = "SELECT $dqlSelect
            FROM Chamilo\CoreBundle\Entity\Session AS s
            INNER JOIN Chamilo\CoreBundle\Entity\AccessUrlRelSession AS url WITH url.session = s.id
            LEFT JOIN Chamilo\CoreBundle\Entity\SessionCategory AS sc WITH s.category = sc
            INNER JOIN Chamilo\CoreBundle\Entity\SessionRelUser AS su WITH su.session = s
            WHERE (su.user = :user AND su.relationType = ".SessionEntity::GENERAL_COACH.") AND url.url = :url ";

        // Default order
        $order = 'ORDER BY sc.title, s.title';

        // Order by date if showing all sessions
        $showAllSessions = ('true' === api_get_setting('session.show_all_sessions_on_my_course_page'));
        if ($showAllSessions) {
            $order = 'ORDER BY s.accessStartDate';
        }

        // Order by position
        if ('true' === api_get_setting('session.session_list_order')) {
            $order = 'ORDER BY s.position';
        }

        // Order by dates according to settings
        $orderBySettings = api_get_setting('session.my_courses_session_order', true);
        if (!empty($orderBySettings) && isset($orderBySettings['field']) && isset($orderBySettings['order'])) {
            $field = $orderBySettings['field'];
            $orderSetting = $orderBySettings['order'];
            switch ($field) {
                case 'start_date':
                    $order = " ORDER BY s.accessStartDate $orderSetting";
                    break;
                case 'end_date':
                    $order = " ORDER BY s.accessEndDate $orderSetting ";
                    if ('asc' == $orderSetting) {
                        // Put null values at the end
                        // https://stackoverflow.com/questions/12652034/how-can-i-order-by-null-in-dql
                        $order = ' ORDER BY _isFieldNull asc, s.accessEndDate asc';
                    }
                    break;
                case 'name':
                case 'title':
                    $order = " ORDER BY s.title $orderSetting ";
                    break;
            }
        }

        if (!$getCount) {
            $dqlStudent .= $order;
            $dqlCoach .= $order;
        }

        $accessUrlId = api_get_current_access_url_id();
        $dqlStudent = Database::getManager()
            ->createQuery($dqlStudent)
            ->setParameters(
                ['user' => $user_id, 'url' => $accessUrlId]
            )
        ;
        $dqlCoach = Database::getManager()
            ->createQuery($dqlCoach)
            ->setParameters(
                ['user' => $user_id, 'url' => $accessUrlId]
            )
        ;

        if ($getCount) {
            // A session where the user is both student and coach counts once.
            return count(array_unique(array_merge(
                $dqlStudent->getSingleColumnResult(),
                $dqlCoach->getSingleColumnResult()
            )));
        }

        $sessionDataStudent = $dqlStudent->getResult();
        $sessionDataCoach = $dqlCoach->getResult();

        $sessionData = [];
        // First fill $sessionData with student sessions
        if (!empty($sessionDataStudent)) {
            foreach ($sessionDataStudent as $row) {
                $sessionData[$row['id']] = $row;
            }
        }
        // Overwrite session data of the user as a student with session data
        // of the user as a coach.
        // There shouldn't be such duplicate rows, but just in case...
        if (!empty($sessionDataCoach)) {
            foreach ($sessionDataCoach as $row) {
                $sessionData[$row['id']] = $row;
            }
        }

        $collapsable = ('true' === api_get_setting('session.allow_user_session_collapsable'));



        $extraField = new ExtraFieldValue('session');
        $collapsableLink = api_get_path(WEB_PATH).'user_portal.php?action=collapse_session';

        if (empty($sessionData)) {
            return [];
        }
        $categories = [];
        foreach ($sessionData as $row) {
            $session_id = $row['id'];
            $coachList = SessionManager::getCoachesBySession($session_id);
            $categoryStart = $row['session_category_date_start'] ? $row['session_category_date_start']->format('Y-m-d') : '';
            $categoryEnd = $row['session_category_date_end'] ? $row['session_category_date_end']->format('Y-m-d') : '';
            $courseList = self::get_courses_list_by_session($user_id, $session_id);
            $daysLeft = SessionManager::getDayLeftInSession($row, $user_id);

            // User portal filters:
            if (false === $ignoreTimeLimit) {
                if ($is_time_over) {
                    // History
                    if ($row['duration']) {
                        if ($daysLeft >= 0) {
                            continue;
                        }
                    } else {
                        if (empty($row['access_end_date'])) {
                            continue;
                        } else {
                            if ($row['access_end_date'] > $now) {
                                continue;
                            }
                        }
                    }
                } else {
                    // Current user portal
                    $isGeneralCoach = api_get_session_entity($row['id'])->hasUserAsGeneralCoach(api_get_user_entity($user_id));
                    $isCoachOfCourse = in_array($user_id, $coachList);

                    if (api_is_platform_admin() || $isGeneralCoach || $isCoachOfCourse) {
                        // Teachers can access the session depending in the access_coach date
                    } else {
                        if ($row['duration']) {
                            if ($daysLeft <= 0) {
                                continue;
                            }
                        } else {
                            if (isset($row['access_end_date']) &&
                                !empty($row['access_end_date'])
                            ) {
                                if ($row['access_end_date'] <= $now) {
                                    continue;
                                }
                            }
                        }
                    }
                }
            }

            $visibility = api_get_session_visibility(
                $session_id,
                null,
                $ignore_visibility_for_admins
            );

            if (SESSION_VISIBLE != $visibility) {
                // Course Coach session visibility.
                $blockedCourseCount = 0;
                $closedVisibilityList = [
                    COURSE_VISIBILITY_CLOSED,
                    COURSE_VISIBILITY_HIDDEN,
                ];

                foreach ($courseList as $course) {
                    // Checking session visibility
                    $sessionCourseVisibility = api_get_session_visibility(
                        $session_id,
                        $course['real_id'],
                        $ignore_visibility_for_admins
                    );

                    $courseIsVisible = !in_array($course['visibility'], $closedVisibilityList);
                    if (false === $courseIsVisible || SESSION_INVISIBLE == $sessionCourseVisibility) {
                        $blockedCourseCount++;
                    }
                }

                // If all courses are blocked then no show in the list.
                if ($blockedCourseCount === count($courseList)) {
                    $visibility = SESSION_INVISIBLE;
                } else {
                    $visibility = $sessionCourseVisibility;
                }
            }

            switch ($visibility) {
                case SESSION_VISIBLE_READ_ONLY:
                case SESSION_VISIBLE:
                case SESSION_AVAILABLE:
                    break;
                case SESSION_INVISIBLE:
                    if (false === $ignore_visibility_for_admins) {
                        continue 2;
                    }
            }

            $collapsed = '';
            $collapsedAction = '';
            if ($collapsable) {
                $collapsableData = SessionManager::getCollapsableData(
                    $user_id,
                    $session_id,
                    $extraField,
                    $collapsableLink
                );
                $collapsed = $collapsableData['collapsed'];
                $collapsedAction = $collapsableData['collapsable_link'];
            }

            // The category entry is only created for a session that is actually listed, so no entry is left
            // without its 'sessions' key (callers read $category['sessions'] unguarded).
            $categories[$row['session_category_id']]['session_category'] = [
                'id' => $row['session_category_id'],
                'name' => $row['session_category_title'],
                'date_start' => $categoryStart,
                'date_end' => $categoryEnd,
            ];
            $categories[$row['session_category_id']]['sessions'][] = [
                'session_name' => $row['title'],
                'session_id' => $row['id'],
                'access_start_date' => $row['access_start_date'] ? $row['access_start_date']->format('Y-m-d H:i:s') : null,
                'access_end_date' => $row['access_end_date'] ? $row['access_end_date']->format('Y-m-d H:i:s') : null,
                'coach_access_start_date' => $row['coach_access_start_date'] ? $row['coach_access_start_date']->format('Y-m-d H:i:s') : null,
                'coach_access_end_date' => $row['coach_access_end_date'] ? $row['coach_access_end_date']->format('Y-m-d H:i:s') : null,
                'courses' => $courseList,
                'collapsed' => $collapsed,
                'collapsable_link' => $collapsedAction,
                'duration' => $row['duration'],
            ];
        }

        return $categories;
    }

    /**
     * Gives a list of [session_id-course_code] => [status] for the current user.
     *
     * @param  int  $user_id
     * @param  int  $sessionLimit
     *
     * @return array list of statuses (session_id-course_code => status)
     *
     * @throws Exception
     */
    public static function get_personal_session_course_list($user_id, $sessionLimit = null)
    {
        $em = Container::getEntityManager();

        $user_id = (int) $user_id;

        if (empty($user_id)) {
            return [];
        }

        $sessionRepo = Container::getSessionRepository();

        $user = api_get_user_entity($user_id);
        $url = null;
        $formattedUserName = Container::$container->get(NameConventionHelper::class)->getPersonName($user);

        // We filter the courses from the URL (MultiURL)
        $access_url_id = -1;
        $courseUrlFilter = false;

        if (api_get_multiple_access_url()) {
            $access_url_id = api_get_current_access_url_id();
            if (-1 != $access_url_id) {
                $url = api_get_url_entity($access_url_id);
                $courseUrlFilter = true;
            }
        }

        // Courses in which we subscribed out of any session
        $qb = $em->createQueryBuilder()
            ->select(
                'course.code AS code',
                'cru.status AS course_rel_status',
                'cru.sort AS sort',
                'cru.userCourseCat AS user_course_cat'
            )
            ->from(CourseRelUser::class, 'cru')
            ->leftJoin('cru.course', 'course')
            ->where('cru.user = :userId')
            ->andWhere('cru.relationType <> :rrhh')
            ->setParameter('userId', $user_id)
            ->setParameter('rrhh', COURSE_RELATION_TYPE_RRHH)
            ->orderBy('cru.sort', 'ASC')
            ->addOrderBy('course.title', 'ASC')
        ;
        if ($courseUrlFilter) {
            $qb
                ->leftJoin(AccessUrlRelCourse::class, 'url_rel_course', 'WITH', 'url_rel_course.course = course')
                ->andWhere('IDENTITY(url_rel_course.url) = :accessUrlId')
                ->setParameter('accessUrlId', (int) $access_url_id)
            ;
        }

        $personal_course_list = [];
        foreach ($qb->getQuery()->getArrayResult() as $result_row) {
            $course_info = api_get_course_info($result_row['code']);
            $result_row['course_info'] = $course_info;
            $personal_course_list[] = $result_row;
        }

        $coachSessionIds = [];
        // Getting sessions that are related to a coach in the session_rel_course_rel_user table
        if (api_is_allowed_to_create_course()) {
            $sessionListFromCourseCoach = $em->createQueryBuilder()
                ->select('DISTINCT IDENTITY(scru.session) AS session_id')
                ->from(SessionRelCourseRelUser::class, 'scru')
                ->where('scru.user = :userId')
                ->andWhere('scru.status = :courseCoach')
                ->setParameter('userId', $user_id)
                ->setParameter('courseCoach', SessionEntity::COURSE_COACH)
                ->getQuery()
                ->getSingleColumnResult()
            ;
            if (!empty($sessionListFromCourseCoach)) {
                $coachSessionIds = array_map('intval', $sessionListFromCourseCoach);
            }
        }

        // Get the list of sessions where the user is subscribed
        // This is divided into two different queries
        $sessions = [];
        if (!empty($sessionLimit)) {
            $sessionLimit = (int) $sessionLimit;
        }

        $qb = $em->createQueryBuilder()
            ->select(
                'DISTINCT s.id AS id',
                's.title AS title',
                'su.accessStartDate AS access_start_date',
                'su.accessEndDate AS access_end_date'
            )
            ->from(SessionRelUser::class, 'su')
            ->innerJoin('su.session', 's')
            ->where('(su.user = :userId AND su.relationType = :student)'.(!empty($coachSessionIds) ? ' OR s.id IN (:coachSessionIds)' : ''))
            ->setParameter('userId', $user_id)
            ->setParameter('student', SessionEntity::STUDENT)
            ->orderBy('su.accessStartDate', 'ASC')
            ->addOrderBy('su.accessEndDate', 'ASC')
            ->addOrderBy('s.title', 'ASC')
        ;
        if (!empty($coachSessionIds)) {
            $qb->setParameter('coachSessionIds', $coachSessionIds);
        }
        if (!empty($sessionLimit)) {
            $qb->setMaxResults($sessionLimit);
        }
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $row['access_start_date'] = $row['access_start_date']?->format('Y-m-d H:i:s');
            $row['access_end_date'] = $row['access_end_date']?->format('Y-m-d H:i:s');
            $sessions[$row['id']] = $row;
        }

        $qb = $em->createQueryBuilder()
            ->select(
                'DISTINCT s.id AS id',
                's.title AS title',
                's.accessStartDate AS access_start_date',
                's.accessEndDate AS access_end_date'
            )
            ->from(SessionRelUser::class, 'sru')
            ->innerJoin('sru.session', 's')
            ->where('(sru.user = :userId AND sru.relationType = :generalCoach)'.(!empty($coachSessionIds) ? ' OR s.id IN (:coachSessionIds)' : ''))
            ->setParameter('userId', $user_id)
            ->setParameter('generalCoach', SessionEntity::GENERAL_COACH)
            ->orderBy('s.accessStartDate', 'ASC')
            ->addOrderBy('s.accessEndDate', 'ASC')
            ->addOrderBy('s.title', 'ASC')
        ;
        if (!empty($coachSessionIds)) {
            $qb->setParameter('coachSessionIds', $coachSessionIds);
        }
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $row['access_start_date'] = $row['access_start_date']?->format('Y-m-d H:i:s');
            $row['access_end_date'] = $row['access_end_date']?->format('Y-m-d H:i:s');
            if (empty($sessions[$row['id']])) {
                $sessions[$row['id']] = $row;
            }
        }

        if (api_is_allowed_to_create_course()) {
            foreach ($sessions as $enreg) {
                $session_id = $enreg['id'];
                $session_visibility = api_get_session_visibility($session_id);
                $session = api_get_session_entity($session_id);

                if (SESSION_INVISIBLE == $session_visibility) {
                    continue;
                }

                $coursesAsGeneralCoach = $sessionRepo->getSessionCoursesByStatusInUserSubscription(
                    $user,
                    $session,
                    SessionEntity::GENERAL_COACH,
                    $url
                );
                $coursesAsCourseCoach = $sessionRepo->getSessionCoursesByStatusInCourseSubscription(
                    $user,
                    $session,
                    SessionEntity::COURSE_COACH,
                    $url
                );

                $sessionRelCourses = array_merge($coursesAsGeneralCoach, $coursesAsCourseCoach);

                // MultiURL: ensure courses are filtered by access_url_rel_course (same behavior as legacy SQL above)
                if (api_get_multiple_access_url() && -1 != $access_url_id && !empty($sessionRelCourses)) {
                    $courseIds = [];
                    foreach ($sessionRelCourses as $src) {
                        $courseIds[] = (int) $src->getCourse()->getId();
                    }
                    $courseIds = array_values(array_unique($courseIds));

                    if (!empty($courseIds)) {
                        $allowedCourseIds = $em->createQueryBuilder()
                            ->select('IDENTITY(arc.course) AS c_id')
                            ->from(AccessUrlRelCourse::class, 'arc')
                            ->where('arc.url = :accessUrlId')
                            ->andWhere('arc.course IN (:courseIds)')
                            ->setParameter('accessUrlId', (int) $access_url_id)
                            ->setParameter('courseIds', $courseIds)
                            ->getQuery()
                            ->getSingleColumnResult()
                        ;

                        $allowed = [];
                        foreach ($allowedCourseIds as $allowedCourseId) {
                            $allowed[(int) $allowedCourseId] = true;
                        }

                        $sessionRelCourses = array_values(array_filter(
                            $sessionRelCourses,
                            function (SessionRelCourse $src) use ($allowed) {
                                return isset($allowed[(int) $src->getCourse()->getId()]);
                            }
                        ));
                    } else {
                        $sessionRelCourses = [];
                    }
                }

                $coursesInSession = array_map(
                    function (SessionRelCourse $courseInSession) {
                        $course = $courseInSession->getCourse();

                        return [
                            'code' => $course->getCode(),
                            'i' => $course->getTitle(),
                            'l' => $course->getCourseLanguage(),
                            'sort' => 1,
                        ];
                    },
                    $sessionRelCourses
                );

                foreach ($coursesInSession as $result_row) {
                    $result_row['t'] = $formattedUserName;
                    $result_row['email'] = $user->getEmail();
                    $result_row['access_start_date'] = $session->getAccessStartDate()?->format('Y-m-d H:i:s');
                    $result_row['access_end_date'] = $session->getAccessEndDate()?->format('Y-m-d H:i:s');
                    $result_row['session_id'] = $session->getId();
                    $result_row['session_name'] = $session->getTitle();
                    $result_row['course_info'] = api_get_course_info($result_row['code']);
                    $key = $result_row['session_id'].' - '.$result_row['code'];
                    $personal_course_list[$key] = $result_row;
                }
            }
        }

        foreach ($sessions as $enreg) {
            $session_id = $enreg['id'];
            $session_visibility = api_get_session_visibility($session_id);
            if (SESSION_INVISIBLE == $session_visibility) {
                continue;
            }

            // MultiURL filter for this legacy SQL too (otherwise it may return courses from other URLs)
            $qb = $em->createQueryBuilder()
                ->select(
                    'DISTINCT course.code AS code',
                    'course.title AS i',
                    "CONCAT(user.lastname, ' ', user.firstname) AS t",
                    'user.email AS email',
                    'language.isocode AS l',
                    'session.accessStartDate AS access_start_date',
                    'session.accessEndDate AS access_end_date',
                    'session.id AS session_id',
                    'session.title AS session_name',
                    "CASE WHEN (session_course_user.user = :userId AND session_course_user.status = :courseCoach) THEN '2' ELSE '5' END AS course_status"
                )
                ->from(SessionRelCourseRelUser::class, 'session_course_user')
                ->innerJoin('session_course_user.course', 'course')
                ->innerJoin('course.courseLanguageEntity', 'language')
                ->innerJoin('session_course_user.session', 'session')
                ->leftJoin('session_course_user.user', 'user')
                ->where('session_course_user.session = :sessionId')
                ->andWhere('session_course_user.user = :userId')
                ->setParameter('userId', $user_id)
                ->setParameter('sessionId', (int) $session_id)
                ->setParameter('courseCoach', SessionEntity::COURSE_COACH)
                ->orderBy('course.title', 'ASC')
            ;
            if (api_get_multiple_access_url() && -1 != $access_url_id) {
                $qb
                    ->innerJoin(AccessUrlRelCourse::class, 'url_rel_course', 'WITH', 'url_rel_course.course = course')
                    ->andWhere('IDENTITY(url_rel_course.url) = :accessUrlId')
                    ->setParameter('accessUrlId', (int) $access_url_id)
                ;
            }

            foreach ($qb->getQuery()->getArrayResult() as $result_row) {
                // The status column used to come back under the text of the IF() expression that computed it.
                $statusKey = "IF((session_course_user.user_id = $user_id AND session_course_user.status = ".SessionEntity::COURSE_COACH."),'2', '5')";
                $result_row = [
                    'code' => $result_row['code'],
                    'i' => $result_row['i'],
                    't' => $result_row['t'],
                    'email' => $result_row['email'],
                    'l' => $result_row['l'],
                    'sort' => 1,
                    'access_start_date' => $result_row['access_start_date']?->format('Y-m-d H:i:s'),
                    'access_end_date' => $result_row['access_end_date']?->format('Y-m-d H:i:s'),
                    'session_id' => $result_row['session_id'],
                    'session_name' => $result_row['session_name'],
                    $statusKey => $result_row['course_status'],
                ];
                $result_row['course_info'] = api_get_course_info($result_row['code']);
                $key = $result_row['session_id'].' - '.$result_row['code'];
                if (!isset($personal_course_list[$key])) {
                    $personal_course_list[$key] = $result_row;
                }
            }
        }

        return $personal_course_list;
    }

    /**
     * Gives a list of courses for the given user in the given session.
     *
     * @param int $user_id
     * @param int $session_id
     *
     * @return array list of statuses (session_id-course_code => status)
     */
    public static function get_courses_list_by_session($user_id, $session_id)
    {
        $user_id = (int) $user_id;
        $session_id = (int) $session_id;

        $sessionRepo = Container::getSessionRepository();

        $user = api_get_user_entity($user_id);
        $session = api_get_session_entity($session_id);
        if (null === $user || null === $session) {
            // Unknown user or session: nothing to list (the repository calls below would raise a TypeError).
            return [];
        }
        $url = null;

        // We filter the courses from the URL
        $urlId = -1;
        if (api_get_multiple_access_url()) {
            $urlId = api_get_current_access_url_id();
            if (-1 != $urlId) {
                $url = api_get_url_entity($urlId);
            }
        }

        /* This query is very similar to the query below, but it will check the
        session_rel_course_user table if there are courses registered
        to our user or not */
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'DISTINCT c.title AS title',
                'c.visibility AS visibility',
                'c.id AS real_id',
                'c.code AS course_code',
                'sc.position AS position',
                'c.unsubscribe AS unsubscribe'
            )
            ->from(SessionRelCourseRelUser::class, 'scu')
            ->innerJoin(
                SessionRelCourse::class,
                'sc',
                'WITH',
                'scu.session = sc.session AND scu.course = sc.course'
            )
            ->innerJoin('scu.course', 'c')
            ->where('scu.user = :userId')
            ->andWhere('scu.session = :sessionId')
            ->setParameter('userId', $user_id)
            ->setParameter('sessionId', $session_id)
            ->orderBy('sc.position', 'ASC')
        ;
        if (-1 != $urlId) {
            $qb
                ->innerJoin(AccessUrlRelSession::class, 'url_rel_session', 'WITH', 'url_rel_session.session = :sessionId')
                ->andWhere('IDENTITY(url_rel_session.url) = :urlId')
                ->setParameter('urlId', (int) $urlId)
            ;
        }

        $myCourseList = [];
        $courses = [];
        foreach ($qb->getQuery()->getArrayResult() as $result_row) {
            $result_row['unsubscribe'] = (int) $result_row['unsubscribe'];
            $result_row['status'] = 5;
            if (!in_array($result_row['real_id'], $courses)) {
                $position = $result_row['position'];
                if (!isset($myCourseList[$position])) {
                    $myCourseList[$position] = $result_row;
                } else {
                    $myCourseList[] = $result_row;
                }
                $courses[] = $result_row['real_id'];
            }
        }

        if (api_is_allowed_to_create_course()) {
            $coursesAsGeneralCoach = $sessionRepo->getSessionCoursesByStatusInUserSubscription(
                $user,
                $session,
                SessionEntity::GENERAL_COACH,
                $url
            );
            $coursesAsCourseCoach = $sessionRepo->getSessionCoursesByStatusInCourseSubscription(
                $user,
                $session,
                SessionEntity::COURSE_COACH,
                $url
            );

            $coursesInSession = array_map(
                function (SessionRelCourse $courseInSession) {
                    $course = $courseInSession->getCourse();

                    return [
                        'title' => $course->getTitle(),
                        'visibility' => $course->getVisibility(),
                        'real_id' => $course->getId(),
                        'course_code' => $course->getCode(),
                        'position' => $courseInSession->getPosition(),
                        'unsubscribe' => $course->getUnsubscribe(),
                    ];
                },
                array_merge($coursesAsGeneralCoach, $coursesAsCourseCoach)
            );

            foreach ($coursesInSession as $result_row) {
                $result_row['status'] = 2;
                if (!in_array($result_row['real_id'], $courses)) {
                    $position = $result_row['position'];
                    if (!isset($myCourseList[$position])) {
                        $myCourseList[$position] = $result_row;
                    } else {
                        $myCourseList[] = $result_row;
                    }
                    $courses[] = $result_row['real_id'];
                }
            }
        }

        if (api_is_drh()) {
            $sessionList = SessionManager::get_sessions_followed_by_drh($user_id);
            $sessionList = array_keys($sessionList);
            if (in_array($session_id, $sessionList)) {
                $courseList = SessionManager::get_course_list_by_session_id($session_id);
                if (!empty($courseList)) {
                    foreach ($courseList as $course) {
                        if (!in_array($course['id'], $courses)) {
                            $position = $course['position'];
                            if (!isset($myCourseList[$position])) {
                                $myCourseList[$position] = $course;
                            } else {
                                $myCourseList[] = $course;
                            }
                        }
                    }
                }
            }
        } else {
            //check if user is general coach for this session
            if ($session && $session->hasUserAsGeneralCoach($user)) {
                $courseList = SessionManager::get_course_list_by_session_id($session_id);
                if (!empty($courseList)) {
                    foreach ($courseList as $course) {
                        if (!in_array($course['id'], $courses)) {
                            $position = $course['position'];
                            if (!isset($myCourseList[$position])) {
                                $myCourseList[$position] = $course;
                            } else {
                                $myCourseList[] = $course;
                            }
                        }
                    }
                }
            }
        }

        if (!empty($myCourseList)) {
            ksort($myCourseList);
            $checkPosition = array_filter(array_column($myCourseList, 'position'));
            if (empty($checkPosition)) {
                // The session course list doesn't have any position,
                // then order the course list by course code
                $list = array_column($myCourseList, 'course_code');
                array_multisort($myCourseList, SORT_ASC, $list);
            }
        }

        return $myCourseList;
    }

    /**
     * Get user id from a username.
     *
     * @param string $username
     *
     * @return int|false User ID, or false if the username is empty, unknown or not unique.
     *                    Unlike get_user_id_from_original_id() (which returns 0), callers test for false
     *                    (sessions/CSV imports use `false === $id` and `?:`), so do not change it.
     */
    public static function get_user_id_from_username($username)
    {
        if (empty($username)) {
            return false;
        }
        $username = trim($username);
        $ids = Container::getEntityManager()->createQueryBuilder()
            ->select('u.id AS id')
            ->from(User::class, 'u')
            ->where('u.username = :username')
            ->setParameter('username', $username)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        if (1 !== count($ids)) {
            return false;
        }

        return $ids[0];
    }

    /**
     * Get the users files upload from his share_folder.
     *
     * @param string $user_id      User ID
     * @param string $course       course directory
     * @param string $resourceType resource type: images, all
     *
     * @return string
     */
    /*public static function get_user_upload_files_by_course(
        $user_id,
        $course,
        $resourceType = 'all'
    ) {
        $return = '';
        $user_id = (int) $user_id;

        if (!empty($user_id) && !empty($course)) {
            $path = api_get_path(SYS_COURSE_PATH).$course.'/document/shared_folder/sf_user_'.$user_id.'/';
            $web_path = api_get_path(WEB_COURSE_PATH).$course.'/document/shared_folder/sf_user_'.$user_id.'/';
            $file_list = [];

            if (is_dir($path)) {
                $handle = opendir($path);
                while ($file = readdir($handle)) {
                    if ('.' == $file || '..' == $file || '.htaccess' == $file || is_dir($path.$file)) {
                        continue; // skip current/parent directory and .htaccess
                    }
                    $file_list[] = $file;
                }
                if (count($file_list) > 0) {
                    $return = "<h4>$course</h4>";
                    $return .= '<ul class="thumbnails">';
                }
                $extensionList = ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'tif'];
                foreach ($file_list as $file) {
                    if ('all' == $resourceType) {
                        $return .= '<li>
                            <a href="'.$web_path.urlencode($file).'" target="_blank">'.htmlentities($file).'</a></li>';
                    } elseif ('images' == $resourceType) {
                        //get extension
                        $ext = explode('.', $file);
                        if (isset($ext[1]) && in_array($ext[1], $extensionList)) {
                            $return .= '<li class="span2">
                                            <a class="thumbnail" href="'.$web_path.urlencode($file).'" target="_blank">
                                                <img src="'.$web_path.urlencode($file).'" >
                                            </a>
                                        </li>';
                        }
                    }
                }
                if (count($file_list) > 0) {
                    $return .= '</ul>';
                }
            }
        }

        return $return;
    }*/

    /**
     * Gets the API key (or keys) and return them into an array.
     *
     * @param int     Optional user id (defaults to the result of api_get_user_id())
     * @param string $api_service
     *
     * @return mixed Non-indexed array containing the list of API keys for this user, or FALSE on error
     */
    public static function get_api_keys($user_id = null, $api_service = 'default')
    {
        if ($user_id != strval(intval($user_id))) {
            return false;
        }
        if (empty($user_id)) {
            $user_id = api_get_user_id();
        }
        if (false === $user_id) {
            return false;
        }
        $keys = Container::getEntityManager()->createQueryBuilder()
            ->select('k.id AS id', 'k.apiKey AS api_key')
            ->from(UserApiKey::class, 'k')
            ->where('k.userId = :userId')
            ->andWhere('k.apiService = :apiService')
            ->setParameter('userId', (int) $user_id)
            ->setParameter('apiService', (string) $api_service)
            ->getQuery()
            ->getArrayResult()
        ;
        if (empty($keys)) {
            return false;
        }
        $list = [];
        foreach ($keys as $row) {
            $list[$row['id']] = $row['api_key'];
        }

        return $list;
    }

    /**
     * Adds a new API key to the users' account.
     *
     * @param   int     Optional user ID (defaults to the results of api_get_user_id())
     * @param string $api_service
     *
     * @return bool True on success, false on failure
     */
    public static function add_api_key($user_id = null, $api_service = 'default')
    {
        if ($user_id != strval(intval($user_id))) {
            return false;
        }
        if (empty($user_id)) {
            $user_id = api_get_user_id();
        }
        if (false === $user_id) {
            return false;
        }
        $md5 = bin2hex(random_bytes(32));
        $num = self::insertRow(
            Database::get_main_table(TABLE_MAIN_USER_API_KEY),
            ['user_id' => (int) $user_id, 'api_key' => $md5, 'api_service' => (string) $api_service]
        );

        return 0 == $num ? false : $num;
    }

    /**
     * Deletes an API key from the user's account.
     *
     * @param   int     API key's internal ID
     *
     * @return bool True on success, false on failure
     */
    public static function delete_api_key($key_id)
    {
        if ($key_id != strval(intval($key_id))) {
            return false;
        }
        if (false === $key_id) {
            return false;
        }
        $em = Container::getEntityManager();
        $num = (int) $em->createQueryBuilder()
            ->select('COUNT(k.id)')
            ->from(UserApiKey::class, 'k')
            ->where('k.id = :id')
            ->setParameter('id', (int) $key_id)
            ->getQuery()
            ->getSingleScalarResult()
        ;
        if (1 !== $num) {
            return false;
        }
        $em->createQueryBuilder()
            ->delete(UserApiKey::class, 'k')
            ->where('k.id = :id')
            ->setParameter('id', (int) $key_id)
            ->getQuery()
            ->execute()
        ;

        return true;
    }

    /**
     * Regenerate an API key from the user's account.
     *
     * @param   int     user ID (defaults to the results of api_get_user_id())
     * @param   string  API key's internal ID
     *
     * @return int num
     */
    public static function update_api_key($user_id, $api_service)
    {
        if ($user_id != strval(intval($user_id))) {
            return false;
        }
        if (false === $user_id) {
            return false;
        }
        $ids = Container::getEntityManager()->createQueryBuilder()
            ->select('k.id AS id')
            ->from(UserApiKey::class, 'k')
            ->where('k.userId = :userId')
            ->andWhere('k.apiService = :apiService')
            ->setParameter('userId', (int) $user_id)
            ->setParameter('apiService', (string) $api_service)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        $num = count($ids);
        if (1 == $num) {
            self::delete_api_key($ids[0]);
            $num = self::add_api_key($user_id, $api_service);
        } elseif (0 == $num) {
            $num = self::add_api_key($user_id, $api_service);
        }

        return $num;
    }

    /**
     * @param   int     user ID (defaults to the results of api_get_user_id())
     * @param   string    API key's internal ID
     *
     * @return int row ID, or return false if not found
     */
    public static function get_api_key_id($user_id, $api_service)
    {
        if ($user_id != strval(intval($user_id))) {
            return false;
        }
        if (false === $user_id) {
            return false;
        }
        if (empty($api_service)) {
            return false;
        }
        $ids = Container::getEntityManager()->createQueryBuilder()
            ->select('k.id AS id')
            ->from(UserApiKey::class, 'k')
            ->where('k.userId = :userId')
            ->andWhere('k.apiService = :apiService')
            ->setParameter('userId', (int) $user_id)
            ->setParameter('apiService', (string) $api_service)
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        if (empty($ids)) {
            return false;
        }

        return $ids[0];
    }

    /**
     * Checks if a user_id is platform admin.
     *
     * @param   int user ID
     *
     * @return bool True if is admin, false otherwise
     *
     * @see main_api.lib.php::api_is_platform_admin() for a context-based check
     */
    public static function is_admin($user_id)
    {
        $userId = (int) $user_id;
        if (empty($userId)) {
            return false;
        }

        $user = api_get_user_entity($userId);

        return $user instanceof User && ($user->isAdmin() || $user->isSuperAdmin());
    }

    /**
     * Get the total count of users.
     *
     * @param ?int $status Status of users to be counted
     * @param ?int $access_url_id Access URL ID (optional)
     * @param ?int $active
     *
     * @return mixed Number of users or false on error
     * @throws \Doctrine\DBAL\Exception
     */
    public static function get_number_of_users(
        ?int $status = 0,
        ?int $access_url_id = 1,
        ?int $active = null,
        ?string $dateFrom = null,
        ?string $dateUntil = null
    ): mixed {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(user.id)')
            ->from(User::class, 'user')
        ;

        if (api_is_multiple_url_enabled()) {
            self::restrictUserQueryToUrl($qb, (int) $access_url_id);
        }

        $status = (int) $status;
        if (!empty($status) && $status > 0) {
            $qb->andWhere('user.status = :status')->setParameter('status', $status);
        }

        if (isset($active)) {
            $qb->andWhere('user.active = :active')->setParameter('active', (int) $active);
        }

        if (!empty($dateFrom)) {
            $qb->andWhere('user.createdAt >= :dateFrom')
                ->setParameter('dateFrom', api_get_utc_datetime("$dateFrom 00:00:00"));
        }
        if (!empty($dateUntil)) {
            $qb->andWhere('user.createdAt <= :dateUntil')
                ->setParameter('dateUntil', api_get_utc_datetime("$dateUntil 23:59:59"));
        }

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * Gets the tags of a specific field_id
     * USER TAGS.
     *
     * Instructions to create a new user tag by Julio Montoya <gugli100@gmail.com>
     *
     * 1. Create a new extra field in main/admin/user_fields.php with the "TAG" field type make it available and visible.
     *    Called it "books" for example.
     * 2. Go to profile main/auth/profile.php There you will see a special input (facebook style) that will show suggestions of tags.
     * 3. All the tags are registered in the user_tag table and the relationship between user and tags is in the user_rel_tag table
     * 4. Tags are independent this means that tags can't be shared between tags + book + hobbies.
     * 5. Test and enjoy.
     *
     * @param string $tag
     * @param int    $field_id      field_id
     * @param string $return_format how we are going to result value in array or in a string (json)
     * @param $limit
     *
     * @return mixed
     */
    public static function get_tags($tag, $field_id, $return_format = 'json', $limit = 10)
    {
        $field_id = (int) $field_id;
        $limit = (int) $limit;
        $tag = trim((string) $tag);

        // all the information of the field
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT t.id AS id', 't.tag AS tag')
            ->from(Tag::class, 't')
            ->where('t.field = :fieldId')
            ->andWhere('t.tag LIKE :tag')
            ->setParameter('fieldId', $field_id)
            ->setParameter('tag', $tag.'%')
            ->orderBy('t.tag', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult()
        ;
        $return = [];
        foreach ($rows as $row) {
            $return[] = ['id' => $row['tag'], 'text' => $row['tag']];
        }
        if ('json' === $return_format) {
            $return = json_encode($return);
        }

        return $return;
    }

    /**
     * @param int $field_id
     * @param int $limit
     *
     * @return array
     */
    public static function get_top_tags($field_id, $limit = 100)
    {
        $field_id = (int) $field_id;
        $limit = (int) $limit;
        // all the information of the field
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(uv.id) AS count', 'ut.tag AS tag')
            ->from(UserRelTag::class, 'uv')
            ->innerJoin('uv.tag', 'ut')
            ->where('ut.field = :fieldId')
            ->setParameter('fieldId', $field_id)
            ->groupBy('ut.id')
            ->orderBy('COUNT(uv.id)', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getArrayResult()
        ;
        $return = [];
        foreach ($rows as $row) {
            $return[] = ['count' => (int) $row['count'], 'tag' => $row['tag']];
        }

        return $return;
    }

    /**
     * Get user's tags.
     *
     * @param int $user_id
     * @param int $field_id
     *
     * @return array
     */
    public static function get_user_tags($user_id, $field_id)
    {
        $field_id = (int) $field_id;
        $user_id = (int) $user_id;

        // all the information of the field
        $return = [];
        foreach (self::userTagRows($user_id, $field_id) as $row) {
            $return[$row['id']] = ['tag' => $row['tag'], 'count' => $row['count']];
        }

        return $return;
    }

    /**
     * Tags (id, tag, count) a user has for a tag field, ordered by tag.
     */
    private static function userTagRows(int $user_id, int $field_id): array
    {
        return Container::getEntityManager()->createQueryBuilder()
            ->select('ut.id AS id', 'ut.tag AS tag', 'ut.count AS count')
            ->from(Tag::class, 'ut')
            ->innerJoin(UserRelTag::class, 'uv', 'WITH', 'uv.tag = ut')
            ->where('ut.field = :fieldId')
            ->andWhere('uv.user = :userId')
            ->setParameter('fieldId', $field_id)
            ->setParameter('userId', $user_id)
            ->orderBy('ut.tag', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * Get user's tags.
     *
     * @param int  $user_id
     * @param int  $field_id
     * @param bool $show_links show links or not
     *
     * @return string
     */
    public static function get_user_tags_to_string($user_id, $field_id, $show_links = true)
    {
        $field_id = (int) $field_id;
        $user_id = (int) $user_id;

        // all the information of the field
        $return = [];
        foreach (self::userTagRows($user_id, $field_id) as $row) {
            $return[$row['id']] = ['tag' => $row['tag'], 'count' => $row['count']];
        }
        $user_tags = $return;
        $tag_tmp = [];
        foreach ($user_tags as $tag) {
            if ($show_links) {
                $tag_tmp[] = '<a href="'.api_get_path(WEB_PATH).'main/search/index.php?q='.$tag['tag'].'">'.
                    $tag['tag'].
                '</a>';
            } else {
                $tag_tmp[] = $tag['tag'];
            }
        }

        if (is_array($user_tags) && count($user_tags) > 0) {
            return implode(', ', $tag_tmp);
        } else {
            return '';
        }
    }

    /**
     * Get the tag id.
     *
     * @param int $tag
     * @param int $field_id
     *
     * @return int returns 0 if fails otherwise the tag id
     */
    public static function get_tag_id($tag, $field_id)
    {
        $field_id = (int) $field_id;
        //with COLLATE latin1_bin to select query in a case sensitive mode
        $ids = Container::getEntityManager()->createQueryBuilder()
            ->select('t.id AS id')
            ->from(Tag::class, 't')
            ->where('t.tag LIKE :tag')
            ->andWhere('t.field = :fieldId')
            ->setParameter('tag', (string) $tag)
            ->setParameter('fieldId', $field_id)
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        if (!empty($ids)) {
            return $ids[0];
        }

        return 0;
    }

    /**
     * Get the tag id.
     *
     * @param int $tag_id
     * @param int $field_id
     *
     * @return int 0 if fails otherwise the tag id
     */
    public static function get_tag_id_from_id($tag_id, $field_id)
    {
        $tag_id = (int) $tag_id;
        $field_id = (int) $field_id;
        $ids = Container::getEntityManager()->createQueryBuilder()
            ->select('t.id AS id')
            ->from(Tag::class, 't')
            ->where('t.id = :tagId')
            ->andWhere('t.field = :fieldId')
            ->setParameter('tagId', $tag_id)
            ->setParameter('fieldId', $field_id)
            ->setMaxResults(1)
            ->getQuery()
            ->getSingleColumnResult()
        ;
        if (!empty($ids)) {
            return $ids[0];
        }

        return false;
    }

    /**
     * Adds a user-tag value.
     *
     * @param mixed $tag
     * @param int   $user_id
     * @param int   $field_id field id of the tag
     *
     * @return bool True if the tag was inserted or updated. False otherwise.
     *              The return value doesn't take into account *values* added to the tag.
     *              Only the creation/update of the tag field itself.
     */
    public static function add_tag($tag, $user_id, $field_id)
    {
        $em = Container::getEntityManager();
        $tag = trim((string) $tag);
        $user_id = (int) $user_id;
        $field_id = (int) $field_id;

        $tag_id = self::get_tag_id($tag, $field_id);

        /* IMPORTANT
         *  @todo we don't create tags with numbers
         *
         */

        //this is a new tag
        if (0 == $tag_id) {
            //the tag doesn't exist: the counter starts at 0 and follows the links created below
            $last_insert_id = self::insertRow(
                Database::get_main_table(TABLE_MAIN_TAG),
                ['tag' => $tag, 'field_id' => $field_id, 'count' => 0]
            );
        } else {
            $last_insert_id = $tag_id;
        }

        if (!empty($last_insert_id) && (0 != $last_insert_id)) {
            //we insert the relationship user-tag
            $linked = $em->createQueryBuilder()
                ->select('COUNT(uv.id)')
                ->from(UserRelTag::class, 'uv')
                ->where('uv.user = :userId')
                ->andWhere('uv.tag = :tagId')
                ->setParameter('userId', $user_id)
                ->setParameter('tagId', (int) $last_insert_id)
                ->getQuery()
                ->getSingleScalarResult()
            ;
            //if the relationship does not exist we create it and count it
            if (0 == $linked) {
                self::insertRow(
                    Database::get_main_table(TABLE_MAIN_USER_REL_TAG),
                    ['user_id' => $user_id, 'tag_id' => (int) $last_insert_id]
                );
                $em->createQueryBuilder()
                    ->update(Tag::class, 't')
                    ->set('t.count', 't.count + 1')
                    ->where('t.id = :tagId')
                    ->setParameter('tagId', (int) $last_insert_id)
                    ->getQuery()
                    ->execute()
                ;
            }

            return true;
        }

        return false;
    }

    /**
     * Deletes an user tag.
     *
     * @param int $user_id
     * @param int $field_id
     */
    public static function delete_user_tags($user_id, $field_id)
    {
        $em = Container::getEntityManager();
        $user_id = (int) $user_id;

        $tags = self::get_user_tags($user_id, $field_id);
        if (is_array($tags) && count($tags) > 0) {
            foreach ($tags as $key => $tag) {
                if ($tag['count'] > '0') {
                    $em->createQueryBuilder()
                        ->update(Tag::class, 't')
                        ->set('t.count', 't.count - 1')
                        ->where('t.id = :tagId')
                        ->setParameter('tagId', (int) $key)
                        ->getQuery()
                        ->execute()
                    ;
                }
                $em->createQueryBuilder()
                    ->delete(UserRelTag::class, 'uv')
                    ->where('uv.user = :userId')
                    ->andWhere('uv.tag = :tagId')
                    ->setParameter('userId', $user_id)
                    ->setParameter('tagId', (int) $key)
                    ->getQuery()
                    ->execute()
                ;
            }
        }
    }

    /**
     * Process the tag list comes from the UserManager::update_extra_field_value() function.
     *
     * @param array $tags     the tag list that will be added
     * @param int   $user_id
     * @param int   $field_id
     *
     * @return bool
     */
    public static function process_tags($tags, $user_id, $field_id)
    {
        // We loop the tags and add it to the DB
        if (is_array($tags)) {
            foreach ($tags as $tag) {
                self::add_tag($tag, $user_id, $field_id);
            }
        } else {
            self::add_tag($tags, $user_id, $field_id);
        }

        return true;
    }

    /**
     * Returns a list of all administrators.
     *
     * @return array
     */
    public static function get_all_administrators()
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'u.id AS user_id',
                'u.username AS username',
                'u.firstname AS firstname',
                'u.lastname AS lastname',
                'u.email AS email',
                'u.active AS active',
                'u.locale AS locale'
            )
            ->from(User::class, 'u')
            ->where('(u.roles LIKE :roleAdmin OR u.roles LIKE :roleGlobalAdmin)')
            ->andWhere('u.active <> :softDeleted')
            ->setParameter('roleAdmin', '%ROLE_ADMIN%')
            ->setParameter('roleGlobalAdmin', '%ROLE_GLOBAL_ADMIN%')
            ->setParameter('softDeleted', USER_SOFT_DELETED)
        ;
        if (api_get_multiple_access_url()) {
            $qb
                ->innerJoin(AccessUrlRelUser::class, 'url', 'WITH', 'url.user = u')
                ->andWhere('IDENTITY(url.url) = :accessUrlId')
                ->setParameter('accessUrlId', (int) api_get_current_access_url_id())
            ;
        }
        $return = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $return[$row['user_id']] = $row;
        }

        return $return;
    }

    /**
     * Search an user (tags, first name, last name and email ).
     *
     * @param string $tag
     * @param int    $field_id        field id of the tag
     * @param int    $from            where to start in the query
     * @param int    $number_of_items
     * @param bool   $getCount        get count or not
     *
     * @return array
     */
    public static function get_all_user_tags(
        $tag,
        $field_id = 0,
        $from = 0,
        $number_of_items = 10,
        $getCount = false
    ) {
        $field_id = (int) $field_id;
        $from = max(0, (int) $from);
        $number_of_items = max(0, (int) $number_of_items);

        $qb = Database::getManager()->getConnection()->createQueryBuilder();
        if ($getCount) {
            $qb->select('COUNT(DISTINCT u.id) AS count');
        } else {
            $qb->select('DISTINCT u.id', 'u.username', 'u.firstname', 'u.lastname', 'u.email', 'ut.tag', 'u.picture_uri');
        }
        $qb
            ->from('user', 'u')
            ->innerJoin('u', 'access_url_rel_user', 'url_rel_user', 'u.id = url_rel_user.user_id')
            ->leftJoin('u', 'user_rel_tag', 'uv', 'uv.user_id = u.id')
            ->leftJoin('uv', 'tag', 'ut', 'uv.tag_id = ut.id')
        ;

        $tagCondition = 'ut.tag LIKE :tagPrefix';
        if (0 !== $field_id) {
            $tagCondition = 'ut.field_id = :tagFieldId AND '.$tagCondition;
            $qb->setParameter('tagFieldId', $field_id);
        }
        $qb
            ->where('(('.$tagCondition.') OR ('
                .'u.firstname LIKE :nameLike OR u.lastname LIKE :nameLike OR u.username LIKE :nameLike'
                .' OR concat(u.firstname, \' \', u.lastname) LIKE :nameLike'
                .' OR concat(u.lastname, \' \', u.firstname) LIKE :nameLike))')
            ->setParameter('tagPrefix', $tag.'%')
            ->setParameter('nameLike', '%'.$tag.'%')
        ;
        foreach (self::getSearchFormExtraFieldFilters() as $index => $filter) {
            $qb->andWhere(ExtraFieldFilterApplier::predicate($qb, $filter, 'u.id', 'tagExtra'.$index));
        }
        // only active users of the current access URL, without the anonymous
        $qb
            ->andWhere('url_rel_user.access_url_id = :accessUrlId')
            ->andWhere('u.active = 1')
            ->andWhere('u.status <> 6')
            ->setParameter('accessUrlId', (int) api_get_current_access_url_id())
            ->orderBy('u.username', 'ASC')
            ->setFirstResult($from)
            ->setMaxResults($number_of_items)
        ;

        $rows = $qb->executeQuery()->fetchAllAssociative();
        $return = [];

        if ([] !== $rows) {
            if ($getCount) {
                return $rows[0]['count'];
            }
            foreach ($rows as $row) {
                $return[$row['id']] = $row;
            }
        }

        return $return;
    }

    /**
     * Get extra filterable user fields (only type select).
     *
     * @return array Array of extra fields as [int => ['name' => ..., 'variable' => ..., 'data' => ...]] (
     *               or empty array if no extra field)
     */
    public static function getExtraFilterableFields()
    {
        $extraFieldList = self::get_extra_fields();
        $fields = [];
        if (is_array($extraFieldList)) {
            foreach ($extraFieldList as $extraField) {
                // If is enabled to filter and is a "<select>" field type
                if (1 == $extraField[8] && 4 == $extraField[2]) {
                    $fields[] = [
                        'id' => (int) $extraField[0],
                        'name' => $extraField[3],
                        'variable' => $extraField[1],
                        'data' => $extraField[9],
                    ];
                }
            }
        }

        return $fields;
    }

    /**
     * The extra field conditions of the search form: for each filterable user field (select type) that the request
     * (GET "field_<variable>") sets to something other than "0" ("Select"), the user must hold exactly that value.
     * Every field must match (AND).
     *
     * @return list<ExtraFieldFilter>
     */
    public static function getSearchFormExtraFieldFilters(): array
    {
        $filters = [];
        foreach (self::getExtraFilterableFields() as $extraField) {
            $varName = 'field_'.$extraField['variable'];
            if (!isset($_GET[$varName]) || '0' === $_GET[$varName]) {
                continue;
            }
            // An array is not a value of a select: it matches nobody, as the string "Array" always did
            $value = is_string($_GET[$varName]) ? $_GET[$varName] : 'Array';
            $filters[] = new ExtraFieldFilter($extraField['id'], ExtraFieldFilter::VALUE, 'eq', [$value]);
        }

        return $filters;
    }

    /**
     * The extra field conditions of a user picker (admin "add users to a course", "add users to a session", "add
     * users to a session course"): for each filterable select field (and tag field when $withTags) that the request
     * ("field_<variable>") sets to something other than "0", the user must hold exactly that value (select) or have
     * that tag. Every field must match (AND).
     *
     * @return list<ExtraFieldFilter>
     */
    public static function getPickerExtraFieldFilters(array $request, bool $withTags = true): array
    {
        $extraFieldList = self::get_extra_fields();
        $filters = [];
        if (!is_array($extraFieldList)) {
            return $filters;
        }
        foreach ($extraFieldList as $extraField) {
            $isSelect = ExtraField::FIELD_TYPE_SELECT == $extraField[2];
            $isTag = $withTags && ExtraField::FIELD_TYPE_TAG == $extraField[2];
            if (1 != $extraField[8] || (!$isSelect && !$isTag)) {
                continue;
            }
            $varname = 'field_'.$extraField[1];
            if (!isset($request[$varname]) || '0' == $request[$varname]) {
                continue;
            }
            // An array is not a value of a select: it matches nobody, as the string "Array" always did
            $value = is_string($request[$varname]) ? $request[$varname] : 'Array';
            $filters[] = $isTag
                ? new ExtraFieldFilter((int) $extraField[0], ExtraFieldFilter::TAG, 'cn', [$value])
                : new ExtraFieldFilter((int) $extraField[0], ExtraFieldFilter::VALUE, 'eq', [$value]);
        }

        return $filters;
    }

    /**
     * The ids of the users that the extra field filters of a user picker select (see getPickerExtraFieldFilters()).
     * Each filter is an EXISTS condition with bound parameters on the user, so all of them are required.
     *
     * @param bool $withTags also filter by the tag fields
     *
     * @return int[]|null null when no filter is set (the picker lists everybody)
     */
    public static function getPickerExtraFieldUserIds(array $request, bool $withTags = true): ?array
    {
        $filters = self::getPickerExtraFieldFilters($request, $withTags);
        if ([] === $filters) {
            return null;
        }

        $qb = Database::getManager()->getConnection()->createQueryBuilder()
            ->select('u.id')
            ->from(Database::get_main_table(TABLE_MAIN_USER), 'u')
            ->orderBy('u.id');
        foreach ($filters as $index => $filter) {
            $qb->andWhere(ExtraFieldFilterApplier::predicate($qb, $filter, 'u.id', 'pickerfx'.$index));
        }

        return array_map('intval', $qb->executeQuery()->fetchFirstColumn());
    }

    /**
     * The users offered by the admin "add users to courses" picker: the ones whose last name starts with the
     * letter (an empty letter lists everybody), optionally limited to some ids and to the current access URL,
     * with the already selected ones first.
     *
     * @param int[]|null $onlyIds     null when no extra field filter is set
     * @param int[]      $selectedIds listed first, in the base order
     * @param int        $accessUrlId -1 for no access URL scope
     *
     * @return array<int, array{user_id: int, lastname: string, firstname: string, username: string, official_code: string|null}>
     */
    public static function getSubscribePickerUsers(
        string $firstLetter,
        ?array $onlyIds,
        array $selectedIds,
        bool $orderByOfficialCode,
        int $accessUrlId = -1
    ): array {
        $qb = Database::getManager()->createQueryBuilder()
            ->select('u.id AS user_id', 'u.lastname', 'u.firstname', 'u.username', 'u.officialCode AS official_code')
            ->from(User::class, 'u')
            ->where('u.id <> 2')
            ->andWhere('u.lastname LIKE :letter')
            ->setParameter('letter', addcslashes($firstLetter, '%_\\').'%');

        if (-1 !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'rel', 'WITH', 'rel.user = u')
                ->andWhere('IDENTITY(rel.url) = :urlId')
                ->setParameter('urlId', $accessUrlId);
        }
        if (null !== $onlyIds) {
            if ([] === $onlyIds) {
                $qb->andWhere('1 = 0');
            } else {
                $qb->andWhere('u.id IN (:onlyIds)')->setParameter('onlyIds', array_map('intval', $onlyIds));
            }
        }
        if ($orderByOfficialCode) {
            $qb->orderBy('u.officialCode')->addOrderBy('u.lastname')->addOrderBy('u.firstname');
        } else {
            $qb->orderBy('u.lastname');
        }
        $qb->addOrderBy('u.id');

        $rows = $qb->getQuery()->getArrayResult();
        if ([] === $selectedIds) {
            return $rows;
        }
        $selected = array_flip(array_map('intval', $selectedIds));
        $first = [];
        $others = [];
        foreach ($rows as $row) {
            if (isset($selected[(int) $row['user_id']])) {
                $first[] = $row;
            } else {
                $others[] = $row;
            }
        }

        return array_merge($first, $others);
    }

    /**
     * Show the search form.
     *
     * @param string $query the value of the search box
     *
     * @throws Exception
     *
     * @return string HTML form
     */
    public static function get_search_form($query, $defaultParams = [])
    {
        $searchType = isset($_GET['search_type']) ? $_GET['search_type'] : null;
        $form = new FormValidator(
            'search_user',
            'get',
            api_get_path(WEB_PATH).'main/social/search.php',
            '',
            [],
            FormValidator::LAYOUT_HORIZONTAL
        );

        $query = Security::remove_XSS($query);

        if (!empty($query)) {
            $form->addHeader(get_lang('Results and feedback').' "'.$query.'"');
        }

        $form->addText(
            'q',
            get_lang('Users, Groups'),
            false,
            [
                'id' => 'q',
            ]
        );
        $options = [
            0 => get_lang('Select'),
            1 => get_lang('User'),
            2 => get_lang('Group'),
        ];
        $form->addSelect(
            'search_type',
            get_lang('Type'),
            $options,
            ['onchange' => 'javascript: extra_field_toogle();', 'id' => 'search_type']
        );

        // Extra fields
        $extraFields = self::getExtraFilterableFields();
        $defaults = [];
        if (is_array($extraFields) && count($extraFields) > 0) {
            foreach ($extraFields as $extraField) {
                $varName = 'field_'.$extraField['variable'];
                $options = [
                    0 => get_lang('Select'),
                ];
                foreach ($extraField['data'] as $option) {
                    if (isset($_GET[$varName])) {
                        if ($_GET[$varName] == $option[1]) {
                            $defaults[$option[1]] = true;
                        }
                    }

                    $options[$option[1]] = $option[1];
                }
                $form->addSelect($varName, $extraField['name'], $options);
            }
        }

        $defaults['search_type'] = (int) $searchType;
        $defaults['q'] = $query;

        if (!empty($defaultParams)) {
            $defaults = array_merge($defaults, $defaultParams);
        }
        $form->setDefaults($defaults);
        $form->addButtonSearch(get_lang('Search'));

        $js = '<script>
        extra_field_toogle();
        function extra_field_toogle() {
            if (jQuery("select[name=search_type]").val() != "1") {
                jQuery(".extra_field").hide();
            } else {
                jQuery(".extra_field").show();
            }
        }
        </script>';

        return $js.$form->returnForm();
    }

    /**
     * @param int $userId
     *
     * @return array
     */
    public static function getHrmListFromUser($userId)
    {
        $userId = (int) $userId;

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('u.id AS id', 'u.username AS username', 'u.firstname AS firstname', 'u.lastname AS lastname')
            ->from(User::class, 'u')
            ->innerJoin(UserRelUser::class, 'uru', 'WITH', 'uru.friend = u')
            ->innerJoin(AccessUrlRelUser::class, 'a', 'WITH', 'a.user = u')
            ->where('IDENTITY(a.url) = :accessUrlId')
            ->andWhere('uru.user = :userId')
            ->andWhere('uru.relationType = :relationType')
            ->setParameter('accessUrlId', (int) api_get_current_access_url_id())
            ->setParameter('userId', $userId)
            ->setParameter('relationType', UserRelUser::USER_RELATION_TYPE_RRHH)
        ;
        if (api_is_western_name_order()) {
            $qb->orderBy('u.firstname', 'ASC')->addOrderBy('u.lastname', 'ASC');
        } else {
            $qb->orderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC');
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * @deprecated Use getHrmListFromUser().
     */
    public static function getDrhListFromUser($userId)
    {
        return self::getHrmListFromUser($userId);
    }

    /**
     * Users that can still be assigned to a HR manager or a student boss (list of
     * admin/dashboard_add_users_to_user.php): not anonymous, not the current user, not the manager himself, not
     * already assigned, and not HR manager, session admin or anonymous.
     *
     * @param int[]                 $assignedUserIds users already assigned, to leave out
     * @param int|null              $accessUrlId     restrict to the users of this URL (multiple URLs), null on a single URL
     * @param string                $letterField     'firstname' or 'lastname', field the first letters are searched in
     * @param array<string, string> $conditions      advanced search: field (username, firstname, lastname,
     *                                               official_code, email) => text contained in the field
     *
     * @return array<int, array{user_id: string, username: string, lastname: string, firstname: string}>
     */
    public static function getUsersToAssignToHrManager(
        int $managerId,
        int $anonymousId,
        int $currentUserId,
        array $assignedUserIds,
        ?int $accessUrlId,
        ?string $firstLetters,
        string $letterField,
        array $conditions
    ): array {
        $fields = [
            'username' => 'u.username',
            'firstname' => 'u.firstname',
            'lastname' => 'u.lastname',
            'official_code' => 'u.officialCode',
            'email' => 'u.email',
        ];

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('u.id AS user_id', 'u.username AS username', 'u.lastname AS lastname', 'u.firstname AS firstname')
            ->from(User::class, 'u')
            // Soft-deleted users are never offered. On a single URL the automatically inactivated users (-1) are left
            // out too, as the legacy SQL did.
            ->where('u.active NOT IN (:excludedActive)')
            ->setParameter('excludedActive', null !== $accessUrlId ? [USER_SOFT_DELETED] : [USER_SOFT_DELETED, -1])
            ->andWhere('u.id NOT IN (:excludedUsers)')
            ->setParameter('excludedUsers', array_merge([$anonymousId, $currentUserId, $managerId], array_map('intval', $assignedUserIds)))
            ->andWhere('u.status NOT IN (:excludedStatuses)')
            ->setParameter('excludedStatuses', [DRH, SESSIONADMIN, ANONYMOUS])
            ->orderBy('u.firstname', 'ASC')
        ;
        if (!empty($firstLetters)) {
            if (!in_array($letterField, ['firstname', 'lastname'], true)) {
                throw new InvalidArgumentException('Invalid name field');
            }
            $qb->andWhere($fields[$letterField].' LIKE :firstLetters')
                ->setParameter('firstLetters', $firstLetters.'%');
        }
        $i = 0;
        foreach ($conditions as $field => $value) {
            if (!isset($fields[$field])) {
                throw new InvalidArgumentException('Invalid search field');
            }
            $qb->andWhere($fields[$field].' LIKE :condition'.$i)
                ->setParameter('condition'.$i, '%'.$value.'%');
            $i++;
        }
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'au', 'WITH', 'au.user = u')
                ->andWhere('IDENTITY(au.url) = :urlId')
                ->setParameter('urlId', $accessUrlId);
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * get users followed by human resource manager.
     *
     * @param int    $userId
     * @param int    $userStatus         (STUDENT, COURSEMANAGER, etc)
     * @param bool   $getOnlyUserId
     * @param bool   $getSql
     * @param bool   $getCount
     * @param int    $from
     * @param int    $numberItems
     * @param int    $column
     * @param string $direction
     * @param int    $active
     * @param string $lastConnectionDate
     *
     * @return array users
     */
    public static function get_users_followed_by_hrm(
        $userId,
        $userStatus = 0,
        $getOnlyUserId = false,
        $getSql = false,
        $getCount = false,
        $from = null,
        $numberItems = null,
        $column = null,
        $direction = null,
        $active = null,
        $lastConnectionDate = null,
        bool $applyReportingWorkflowSetting = false
    ) {
        return self::getUsersFollowedByUser(
            $userId,
            $userStatus,
            $getOnlyUserId,
            $getSql,
            $getCount,
            $from,
            $numberItems,
            $column,
            $direction,
            $active,
            $lastConnectionDate,
            DRH,
            null,
            false,
            $applyReportingWorkflowSetting
        );
    }

    /**
     * @deprecated Use get_users_followed_by_hrm().
     */
    public static function get_users_followed_by_drh(
        $userId,
        $userStatus = 0,
        $getOnlyUserId = false,
        $getSql = false,
        $getCount = false,
        $from = null,
        $numberItems = null,
        $column = null,
        $direction = null,
        $active = null,
        $lastConnectionDate = null,
        bool $applyReportingWorkflowSetting = false
    ) {
        return self::get_users_followed_by_hrm(
            $userId,
            $userStatus,
            $getOnlyUserId,
            $getSql,
            $getCount,
            $from,
            $numberItems,
            $column,
            $direction,
            $active,
            $lastConnectionDate,
            $applyReportingWorkflowSetting
        );
    }

    /**
     * Get users followed by human resource manager.
     *
     * @param int    $userId
     * @param int    $userStatus             Filter users by status (STUDENT, COURSEMANAGER, etc)
     * @param bool   $getOnlyUserId
     * @param bool   $getSql
     * @param bool   $getCount
     * @param int    $from
     * @param int    $numberItems
     * @param int    $column
     * @param string $direction
     * @param int    $active
     * @param string $lastConnectionDate
     * @param int    $status                 the function is called by who? COURSEMANAGER, DRH?
     * @param string $keyword
     * @param bool   $checkSessionVisibility
     *
     * @return mixed Users list (array keyed by user id), the matching user ids (int[]) when $getSql is true
     *               (it used to return an SQL string), or the count when $getCount is true
     */
    public static function getUsersFollowedByUser(
        $userId,
        $userStatus = null,
        $getOnlyUserId = false,
        $getSql = false,
        $getCount = false,
        $from = null,
        $numberItems = null,
        $column = null,
        $direction = null,
        $active = null,
        $lastConnectionDate = null,
        $status = null,
        $keyword = null,
        $checkSessionVisibility = false,
        bool $applyDrhAllStudentsWorkflowSetting = false
    ) {
        $em = Container::getEntityManager();
        $userId = (int) $userId;
        $urlId = (int) api_get_current_access_url_id();
        $userStatus = empty($userStatus) ? 0 : (int) $userStatus;
        $active = is_null($active) ? null : (int) $active;
        $keyword = empty($keyword) ? '' : trim((string) $keyword);
        $lastConnectionDate = empty($lastConnectionDate) ? null : (string) $lastConnectionDate;

        $allowDrhAccessToAllStudents = self::shouldAllowDrhAccessToAllStudents(
            $status,
            $userStatus,
            $applyDrhAllStudentsWorkflowSetting
        );

        // The relation (friend side and type) the followed users must hold with $userId.
        $relationType = null;
        $withRelationFilter = false;
        switch ($status) {
            case DRH:
                if ($allowDrhAccessToAllStudents) {
                    if (empty($userStatus)) {
                        $userStatus = STUDENT;
                    }
                } else {
                    $withRelationFilter = true;
                    $relationType = UserRelUser::USER_RELATION_TYPE_RRHH;
                }
                break;
            case COURSEMANAGER:
                $withRelationFilter = true;
                $relationType = UserRelUser::USER_RELATION_TYPE_RRHH;
                break;
            case STUDENT_BOSS:
                $withRelationFilter = true;
                $relationType = UserRelUser::USER_RELATION_TYPE_BOSS;
                break;
            case HRM_REQUEST:
                $withRelationFilter = true;
                $relationType = UserRelUser::USER_RELATION_TYPE_HRM_REQUEST;
                break;
        }

        // The old single UNION ALL is replaced by one query per branch whose user ids are merged here.
        $userIds = [];

        // Branch 1: users of the current access URL linked to $userId (or, without a relation filter, any user
        // holding a user-to-user relation unless the DRH may see every student).
        $qb = $em->createQueryBuilder()
            ->select('DISTINCT u.id')
            ->from(User::class, 'u')
            ->innerJoin(AccessUrlRelUser::class, 'a', 'WITH', 'a.user = u')
            ->where('a.url = :urlId')
            ->setParameter('urlId', $urlId)
        ;
        if (!$allowDrhAccessToAllStudents) {
            $qb->innerJoin(UserRelUser::class, 'uru', 'WITH', 'uru.user = u');
            if ($withRelationFilter) {
                $qb
                    ->andWhere('uru.friend = :me')
                    ->andWhere('uru.relationType = :relationType')
                    ->setParameter('me', $userId)
                    ->setParameter('relationType', $relationType)
                ;
            }
        }
        self::applyFollowedUsersFilters($qb, $userStatus, $active, $keyword, $lastConnectionDate);
        $userIds = array_merge($userIds, $qb->getQuery()->getSingleColumnResult());

        if (COURSEMANAGER == $status) {
            // Branch 2: users subscribed to the sessions where $userId is general coach or course coach.
            $sessionIds = $em->createQueryBuilder()
                ->select('DISTINCT s.id')
                ->from(SessionEntity::class, 's')
                ->innerJoin(AccessUrlRelSession::class, 'aus', 'WITH', 'aus.session = s')
                ->innerJoin(SessionRelUser::class, 'sru', 'WITH', 'sru.session = s')
                ->where('aus.url = :urlId')
                ->andWhere('sru.relationType = :generalCoach')
                ->andWhere('sru.user = :me')
                ->setParameter('urlId', $urlId)
                ->setParameter('generalCoach', SessionEntity::GENERAL_COACH)
                ->setParameter('me', $userId)
                ->getQuery()
                ->getSingleColumnResult()
            ;

            $courseCoachQb = $em->createQueryBuilder()
                ->select('DISTINCT s.id')
                ->from(SessionEntity::class, 's')
                ->innerJoin(AccessUrlRelSession::class, 'aus', 'WITH', 'aus.session = s')
                ->innerJoin(SessionRelCourseRelUser::class, 'scu', 'WITH', 'scu.session = s')
                ->where('aus.url = :urlId')
                ->andWhere('scu.status = :courseCoach')
                ->andWhere('scu.user = :me')
                ->setParameter('urlId', $urlId)
                ->setParameter('courseCoach', SessionEntity::COURSE_COACH)
                ->setParameter('me', $userId)
            ;
            if ($checkSessionVisibility) {
                $today = date('Y-m-d', api_strtotime('now', 'UTC'));
                $courseCoachQb
                    ->andWhere(
                        '(s.accessStartDate <= :today AND :today <= s.accessEndDate) OR '
                        .'(s.accessStartDate IS NULL AND s.accessEndDate IS NULL) OR '
                        .'(s.accessStartDate <= :today AND s.accessEndDate IS NULL) OR '
                        .'(:today <= s.accessEndDate AND s.accessStartDate IS NULL)'
                    )
                    ->setParameter('today', $today)
                ;
            }
            $sessionIds = array_unique(array_merge($sessionIds, $courseCoachQb->getQuery()->getSingleColumnResult()));

            if (!empty($sessionIds)) {
                $qb = $em->createQueryBuilder()
                    ->select('DISTINCT u.id')
                    ->from(User::class, 'u')
                    ->innerJoin(SessionRelUser::class, 'susr', 'WITH', 'susr.user = u')
                    ->where('IDENTITY(susr.session) IN (:sessionIds)')
                    ->setParameter('sessionIds', array_map('intval', $sessionIds))
                ;
                self::applyFollowedUsersFilters($qb, $userStatus, $active, $keyword, $lastConnectionDate);
                $userIds = array_merge($userIds, $qb->getQuery()->getSingleColumnResult());
            }

            // Branch 3: users subscribed to the courses $userId teaches.
            $courseIds = $em->createQueryBuilder()
                ->select('DISTINCT IDENTITY(cru.course)')
                ->from(CourseRelUser::class, 'cru')
                ->where('cru.user = :me')
                ->andWhere('cru.status = :teacher')
                ->setParameter('me', $userId)
                ->setParameter('teacher', COURSEMANAGER)
                ->getQuery()
                ->getSingleColumnResult()
            ;
            if (!empty($courseIds)) {
                $qb = $em->createQueryBuilder()
                    ->select('DISTINCT u.id')
                    ->from(User::class, 'u')
                    ->innerJoin(CourseRelUser::class, 'cu', 'WITH', 'cu.user = u')
                    ->where('IDENTITY(cu.course) IN (:courseIds)')
                    ->setParameter('courseIds', array_map('intval', $courseIds))
                ;
                self::applyFollowedUsersFilters($qb, $userStatus, $active, $keyword, $lastConnectionDate);
                $userIds = array_merge($userIds, $qb->getQuery()->getSingleColumnResult());
            }
        }

        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        sort($userIds);

        if ($getSql) {
            // Formerly an SQL string to embed in other queries: callers now bind this id list themselves.
            return $userIds;
        }
        if ($getCount) {
            return count($userIds);
        }
        if (empty($userIds)) {
            return [];
        }

        $qb = $em->createQueryBuilder()
            ->select('u.id AS user_id')
            ->from(User::class, 'u')
            ->where('u.id IN (:userIds)')
            ->setParameter('userIds', $userIds)
        ;
        if (!$getOnlyUserId) {
            $qb->addSelect('u.username', 'u.lastname', 'u.firstname', 'u.email');

            // Sort fields come from the callers' tables: only the selected columns are accepted.
            $sortable = [
                'user_id' => 'u.id',
                'username' => 'u.username',
                'lastname' => 'u.lastname',
                'firstname' => 'u.firstname',
                'email' => 'u.email',
            ];
            $column = str_replace('u.', '', (string) $column);
            $direction = strtolower((string) $direction);
            if (isset($sortable[$column]) && in_array($direction, ['asc', 'desc'], true)) {
                $qb->orderBy($sortable[$column], strtoupper($direction));
            } elseif (api_is_western_name_order()) {
                $qb->orderBy('u.firstname', 'ASC')->addOrderBy('u.lastname', 'ASC');
            } else {
                $qb->orderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC');
            }
        }
        $qb->addOrderBy('u.id', 'ASC');

        if (isset($from) && isset($numberItems)) {
            $qb->setFirstResult((int) $from)->setMaxResults((int) $numberItems);
        }

        $users = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $users[$row['user_id']] = $row;
        }

        return $users;
    }

    /**
     * Subscribes users to human resource manager (Dashboard feature).
     *
     * @param int   $hr_dept_id
     * @param array $users_id
     * @param bool  $deleteOtherAssignedUsers
     */
    public static function subscribeUsersToHRManager(
        $hr_dept_id,
        $users_id,
        $deleteOtherAssignedUsers = true
    ): void {
        self::subscribeUsersToUser(
            $hr_dept_id,
            $users_id,
            UserRelUser::USER_RELATION_TYPE_RRHH,
            false,
            $deleteOtherAssignedUsers
        );
    }

    /**
     * Register request to assign users to HRM.
     *
     * @param int   $hrmId   The HRM ID
     * @param array $usersId The users IDs
     */
    public static function requestUsersToHRManager($hrmId, $usersId): void
    {
        self::subscribeUsersToUser(
            $hrmId,
            $usersId,
            UserRelUser::USER_RELATION_TYPE_HRM_REQUEST,
            false,
            false
        );
    }

    /**
     * Remove the requests for assign a user to a HRM.
     *
     * @param array $usersId List of user IDs from whom to remove all relations requests with HRM
     */
    public static function clearHrmRequestsForUser(User $hrmId, $usersId)
    {
        $users = array_map('intval', (array) $usersId);
        if (empty($users)) {
            return;
        }
        Database::getManager()
            ->createQuery('
                DELETE FROM Chamilo\CoreBundle\Entity\UserRelUser uru
                WHERE uru.friend = :hrm_id AND uru.relationType = :relation_type AND uru.user IN (:users_ids)
            ')
            ->setParameter('hrm_id', (int) $hrmId->getId())
            ->setParameter('relation_type', UserRelUser::USER_RELATION_TYPE_HRM_REQUEST)
            ->setParameter('users_ids', $users, ArrayParameterType::INTEGER)
            ->execute();
    }

    /**
     * Add subscribed users to a user by relation type.
     *
     * @param int   $userId                   The user id
     * @param array $subscribedUsersId        The id of subscribed users
     * @param int   $relationType             The relation type
     * @param bool  $deleteUsersBeforeInsert
     * @param bool  $deleteOtherAssignedUsers
     */
    public static function subscribeUsersToUser(
        $userId,
        $subscribedUsersId,
        $relationType,
        $deleteUsersBeforeInsert = false,
        $deleteOtherAssignedUsers = true
    ): void {
        $userId = (int) $userId;
        $relationType = (int) $relationType;
        $em = Container::getEntityManager();

        if ($deleteOtherAssignedUsers) {
            // Deleting assigned users to hrm_id
            $qb = $em->createQueryBuilder()
                ->select('IDENTITY(s.user) AS user_id')
                ->from(UserRelUser::class, 's')
                ->where('s.friend = :userId')
                ->andWhere('s.relationType = :relationType')
                ->setParameter('userId', $userId)
                ->setParameter('relationType', $relationType)
            ;
            if (api_get_multiple_access_url()) {
                $qb
                    ->innerJoin(AccessUrlRelUser::class, 'a', 'WITH', 'a.user = s.user')
                    ->andWhere('IDENTITY(a.url) = :accessUrlId')
                    ->setParameter('accessUrlId', (int) api_get_current_access_url_id())
                ;
            }

            foreach ($qb->getQuery()->getSingleColumnResult() as $assignedUserId) {
                $em->createQueryBuilder()
                    ->delete(UserRelUser::class, 'uru')
                    ->where('uru.user = :assignedUserId')
                    ->andWhere('uru.friend = :userId')
                    ->andWhere('uru.relationType = :relationType')
                    ->setParameter('assignedUserId', (int) $assignedUserId)
                    ->setParameter('userId', $userId)
                    ->setParameter('relationType', $relationType)
                    ->getQuery()
                    ->execute()
                ;
            }
        }

        if ($deleteUsersBeforeInsert) {
            $em->createQueryBuilder()
                ->delete(UserRelUser::class, 'uru')
                ->where('uru.user = :userId')
                ->andWhere('uru.relationType = :relationType')
                ->setParameter('userId', $userId)
                ->setParameter('relationType', $relationType)
                ->getQuery()
                ->execute()
            ;
        }

        // Inserting new user list.
        if (is_array($subscribedUsersId)) {
            foreach ($subscribedUsersId as $subscribedUserId) {
                $subscribedUserId = (int) $subscribedUserId;
                $num = (int) $em->createQueryBuilder()
                    ->select('COUNT(uru.id)')
                    ->from(UserRelUser::class, 'uru')
                    ->where('uru.user = :subscribedUserId')
                    ->andWhere('uru.friend = :userId')
                    ->andWhere('uru.relationType = :relationType')
                    ->setParameter('subscribedUserId', $subscribedUserId)
                    ->setParameter('userId', $userId)
                    ->setParameter('relationType', $relationType)
                    ->getQuery()
                    ->getSingleScalarResult()
                ;
                if (0 === $num) {
                    $userRelUser = (new UserRelUser())
                        ->setUser(api_get_user_entity($subscribedUserId))
                        ->setFriend(api_get_user_entity($userId))
                        ->setRelationType($relationType)
                    ;
                    $em->persist($userRelUser);
                    $em->flush();
                }
            }
        }
    }

    /**
     * This function checks if a user is followed by provided human resources managers.
     *
     * @param int $user_id
     * @param int $hr_dept_id Human resources manager
     *
     * @return bool
     * @throws Exception
     * @throws \Doctrine\DBAL\Exception
     */
    public static function is_user_followed_by_hrm(int $user_id, int $hr_dept_id): bool
    {
        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(uru.id)')
            ->from(UserRelUser::class, 'uru')
            ->where('uru.user = :userId')
            ->andWhere('uru.friend = :hrmId')
            ->andWhere('uru.relationType = :relationType')
            ->setParameter('userId', $user_id)
            ->setParameter('hrmId', $hr_dept_id)
            ->setParameter('relationType', UserRelUser::USER_RELATION_TYPE_RRHH)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $count > 0;
    }

    /**
     * @deprecated Use is_user_followed_by_hrm().
     */
    public static function is_user_followed_by_drh(int $user_id, int $hr_dept_id): bool
    {
        return self::is_user_followed_by_hrm($user_id, $hr_dept_id);
    }

    /**
     * Return the user id of teacher or session administrator.
     *
     * @param array $courseInfo
     *
     * @return int The user id (lowest id among the course teachers, or among the coaches of the session course), or 0 if there is none or the session ID was negative
     * @throws Exception
     * @throws \Doctrine\DBAL\Exception
     */
    public static function get_user_id_of_course_admin_or_session_admin(array $courseInfo): int
    {
        $session = api_get_session_id();

        if (empty($courseInfo)) {
            return 0;
        }

        $courseId = (int) $courseInfo['real_id'];

        if (0 == $session) {
            // Deterministic: the lowest user id among the course teachers.
            $ids = Container::getEntityManager()->createQueryBuilder()
                ->select('u.id AS uid')
                ->from(User::class, 'u')
                ->innerJoin('u.courses', 'ru')
                ->where('ru.status = 1')
                ->andWhere('ru.course = :courseId')
                ->setParameter('courseId', $courseId)
                ->orderBy('u.id', 'ASC')
                ->setMaxResults(1)
                ->getQuery()
                ->getSingleColumnResult()
            ;
            if (!empty($ids)) {
                return (int) $ids[0];
            }
        } elseif ($session > 0) {
            $ids = Container::getEntityManager()->createQueryBuilder()
                ->select('u.id AS uid')
                ->from(User::class, 'u')
                ->innerJoin('u.sessionRelCourseRelUsers', 'sru')
                ->where('sru.course = :courseId')
                ->andWhere('sru.status = :courseCoach')
                ->setParameter('courseId', $courseId)
                ->setParameter('courseCoach', SessionEntity::COURSE_COACH)
                ->orderBy('u.id', 'ASC')
                ->setMaxResults(1)
                ->getQuery()
                ->getSingleColumnResult()
            ;
            if (!empty($ids)) {
                return (int) $ids[0];
            }
        }

        return 0;
    }

    /**
     * Determines if a user is a gradebook certified.
     *
     * @param int $cat_id  The category id of gradebook
     * @param int $user_id The user id
     *
     * @return bool
     */
    public static function is_user_certified($cat_id, $user_id)
    {
        $cat_id = (int) $cat_id;
        $user_id = (int) $user_id;

        $paths = Container::getEntityManager()->createQueryBuilder()
            ->select('c.pathCertificate AS path_certificate')
            ->from(GradebookCertificate::class, 'c')
            ->where('c.category = :categoryId')
            ->andWhere('c.user = :userId')
            ->setParameter('categoryId', $cat_id)
            ->setParameter('userId', $user_id)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()
        ;
        $row = $paths[0] ?? [];

        if (!isset($row['path_certificate']) || '' == $row['path_certificate'] || is_null($row['path_certificate'])) {
            return false;
        }

        return true;
    }

    /**
     * Gets the info about a gradebook certificate for a user by course.
     *
     * @param array $course_info The course code
     * @param int   $session_id
     * @param int   $user_id     The user id
     *
     * @return array if there is not information return false
     */
    public static function get_info_gradebook_certificate($course_info, $session_id, $user_id)
    {
        $tbl_grade_certificate = Database::get_main_table(TABLE_MAIN_GRADEBOOK_CERTIFICATE);
        $session_id = (int) $session_id;
        $user_id = (int) $user_id;
        $courseId = (int) $course_info['real_id'];

        // Step 1: the first gradebook category of the course (and session), if any.
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('gc.id')
            ->from(GradebookCategory::class, 'gc')
            ->where('gc.course = :courseId')
            ->setParameter('courseId', $courseId)
            ->orderBy('gc.id', 'ASC')
            ->setMaxResults(1)
        ;
        if (empty($session_id)) {
            $qb->andWhere('gc.session IS NULL');
        } else {
            $qb->andWhere('gc.session = :sessionId')->setParameter('sessionId', $session_id);
        }
        $categoryIds = $qb->getQuery()->getSingleColumnResult();
        if (empty($categoryIds)) {
            return false;
        }

        // Step 2: the user's certificate for that category.
        $row = Container::getEntityManager()->getConnection()->fetchAssociative(
            'SELECT * FROM '.$tbl_grade_certificate.' WHERE cat_id = :catId AND user_id = :userId',
            ['catId' => (int) $categoryIds[0], 'userId' => $user_id]
        );
        if (false !== $row) {
            $score = $row['score_certificate'];
            $category_id = $row['cat_id'];
            $cat = Category::load($category_id);
            $displayscore = ScoreDisplay::instance();
            if (isset($cat) && $displayscore->is_custom()) {
                $grade = $displayscore->display_score(
                    [$score, $cat[0]->get_weight()],
                    SCORE_DIV_PERCENT_WITH_CUSTOM
                );
            } else {
                $grade = $displayscore->display_score(
                    [$score, $cat[0]->get_weight()]
                );
            }
            $row['grade'] = $grade;

            return $row;
        }

        return false;
    }

    /**
     * This function check if the user is a coach inside session course.
     *
     * @param int $user_id    User id
     * @param int $courseId
     * @param int $session_id
     *
     * @return bool True if the user is a coach
     */
    public static function is_session_course_coach($user_id, $courseId, $session_id)
    {
        // Protect data
        $user_id = intval($user_id);
        $courseId = intval($courseId);
        $session_id = intval($session_id);

        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(scru.id)')
            ->from(SessionRelCourseRelUser::class, 'scru')
            ->where('scru.session = :sessionId')
            ->andWhere('scru.course = :courseId')
            ->andWhere('scru.user = :userId')
            ->andWhere('scru.status = :courseCoach')
            ->setParameter('sessionId', $session_id)
            ->setParameter('courseId', $courseId)
            ->setParameter('userId', $user_id)
            ->setParameter('courseCoach', SessionEntity::COURSE_COACH)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $count > 0;
    }

    /**
     * This function returns an icon path that represents the favicon of the website of which the url given.
     * Defaults to the current Chamilo favicon.
     *
     * @param string $url1 URL of website where to look for favicon.ico
     * @param string $url2 Optional second URL of website where to look for favicon.ico
     *
     * @return string Path of icon to load
     */
    public static function get_favicon_from_url($url1, $url2 = null)
    {
        $icon_link = '';
        $url = $url1;
        if (empty($url1)) {
            $url = $url2;
            if (empty($url)) {
                $url = api_get_access_url(api_get_current_access_url_id());
                $url = $url[0];
            }
        }
        if (!empty($url)) {
            $pieces = parse_url($url);
            $icon_link = $pieces['scheme'].'://'.$pieces['host'].'/favicon.ico';
        }

        return $icon_link;
    }

    public static function addUserAsAdmin(User $user)
    {
        $user->addUserAsAdmin();
        Container::getUserRepository()->updateUser($user, true);
    }

    public static function removeUserAdmin(User $user)
    {
        $user->removeUserAsAdmin();
        Container::getUserRepository()->updateUser($user, true);
    }

    /**
     * Updates all users whose locale matches $fromIsocode to $toIsocode.
     * Both parameters must be language isocodes (e.g. 'fr', 'en') as stored in user.locale.
     *
     * @param string $fromIsocode isocode of the language being disabled
     * @param string $toIsocode   isocode of the fallback language
     */
    public static function update_all_user_languages(string $fromIsocode, string $toIsocode): void
    {
        if (empty($fromIsocode) || empty($toIsocode) || $fromIsocode === $toIsocode) {
            return;
        }

        Database::getManager()
            ->createQuery(
                'UPDATE '.User::class.' u
                 SET u.locale = :to
                 WHERE u.locale = :from'
            )
            ->setParameter('from', $fromIsocode)
            ->setParameter('to', $toIsocode)
            ->execute();
    }

    /**
     * Subscribe boss to students.
     *
     * @param int   $bossId                   The boss id
     * @param array $usersId                  The users array
     * @param bool  $deleteOtherAssignedUsers
     */
    public static function subscribeBossToUsers($bossId, $usersId, $deleteOtherAssignedUsers = true): void
    {
        self::subscribeUsersToUser(
            $bossId,
            $usersId,
            UserRelUser::USER_RELATION_TYPE_BOSS,
            false,
            $deleteOtherAssignedUsers
        );
    }

    /**
     * @param int $userId
     *
     * @return bool
     */
    public static function removeAllBossFromStudent($userId)
    {
        $userId = (int) $userId;

        if (empty($userId)) {
            return false;
        }

        Container::getEntityManager()->createQueryBuilder()
            ->delete(UserRelUser::class, 'uru')
            ->where('uru.user = :userId')
            ->andWhere('uru.relationType = :relationType')
            ->setParameter('userId', $userId)
            ->setParameter('relationType', UserRelUser::USER_RELATION_TYPE_BOSS)
            ->getQuery()
            ->execute()
        ;

        return true;
    }

    /**
     * Subscribe boss to students, if $bossList is empty then the boss list will be empty too.
     *
     * @param int   $studentId
     * @param array $bossList
     * @param bool  $sendNotification
     *
     * @return mixed Affected rows or false on failure
     */
    public static function subscribeUserToBossList(
        $studentId,
        $bossList,
        $sendNotification = false
    ) {
        $inserted = 0;
        if (!empty($bossList)) {
            sort($bossList);
            $studentId = (int) $studentId;
            $studentInfo = api_get_user_info($studentId);

            if (empty($studentInfo)) {
                return false;
            }

            $previousBossList = self::getStudentBossList($studentId);
            $previousBossList = !empty($previousBossList) ? array_column($previousBossList, 'boss_id') : [];
            sort($previousBossList);

            // Boss list is the same, nothing changed.
            if ($bossList == $previousBossList) {
                return false;
            }

            $userRelUserTable = Database::get_main_table(TABLE_MAIN_USER_REL_USER);
            self::removeAllBossFromStudent($studentId);

            foreach ($bossList as $bossId) {
                $bossId = (int) $bossId;
                $bossInfo = api_get_user_info($bossId);

                if (empty($bossInfo)) {
                    continue;
                }

                $bossLanguage = $bossInfo['locale'];
                $now = api_get_utc_datetime();
                Database::insertIfAbsent(
                    'user_rel_user',
                    [
                        'user_id' => (int) $studentId,
                        'friend_user_id' => $bossId,
                        'relation_type' => UserRelUser::USER_RELATION_TYPE_BOSS,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    ['user_id', 'friend_user_id', 'relation_type']
                );

                // INSERT IGNORE returned a truthy result even when it ignored a repeated boss: count and notify it too.
                if ($sendNotification) {
                    $name = $studentInfo['complete_name'];
                    // Absolute: the message is also sent by e-mail.
                    $url = api_get_path(WEB_PATH).'reporting/learners/'.$studentId;
                    $url = Display::url($url, $url);
                    $subject = sprintf(get_lang('You have been assigned the learner %s', $bossLanguage), $name);
                    $message = sprintf(get_lang('You have been assigned the learner %s with url %s', $bossLanguage), $name, $url);
                    MessageManager::send_message_simple(
                        $bossId,
                        $subject,
                        $message
                    );
                }
                $inserted++;
            }
        } else {
            self::removeAllBossFromStudent($studentId);
        }

        return $inserted;
    }

    /**
     * Get users followed by student boss.
     *
     * @param int    $userId
     * @param int    $userStatus         (STUDENT, COURSEMANAGER, etc)
     * @param bool   $getOnlyUserId
     * @param bool   $getSql
     * @param bool   $getCount
     * @param int    $from
     * @param int    $numberItems
     * @param int    $column
     * @param string $direction
     * @param int    $active
     * @param string $lastConnectionDate
     *
     * @return array users
     */
    public static function getUsersFollowedByStudentBoss(
        $userId,
        $userStatus = 0,
        $getOnlyUserId = false,
        $getSql = false,
        $getCount = false,
        $from = null,
        $numberItems = null,
        $column = null,
        $direction = null,
        $active = null,
        $lastConnectionDate = null
    ) {
        return self::getUsersFollowedByUser(
            $userId,
            $userStatus,
            $getOnlyUserId,
            $getSql,
            $getCount,
            $from,
            $numberItems,
            $column,
            $direction,
            $active,
            $lastConnectionDate,
            STUDENT_BOSS
        );
    }

    /**
     * @return array
     */
    public static function getOfficialCodeGrouped()
    {
        $values = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT u.officialCode AS official_code')
            ->from(User::class, 'u')
            ->groupBy('u.officialCode')
            ->getQuery()
            ->getArrayResult()
        ;
        $result = [];
        foreach ($values as $value) {
            $result[$value['official_code']] = $value['official_code'];
        }

        return $result;
    }

    /**
     * @param string $officialCode
     *
     * @return array
     */
    public static function getUsersByOfficialCode($officialCode)
    {
        $ids = Container::getEntityManager()->createQueryBuilder()
            ->select('DISTINCT u.id AS id')
            ->from(User::class, 'u')
            ->where('u.officialCode = :officialCode')
            ->setParameter('officialCode', (string) $officialCode)
            ->getQuery()
            ->getSingleColumnResult()
        ;

        $users = [];
        foreach ($ids as $id) {
            $users[] = $id;
        }

        return $users;
    }

    /**
     * Calc the expended time (in seconds) by a user in a course.
     *
     * @param int    $userId    The user id
     * @param int    $courseId  The course id
     * @param int    $sessionId Optional. The session id
     * @param string $from      Optional. From date
     * @param string $until     Optional. Until date
     *
     * @return int The time
     */
    public static function getTimeSpentInCourses(
        $userId,
        $courseId,
        $sessionId = 0,
        $from = '',
        $until = ''
    ) {
        $userId = (int) $userId;
        $sessionId = (int) $sessionId;

        $trackCourseAccessTable = Database::get_main_table(TABLE_STATISTIC_TRACK_E_COURSE_ACCESS);
        $whereConditions = [
            'user_id = ? ' => $userId,
            'AND c_id = ? ' => $courseId,
            'AND session_id = ? ' => $sessionId,
        ];

        if (!empty($from) && !empty($until)) {
            $whereConditions["AND (login_course_date >= '?' "] = $from;
            $untilBound = Tracking::getInclusiveUntilBound((string) $until);
            if (null === $untilBound) {
                $whereConditions['AND 1 = 0) '] = true;
            } else {
                $whereConditions["AND logout_course_date <= '?') "] = $untilBound;
            }
        }

        $maxSeconds = \Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit::secondsForMinutes((int) api_get_setting('tracking.max_time_spent_per_session_threshold'));
        $durationSql = \Chamilo\CoreBundle\Service\Reporting\SessionTimeLimit::sqlForSeconds('login_course_date', 'logout_course_date', $maxSeconds);
        $trackResult = Database::select(
            "SUM($durationSql) as total_time",
            $trackCourseAccessTable,
            [
                'where' => $whereConditions,
            ],
            'first'
        );

        if (false != $trackResult) {
            return $trackResult['total_time'] ? $trackResult['total_time'] : 0;
        }

        return 0;
    }

    /**
     * Get the boss user ID from a followed user id.
     *
     * @param $userId
     *
     * @return bool
     */
    public static function getFirstStudentBoss($userId)
    {
        $userId = (int) $userId;
        if ($userId > 0) {
            $userRelTable = Database::get_main_table(TABLE_MAIN_USER_REL_USER);
            $row = Database::select(
                'DISTINCT friend_user_id AS boss_id',
                $userRelTable,
                [
                    'where' => [
                        'user_id = ? AND relation_type = ? LIMIT 1' => [
                            $userId,
                            UserRelUser::USER_RELATION_TYPE_BOSS,
                        ],
                    ],
                ]
            );
            if (!empty($row)) {
                return $row[0]['boss_id'];
            }
        }

        return false;
    }

    /**
     * Get the boss user ID from a followed user id.
     *
     * @param int $userId student id
     *
     * @return array
     */
    public static function getStudentBossList($userId)
    {
        $userId = (int) $userId;

        if ($userId > 0) {
            $userRelTable = Database::get_main_table(TABLE_MAIN_USER_REL_USER);

            return Database::select(
                'DISTINCT friend_user_id AS boss_id',
                $userRelTable,
                [
                    'where' => [
                        'user_id = ? AND relation_type = ? ' => [
                            $userId,
                            UserRelUser::USER_RELATION_TYPE_BOSS,
                        ],
                    ],
                ]
            );
        }

        return [];
    }

    /**
     * @param int $bossId
     * @param int $studentId
     *
     * @return bool
     */
    public static function userIsBossOfStudent($bossId, $studentId)
    {
        $result = false;
        $bossList = self::getStudentBossList($studentId);
        if (!empty($bossList)) {
            $bossList = array_column($bossList, 'boss_id');
            if (in_array($bossId, $bossList)) {
                $result = true;
            }
        }

        return $result;
    }

    /**
     * Displays the name of the user and makes the link to the user profile.
     *
     * @param array $userInfo
     *
     * @return string
     */
    public static function getUserProfileLink($userInfo)
    {
        if (isset($userInfo) && isset($userInfo['user_id'])) {
            return Display::url(
                $userInfo['complete_name_with_username'],
                $userInfo['profile_url']
            );
        }

        return get_lang('Anonymous');
    }

    /**
     * Get users whose name matches $firstname and $lastname.
     *
     * @param string $firstname Firstname to search
     * @param string $lastname  Lastname to search
     *
     * @return array The user list
     */
    public static function getUsersByName($firstname, $lastname)
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('u.id AS id', 'u.username AS username', 'u.lastname AS lastname', 'u.firstname AS firstname')
            ->from(User::class, 'u')
            ->where('u.firstname LIKE :firstname')
            ->andWhere('u.lastname LIKE :lastname')
            ->setParameter('firstname', $firstname.'%')
            ->setParameter('lastname', $lastname.'%')
            ->getQuery()
            ->getArrayResult()
        ;
        $users = [];
        foreach ($rows as $row) {
            $users[] = (object) $row;
        }

        return $users;
    }

    /**
     * @param int $optionSelected
     *
     * @return string
     */
    public static function getUserSubscriptionTab($optionSelected = 1)
    {
        $allowAdmin = api_get_setting('workflows.allow_user_course_subscription_by_course_admin');
        if (('true' === $allowAdmin && api_is_allowed_to_edit()) ||
            api_is_platform_admin()
        ) {
            $courseId = api_get_course_int_id();
            $sessionId = api_get_session_id();

            $headers = [
                [
                    'url' => CourseManager::getCourseUsersUrl($courseId, $sessionId, '', ['type' => STUDENT]),
                    'content' => get_lang('Learners'),
                ],
                [
                    'url' => CourseManager::getCourseUsersUrl($courseId, $sessionId, '', ['type' => COURSEMANAGER]),
                    'content' => get_lang('Trainers'),
                ],
                [
                    'url' => api_get_path(WEB_CODE_PATH).'group/group.php?'.api_get_cidreq(),
                    'content' => get_lang('Groups'),
                ],
                'classes' => [
                    'url' => CourseManager::getCourseUsersUrl($courseId, $sessionId, 'classes'),
                    'content' => get_lang('Classes'),
                ],
            ];

            if ('true' === api_get_setting('session.session_classes_tab_disable')
                && !api_is_platform_admin()
                && api_get_session_id()
            ) {
                unset($headers['classes']);
            }

            return Display::tabsOnlyLink($headers, $optionSelected);
        }

        return '';
    }

    /**
     * Make sure this function is protected because it does NOT check password!
     *
     * This function defines globals.
     *
     * @param int  $userId
     * @param bool $checkIfUserCanLoginAs
     *
     * @return bool
     *
     * @author Evie Embrechts
     * @author Yannick Warnier <yannick.warnier@dokeos.com>
     */
    public static function loginAsUser($userId, $checkIfUserCanLoginAs = true)
    {
        $userId = (int) $userId;
        $userInfo = api_get_user_info($userId);

        // Check if the user is allowed to 'login_as'
        $canLoginAs = true;
        if ($checkIfUserCanLoginAs) {
            $canLoginAs = api_can_login_as($userId);
        }

        if (!$canLoginAs || empty($userInfo)) {
            return false;
        }

        if ($userId) {
            Event::registerLog([
                'tool' => 'logout',
                'tool_id' => 0,
                'tool_id_detail' => 0,
                'action' => '',
                'info' => 'Change user (login as)',
            ]);

            // Logout current user
            self::loginDelete(api_get_user_id());

            return true;
        }

        return false;
    }

    /**
     * Remove all login records from the track_e_online stats table,
     * for the given user ID.
     *
     * @param int $userId User ID
     */
    public static function loginDelete($userId)
    {
        $userId = (int) $userId;
        Container::getEntityManager()->createQueryBuilder()
            ->delete(TrackEOnline::class, 'o')
            ->where('o.loginUserId = :userId')
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Login as first admin user registered in the platform.
     *
     * @return array
     */
    public static function logInAsFirstAdmin()
    {
        $adminList = self::get_all_administrators();

        if (!empty($adminList)) {
            $userInfo = current($adminList);
            if (!empty($userInfo)) {
                $result = self::loginAsUser($userInfo['user_id'], false);
                if ($result && api_is_platform_admin()) {
                    return api_get_user_info();
                }
            }
        }

        return [];
    }

    /**
     * Check if user is teacher of a student based in their courses.
     *
     * @param $teacherId
     * @param $studentId
     *
     * @return array
     */
    public static function getCommonCoursesBetweenTeacherAndStudent($teacherId, $studentId)
    {
        $courses = CourseManager::getCoursesFollowedByUser(
            $teacherId,
            COURSEMANAGER
        );
        if (empty($courses)) {
            return false;
        }

        $coursesFromUser = CourseManager::get_courses_list_by_user_id($studentId);
        if (empty($coursesFromUser)) {
            return false;
        }

        $coursesCodeList = array_column($courses, 'code');
        $coursesCodeFromUserList = array_column($coursesFromUser, 'code');
        $commonCourses = array_intersect($coursesCodeList, $coursesCodeFromUserList);
        $commonCourses = array_filter($commonCourses);

        if (!empty($commonCourses)) {
            return $commonCourses;
        }

        return [];
    }

    /**
     * @param int $teacherId
     * @param int $studentId
     *
     * @return bool
     */
    public static function isTeacherOfStudent($teacherId, $studentId)
    {
        $courses = self::getCommonCoursesBetweenTeacherAndStudent(
            $teacherId,
            $studentId
        );

        if (!empty($courses)) {
            return true;
        }

        return false;
    }

    /**
     * Send user confirmation mail.
     *
     * @throws Exception
     */
    public static function sendUserConfirmationMail(User $user)
    {
        $uniqueId = api_generate_secure_token();
        $user->setConfirmationToken($uniqueId);

        Database::getManager()->persist($user);
        Database::getManager()->flush();

        $url = api_get_path(WEB_CODE_PATH).'auth/user_mail_confirmation.php?token='.$uniqueId;

        // Check if the user was originally set for an automated subscription to a course or session
        $courseCodeToRedirect = Session::read('course_redirect');
        $sessionToRedirect = Session::read('session_redirect');
        if (!empty($courseCodeToRedirect)) {
            $url .= '&c='.$courseCodeToRedirect;
        }
        if (!empty($sessionToRedirect)) {
            $url .= '&s='.$sessionToRedirect;
        }
        $siteName = api_get_setting('platform.site_name');
        $mailSubject = sprintf(get_lang('[%s] Confirm your e-mail'), $siteName);
        $firstName = $user->getFirstname();
        $greeting = sprintf(get_lang('Dear %s,'), $firstName);
        $intro = sprintf(
            get_lang('To verify your e-mail and enable your account on %s, please click the link below.'),
            $siteName
        );
        $outro = get_lang('If you did not register this account, you can ignore this e-mail. No action will be taken.');

        $tpl = Container::getTwig();
        $mailBodyHtml = $tpl->render(
            '@ChamiloCore/Mailer/Legacy/user_email_confirmation.html.twig',
            [
                'greeting' => $greeting,
                'intro' => $intro,
                'outro' => $outro,
                'url' => $url,
            ]
        );

        api_mail_html(
            self::formatUserFullName($user),
            $user->getEmail(),
            $mailSubject,
            $mailBodyHtml
        );
        Display::addFlash(Display::return_message(get_lang('Check your e-mail and follow the instructions.')));
    }

    /**
     * @param int $userId
     *
     * @throws Exception
     */
    public static function anonymizeUserWithVerification($userId): string
    {
        $allowDelete = ('true' === api_get_setting('session.allow_delete_user_for_session_admin'));

        $message = '';
        if (api_is_platform_admin() ||
            ($allowDelete && api_is_session_admin())
        ) {
            $userEntity = api_get_user_entity($userId);
            $currentUserId = api_get_user_id();

            if ($userEntity &&
                api_global_admin_can_edit_admin($userId, null, $allowDelete)
            ) {
                if ($userId != $currentUserId &&
                    Container::getUserAnonymizationHelper()->anonymize($userEntity)
                ) {
                    $message = Display::return_message(
                        sprintf(get_lang("User %s's information anonymized."), $userEntity->getFullNameWithUsername()),
                        'confirmation'
                    );
                } else {
                    $message = Display::return_message(
                        sprintf(get_lang("We could not anonymize user %s's information. Please try again or check the logs."), $userEntity->getFullNameWithUsername()),
                        'error'
                    );
                }
            } else {
                $message = Display::return_message(
                    sprintf(get_lang('You don\'t have permissions to anonymize user %s. You need the same permissions as to delete users.'), $userEntity->getFullNameWithUsername()),
                    'error'
                );
            }
        }

        return $message;
    }

    public static function deleteUserWithVerification(int $userId, bool $destroy = false): string
    {
        $allowDelete = ('true' === api_get_setting('session.allow_delete_user_for_session_admin'));
        $message = Display::return_message(get_lang('You cannot delete this user'), 'error');
        $userToUpdateInfo = api_get_user_info($userId);

        // User must exist.
        if (empty($userToUpdateInfo)) {
            return $message;
        }

        $currentUserId = api_get_user_id();

        // Cannot delete myself.
        if ($userId == $currentUserId) {
            return $message;
        }

        if (api_is_platform_admin() ||
            ($allowDelete && api_is_session_admin())
        ) {
            if (api_global_admin_can_edit_admin($userId, null, $allowDelete)) {
                if (self::delete_user($userId, $destroy)) {
                    $message = Display::return_message(
                        get_lang('The user has been deleted').': '.$userToUpdateInfo['complete_name_with_username'],
                        'confirmation'
                    );
                } else {
                    $message = Display::return_message(get_lang('This user cannot be deleted because he is still teacher in a course. You can either remove his teacher status from these courses and then delete his account, or disable his account instead of deleting it.'), 'error');
                }
            }
        }

        return $message;
    }

    /**
     * @return array
     */
    public static function createDataPrivacyExtraFields()
    {
        self::create_extra_field(
            'request_for_legal_agreement_consent_removal_justification',
            1, //text
            'Request for legal agreement consent removal justification	',
            ''
        );

        self::create_extra_field(
            'request_for_delete_account_justification',
            1, //text
            'Request for delete account justification',
            ''
        );

        $extraFieldId = self::create_extra_field(
            'request_for_legal_agreement_consent_removal',
            1, //text
            'Request for legal agreement consent removal',
            ''
        );

        $extraFieldIdDeleteAccount = self::create_extra_field(
            'request_for_delete_account',
            1, //text
            'Request for delete user account',
            ''
        );

        return [
            'delete_account_extra_field' => $extraFieldIdDeleteAccount,
            'delete_legal' => $extraFieldId,
        ];
    }

    /**
     * @param int $userId
     */
    public static function cleanUserRequestsOfRemoval($userId)
    {
        $userId = (int) $userId;

        $extraFieldValue = new ExtraFieldValue('user');
        $extraFieldsToDelete = [
            'legal_accept',
            'request_for_legal_agreement_consent_removal',
            'request_for_legal_agreement_consent_removal_justification',
            'request_for_delete_account_justification', // just in case delete also this
            'request_for_delete_account',
        ];

        foreach ($extraFieldsToDelete as $variable) {
            $value = $extraFieldValue->get_values_by_handler_and_field_variable(
                $userId,
                $variable
            );
            if ($value && isset($value['id'])) {
                $extraFieldValue->delete($value['id']);
            }
        }
    }

    /**
     * Return the user's full name. Optionally with the username.
     */
    public static function formatUserFullName(User $user, bool $includeUsername = false): string
    {
        $fullName = api_get_person_name($user->getFirstname(), $user->getLastname());

        if ($includeUsername && 'false' === api_get_setting('profile.hide_username_with_complete_name')) {
            $username = $user->getUsername();

            return "$fullName ($username)";
        }

        return $fullName;
    }

    /**
     * @param int $userId
     *
     * @return array
     */
    public static function getUserCareers($userId)
    {
        $userId = (int) $userId;

        return Container::getEntityManager()->createQueryBuilder()
            ->select('c.id AS id', 'c.title AS title')
            ->from(UserCareer::class, 'uc')
            ->innerJoin('uc.career', 'c')
            ->where('uc.user = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('uc.createdAt', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * @param int $userId
     * @param int $careerId
     */
    public static function addUserCareer($userId, $careerId)
    {
        if ('true' !== api_get_setting('session.allow_career_users')) {
            return false;
        }

        if (false === self::userHasCareer($userId, $careerId)) {
            $params = ['user_id' => $userId, 'career_id' => $careerId, 'created_at' => api_get_utc_datetime(), 'updated_at' => api_get_utc_datetime()];
            $table = Database::get_main_table(TABLE_MAIN_USER_CAREER);
            Database::insert($table, $params);
        }

        return true;
    }

    /**
     * @param int   $userCareerId
     * @param array $data
     *
     * @return bool
     */
    public static function updateUserCareer($userCareerId, $data)
    {
        if ('true' !== api_get_setting('session.allow_career_users')) {
            return false;
        }

        $params = ['extra_data' => $data, 'updated_at' => api_get_utc_datetime()];
        $table = Database::get_main_table(TABLE_MAIN_USER_CAREER);
        Database::update(
            $table,
            $params,
            ['id = ?' => (int) $userCareerId]
        );

        return true;
    }

    /**
     * @param int $userId
     * @param int $careerId
     *
     * @return array
     */
    public static function getUserCareer($userId, $careerId)
    {
        $userId = (int) $userId;
        $careerId = (int) $careerId;
        $row = self::entityRowsQueryBuilder(UserCareer::class, 'uc')
            ->where('uc.user = :userId')
            ->andWhere('uc.career = :careerId')
            ->setParameter('userId', $userId)
            ->setParameter('careerId', $careerId)
            ->setMaxResults(1)
            ->getQuery()
            ->getArrayResult()[0] ?? null;

        return null === $row ? false : self::toLegacyEntityRow(UserCareer::class, $row);
    }

    /**
     * @param int $userId
     * @param int $careerId
     *
     * @return bool
     */
    public static function userHasCareer($userId, $careerId)
    {
        $userId = (int) $userId;
        $careerId = (int) $careerId;
        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(uc.id)')
            ->from(UserCareer::class, 'uc')
            ->where('uc.user = :userId')
            ->andWhere('uc.career = :careerId')
            ->setParameter('userId', $userId)
            ->setParameter('careerId', $careerId)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $count > 0;
    }

    /**
     * Administrators (platform administrators and global administrators) for the list of my_space/admin.php.
     *
     * @return array<int, array{user_id: string, lastname: string, firstname: string, email: string}>
     */
    public static function getAdministratorRows(bool $firstNameFirst): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('u.id AS user_id', 'u.lastname AS lastname', 'u.firstname AS firstname', 'u.email AS email')
            ->from(User::class, 'u')
            ->where('u.roles LIKE :admin OR u.roles LIKE :globalAdmin')
            ->setParameter('admin', '%ROLE_ADMIN%')
            ->setParameter('globalAdmin', '%ROLE_GLOBAL_ADMIN%')
        ;
        if ($firstNameFirst) {
            $qb->orderBy('u.firstname', 'ASC')->addOrderBy('u.lastname', 'ASC');
        } else {
            $qb->orderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC');
        }

        return $qb->getQuery()->getArrayResult();
    }

    /**
     * Active teachers (status 1) offered as tutors of a course in a session (session/session_course_edit.php).
     *
     * @param int|null $accessUrlId restrict to the users of this URL (multiple URLs), null on a single URL
     *
     * @return array<int, array{user_id: string, lastname: string, firstname: string, username: string}>
     */
    public static function getActiveTeacherRowsForTutorSelection(bool $firstNameFirst, ?int $accessUrlId): array
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('u.id AS user_id', 'u.lastname AS lastname', 'u.firstname AS firstname', 'u.username AS username')
            ->from(User::class, 'u')
            ->where('u.status = 1')
            ->andWhere('u.active = 1')
        ;
        if (null !== $accessUrlId) {
            $qb->innerJoin(AccessUrlRelUser::class, 'a', 'WITH', 'a.user = u')
                ->andWhere('IDENTITY(a.url) = :accessUrlId')
                ->setParameter('accessUrlId', $accessUrlId);
        }
        if ($firstNameFirst) {
            $qb->orderBy('u.firstname', 'ASC')->addOrderBy('u.lastname', 'ASC');
        } else {
            $qb->orderBy('u.lastname', 'ASC')->addOrderBy('u.firstname', 'ASC');
        }

        return $qb->addOrderBy('u.username', 'ASC')->getQuery()->getArrayResult();
    }

    /**
     * Sets the active column of a user, without logging or notifying anything (active_user of user_manager.ajax.php).
     */
    public static function setActiveColumn(int $userId, int $status): void
    {
        Container::getEntityManager()->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.active', ':active')
            ->where('u.id = :userId')
            ->setParameter('active', $status)
            ->setParameter('userId', $userId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Disables or enables a user.
     *
     * @param int $user_id
     * @param int $active  Enable or disable
     *
     * @return bool True on success, false on failure
     * @assert (-1,0) === false
     * @assert (1,1) === true
     */
    public static function change_active_state($user_id, $active)
    {
        $user_id = (int) $user_id;
        $active = (int) $active;

        if (empty($user_id)) {
            return false;
        }

        Container::getEntityManager()->createQueryBuilder()
            ->update(User::class, 'u')
            ->set('u.active', ':active')
            ->where('u.id = :userId')
            ->setParameter('active', $active)
            ->setParameter('userId', $user_id)
            ->getQuery()
            ->execute()
        ;
        $ev = LOG_USER_DISABLE;
        if (1 == $active) {
            $ev = LOG_USER_ENABLE;
        }
        Event::addEvent($ev, LOG_USER_ID, $user_id);

        return true;
    }

    /**
     * Get either a Gravatar URL or complete image tag for a specified email address.
     *
     * @param string $email The email address
     * @param int    $s     Size in pixels, defaults to 80px [ 1 - 2048 ]
     * @param string $d     Default imageset to use [ 404 | mm | identicon | monsterid | wavatar ]
     * @param string $r     Maximum rating (inclusive) [ g | pg | r | x ]
     * @param bool   $img   True to return a complete IMG tag False for just the URL
     * @param array  $atts  Optional, additional key/value attributes to include in the IMG tag
     *
     * @return string containing either just a URL or a complete image tag
     * @source http://gravatar.com/site/implement/images/php/
     */
    private static function getGravatar(
        $email,
        $s = 80,
        $d = 'mm',
        $r = 'g',
        $img = false,
        $atts = []
    ) {
        $url = 'http://www.gravatar.com/avatar/';
        if (!empty($_SERVER['HTTPS'])) {
            $url = 'https://secure.gravatar.com/avatar/';
        }
        $url .= md5(strtolower(trim($email)));
        $url .= "?s=$s&d=$d&r=$r";
        if ($img) {
            $url = '<img src="'.$url.'"';
            foreach ($atts as $key => $val) {
                $url .= ' '.$key.'="'.$val.'"';
            }
            $url .= ' />';
        }

        return $url;
    }

    /**
     * Count users in courses and if they have certificate.
     * This function is resource intensive.
     *
     * @return array
     * @throws Exception
     * @throws \Doctrine\DBAL\Exception
     */
    public static function countUsersWhoFinishedCourses()
    {
        $courses = [];
        $currentAccessUrlId = api_get_current_access_url_id();
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select('course.code AS code', 'course.id AS cid', 'IDENTITY(cru.user) AS user_id')
            ->from(CourseRelUser::class, 'cru')
            ->innerJoin('cru.course', 'course')
            ->innerJoin(AccessUrlRelUser::class, 'auru', 'WITH', 'cru.user = auru.user')
            ->innerJoin(AccessUrlRelCourse::class, 'aurc', 'WITH', 'course.id = IDENTITY(aurc.course)')
            ->where('IDENTITY(aurc.url) = :accessUrlId')
            ->setParameter('accessUrlId', (int) $currentAccessUrlId)
            ->orderBy('course.code', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;
        if (count($rows) > 0) {
            foreach ($rows as $row) {
                if (!isset($courses[$row['code']])) {
                    $courses[$row['code']] = [
                        'subscribed' => 0,
                        'finished' => 0,
                    ];
                }
                $courses[$row['code']]['subscribed']++;
                $entityManager = Database::getManager();
                $repository = $entityManager->getRepository(GradebookCategory::class);
                //todo check when have more than 1 gradebook
                /** @var GradebookCategory $gradebook */
                $gradebook = $repository->findOneBy(['course' => $row['cid']]);
                if (!empty($gradebook)) {
                    $finished = 0;
                    Database::getManager()->persist($gradebook);
                    $certificateRepo = $entityManager->getRepository(GradebookCertificate::class);
                    $finished = $certificateRepo->getCertificateByUserId($gradebook->getId(), $row['user_id']);
                    if (!empty($finished)) {
                        $courses[$row['code']]['finished']++;
                    }
                }
            }
        }
        return $courses;
    }

    /**
     * Count users in sessions and if they have certificate.
     * This function is resource intensive.
     *
     * @return array
     * @throws Exception
     * @throws \Doctrine\DBAL\Exception
     */
    public static function countUsersWhoFinishedCoursesInSessions()
    {
        $coursesInSessions = [];
        $currentAccessUrlId = (int) api_get_current_access_url_id();

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'course.id AS cid',
                'course.code AS code',
                'IDENTITY(srcru.session) AS session_id',
                'IDENTITY(srcru.user) AS user_id',
                'session.title AS title'
            )
            ->from(SessionRelCourseRelUser::class, 'srcru')
            ->innerJoin('srcru.course', 'course')
            ->innerJoin(AccessUrlRelSession::class, 'aurs', 'WITH', 'srcru.session = aurs.session')
            ->innerJoin('srcru.session', 'session')
            ->where('IDENTITY(aurs.url) = :accessUrlId')
            ->setParameter('accessUrlId', $currentAccessUrlId)
            ->orderBy('course.code', 'ASC')
            ->addOrderBy('session.title', 'ASC')
            ->getQuery()
            ->getArrayResult()
        ;
        if (0 === count($rows)) {
            return $coursesInSessions;
        }

        $entityManager = Database::getManager();
        $gradebookRepo = $entityManager->getRepository(GradebookCategory::class);
        $gbMeta = $entityManager->getClassMetadata(GradebookCategory::class);
        $certificateRepo = $entityManager->getRepository(GradebookCertificate::class);
        $gradebookCache = [];

        foreach ($rows as $row) {
            $courseId = (int) ($row['cid'] ?? 0);
            $sessionId = (int) ($row['session_id'] ?? 0);
            $userId = (int) ($row['user_id'] ?? 0);

            if ($courseId <= 0 || $sessionId <= 0 || $userId <= 0) {
                continue;
            }

            $index = $row['code'].' ('.$row['title'].')';

            if (!isset($coursesInSessions[$index])) {
                $coursesInSessions[$index] = [
                    'subscribed' => 0,
                    'finished' => 0,
                ];
            }

            $coursesInSessions[$index]['subscribed']++;
            $cacheKey = $courseId.':'.$sessionId;
            if (!array_key_exists($cacheKey, $gradebookCache)) {
                $criteria = [
                    'course' => $courseId,
                ];

                if ($gbMeta->hasAssociation('session')) {
                    $criteria['session'] = $entityManager->getReference(
                        SessionEntity::class,
                        $sessionId
                    );
                } elseif ($gbMeta->hasField('session')) {
                    $criteria['session'] = $sessionId;
                } elseif ($gbMeta->hasField('session_id')) {
                    $criteria['session_id'] = $sessionId;
                } elseif ($gbMeta->hasField('sid')) {
                    $criteria['sid'] = $sessionId;
                }

                $gradebookCache[$cacheKey] = $gradebookRepo->findOneBy($criteria) ?: null;
            }

            $gradebook = $gradebookCache[$cacheKey];
            if (null === $gradebook) {
                continue;
            }

            $certificate = $certificateRepo->getCertificateByUserId($gradebook->getId(), $userId);
            if (!empty($certificate)) {
                $coursesInSessions[$index]['finished']++;
            }
        }

        return $coursesInSessions;
    }

    public static function redirectToResetPassword($userId): void
    {
        if ('true' !== api_get_setting('security.force_renew_password_at_first_login')) {
            return;
        }
        $askPassword = self::get_extra_user_data_by_field(
            $userId,
            'ask_new_password'
        );
        if (!empty($askPassword) && isset($askPassword['ask_new_password']) &&
            1 === (int) $askPassword['ask_new_password']
        ) {
            $uniqueId = api_generate_secure_token();
            $userObj = api_get_user_entity($userId);
            $userObj->setConfirmationToken($uniqueId);
            $userObj->setPasswordRequestedAt(new \DateTime());
            Database::getManager()->persist($userObj);
            Database::getManager()->flush();
            $url = api_get_path(WEB_CODE_PATH).'auth/reset.php?token='.$uniqueId;
            api_location($url);
        }
    }

    public static function getAllowedUserStatusesForUserForm(): array
    {
        $userStatusConfig = [];

        if ('true' === api_get_setting('platform.user_status_show_options_enabled')) {
            $userStatusConfig = self::normalizeUserStatusSetting(
                api_get_setting('platform.user_status_show_option')
            );
        }

        if (
            'true' === api_get_setting('admin.user_status_option_only_for_admin_enabled') &&
            api_is_platform_admin()
        ) {
            $adminOnlyConfig = self::normalizeUserStatusSetting(
                api_get_setting('admin.user_status_option_show_only_for_admin')
            );

            if (!empty($adminOnlyConfig)) {
                $userStatusConfig = $adminOnlyConfig;
            }
        }

        $statusList = [];

        if (!empty($userStatusConfig)) {
            foreach ($userStatusConfig as $role => $enabled) {
                if (!$enabled) {
                    continue;
                }

                if (!defined($role)) {
                    continue;
                }

                $statusList[] = constant($role);
            }
        } else {
            $statusList = [
                COURSEMANAGER,
                STUDENT,
                DRH,
                SESSIONADMIN,
                STUDENT_BOSS,
                INVITEE,
            ];
        }

        return array_values(array_unique(array_map('intval', $statusList)));
    }

    public static function getAllowedRoleOptionsForUserForm(): array
    {
        $roleOptions = api_get_roles();
        $allowedStatuses = self::getAllowedUserStatusesForUserForm();
        $knownStatuses = [
            COURSEMANAGER,
            STUDENT,
            DRH,
            SESSIONADMIN,
            STUDENT_BOSS,
            INVITEE,
        ];

        $filtered = [];
        // Only a global admin registered in the topmost access URL of a tree may grant
        // ROLE_GLOBAL_ADMIN -- for anyone else the option is left off the form entirely,
        // not merely rejected on submit (areRolesAllowedInUserForm() re-checks this too).
        $canGrantGlobalAdmin = api_can_grant_global_admin_role();
        // Session managers reach the user forms too; only an administrator may grant ROLE_ADMIN.
        $canGrantAdmin = api_is_platform_admin();

        foreach ($roleOptions as $roleCode => $label) {
            $normalizedRole = api_normalize_role_code((string) $roleCode);

            if ('ROLE_GLOBAL_ADMIN' === $normalizedRole && !$canGrantGlobalAdmin) {
                continue;
            }

            if ('ROLE_ADMIN' === $normalizedRole && !$canGrantAdmin) {
                continue;
            }

            $mappedStatus = (int) api_status_from_roles([$normalizedRole]);

            if (in_array($mappedStatus, $knownStatuses, true)) {
                if (in_array($mappedStatus, $allowedStatuses, true)) {
                    $filtered[$roleCode] = $label;
                }

                continue;
            }

            $filtered[$roleCode] = $label;
        }

        return $filtered;
    }

    public static function areRolesAllowedInUserForm(array $roles): bool
    {
        $allowedRoles = array_keys(self::getAllowedRoleOptionsForUserForm());
        $allowedRoles = array_map('api_normalize_role_code', $allowedRoles);

        foreach ($roles as $role) {
            $normalizedRole = api_normalize_role_code((string) $role);

            if (!in_array($normalizedRole, $allowedRoles, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Adds the user-level filters of getUsersFollowedByUser() to a query selecting from User aliased "u".
     */
    private static function applyFollowedUsersFilters(
        QueryBuilder $qb,
        int $userStatus,
        ?int $active,
        string $keyword,
        ?string $lastConnectionDate
    ): void {
        if (!empty($userStatus)) {
            $qb->andWhere('u.status = :userStatus')->setParameter('userStatus', $userStatus);
        }

        if (null !== $active) {
            $qb->andWhere('u.active = :active')->setParameter('active', $active);
        }

        if ('' !== $keyword) {
            $conditions = [
                'u.username LIKE :keyword',
                'u.firstname LIKE :keyword',
                'u.lastname LIKE :keyword',
                'u.officialCode LIKE :keyword',
                'u.email LIKE :keyword',
                "CONCAT(u.firstname, ' ', u.lastname) LIKE :keyword",
                "CONCAT(u.lastname, ' ', u.firstname) LIKE :keyword",
            ];
            $qb->setParameter('keyword', '%'.$keyword.'%');

            $keywordParts = array_filter(explode(' ', $keyword));
            if (!empty($keywordParts)) {
                $conditions[] = "CONCAT(u.firstname, ' ', u.lastname) LIKE :keywordParts";
                $conditions[] = "CONCAT(u.lastname, ' ', u.firstname) LIKE :keywordParts";
                $qb->setParameter('keywordParts', '%'.implode('%', $keywordParts).'%');
            }
            $qb->andWhere('('.implode(' OR ', $conditions).')');
        }

        if (null !== $lastConnectionDate) {
            // Never connected, or last connection on or before the date.
            $qb
                ->andWhere('(u.lastLogin IS NULL OR u.lastLogin <= :lastConnectionDate)')
                ->setParameter('lastConnectionDate', $lastConnectionDate)
            ;
        }
    }

    private static function normalizeUserStatusSetting($value): array
    {
        if (is_array($value)) {
            return $value;
        }

        if (!is_string($value) || '' === trim($value)) {
            return [];
        }

        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $unserialized = @unserialize($value, ['allowed_classes' => false]);
        if (is_array($unserialized)) {
            return $unserialized;
        }

        return [];
    }

    private static function shouldAllowDrhAccessToAllStudents(
        $status,
        $userStatus,
        bool $applyReportingWorkflowSetting
    ): bool {
        if (!$applyReportingWorkflowSetting) {
            return false;
        }

        if ((int) $status !== DRH) {
            return false;
        }

        if (!self::isWorkflowSettingEnabled('hrm_allow_access_to_all_students')) {
            return false;
        }

        /*
         * The setting is limited to students.
         * If a caller explicitly asks for teachers or another status, keep the
         * existing assigned-users behavior.
         */
        if (!empty($userStatus) && (int) $userStatus !== STUDENT) {
            return false;
        }

        return true;
    }

    private static function isWorkflowSettingEnabled(string $variable): bool
    {
        $value = api_get_setting('workflows.'.$variable);

        if (true === $value || 1 === $value) {
            return true;
        }

        $normalized = strtolower(trim((string) $value));

        return 'true' === $normalized || '1' === $normalized;
    }
}
