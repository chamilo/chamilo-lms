<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Entity\Ticket;
use Chamilo\CoreBundle\Entity\TicketAssignedLog;
use Chamilo\CoreBundle\Entity\TicketCategory;
use Chamilo\CoreBundle\Entity\TicketCategoryRelUser;
use Chamilo\CoreBundle\Entity\TicketMessage;
use Chamilo\CoreBundle\Entity\TicketMessageAttachment;
use Chamilo\CoreBundle\Entity\TicketPriority;
use Chamilo\CoreBundle\Entity\TicketProject;
use Chamilo\CoreBundle\Entity\TicketRelUser;
use Chamilo\CoreBundle\Entity\TicketStatus;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\ValidationToken;
use Chamilo\CoreBundle\Enums\ObjectIcon;
use Chamilo\CoreBundle\Enums\StateIcon;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\ValidationTokenHelper;
use Chamilo\CourseBundle\Entity\CLp;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Class TicketManager.
 */
class TicketManager
{
    public const PRIORITY_NORMAL = 1;
    public const PRIORITY_HIGH = 2;
    public const PRIORITY_LOW = 3;

    public const SOURCE_EMAIL = 'MAI';
    public const SOURCE_PHONE = 'TEL';
    public const SOURCE_PLATFORM = 'PLA';
    public const SOURCE_PRESENTIAL = 'PRE';

    public const STATUS_NEW = 1;
    public const STATUS_PENDING = 2;
    public const STATUS_UNCONFIRMED = 3;
    public const STATUS_CLOSED = 4;
    public const STATUS_FORWARDED = 5;

    public function __construct()
    {
    }

    /**
     * Get categories of tickets.
     *
     * @param int    $projectId
     * @param string $order
     *
     * @return array
     */
    public static function get_all_tickets_categories($projectId, $order = '')
    {
        // The order is a "[category.]column [ASC|DESC]" string: only these columns are accepted, anything else
        // falls back to the default order.
        $orderFields = [
            'id' => 'category.id',
            'title' => 'category.title',
            'description' => 'category.description',
            'total_tickets' => 'category.totalTickets',
        ];
        $orderField = 'category.totalTickets';
        $orderDirection = 'DESC';
        if (
            !empty($order)
            && 1 === preg_match('/^\s*(?:category\.)?(\w+)(?:\s+(ASC|DESC))?\s*$/i', $order, $matches)
            && isset($orderFields[strtolower($matches[1])])
        ) {
            $orderField = $orderFields[strtolower($matches[1])];
            $orderDirection = strtoupper($matches[2] ?? 'ASC');
        }
        $projectId = (int) $projectId;
        $accessUrlId = Container::getAccessUrlUtil()->getCurrent()->getId();

        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'category.id AS id',
                'IDENTITY(category.project) AS project_id',
                'category.title AS title',
                'category.description AS description',
                'category.totalTickets AS total_tickets',
                'category.courseRequired AS course_required',
                'category.insertUserId AS sys_insert_user_id',
                'category.insertDateTime AS sys_insert_datetime',
                'category.lastEditUserId AS sys_lastedit_user_id',
                'category.lastEditDateTime AS sys_lastedit_datetime',
                'category.id AS category_id',
                'project.otherArea AS other_area',
                'project.email AS email'
            )
            ->from(TicketCategory::class, 'category')
            ->innerJoin('category.project', 'project')
            ->where('project.id = :projectId')
            ->orderBy($orderField, $orderDirection)
            ->setParameter('projectId', $projectId)
            ->getQuery()
            ->getArrayResult()
        ;

        $types = [];
        foreach ($rows as $row) {
            $row['course_required'] = (int) $row['course_required'];
            $row['sys_insert_datetime'] = self::toLegacyDate($row['sys_insert_datetime']);
            $row['sys_lastedit_datetime'] = self::toLegacyDate($row['sys_lastedit_datetime']);
            $types[] = $row;
        }

        return $types;
    }

    /**
     * @param $from
     * @param $numberItems
     * @param $column
     * @param $direction
     *
     * @return array
     */
    public static function getCategories($from, $numberItems, $column, $direction)
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'category.id AS id',
                'category.title AS title',
                'category.description AS description',
                'category.totalTickets AS total_tickets'
            )
            ->from(TicketCategory::class, 'category')
        ;

        $projectId = isset($_GET['project_id']) ? (int) $_GET['project_id'] : 0;
        if (!empty($projectId)) {
            $qb->where('IDENTITY(category.project) = :projectId')->setParameter('projectId', $projectId);
        }

        if (!in_array($direction, ['ASC', 'DESC'])) {
            $direction = 'ASC';
        }
        $column = (int) $column;
        $from = (int) $from;
        $numberItems = (int) $numberItems;

        $qb->setFirstResult($from)->setMaxResults($numberItems);

        $types = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $types[] = self::withNumericKeys($row);
        }

        return $types;
    }

    /**
     * @param int $id
     *
     * @return array the row (keys id, title, name, description, total_tickets, both named and numeric), or an
     *               empty array when the category does not exist (not false/null: callers test with empty())
     */
    public static function getCategory($id)
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'category.id AS id',
                'category.title AS title',
                'category.title AS name',
                'category.description AS description',
                'category.totalTickets AS total_tickets'
            )
            ->from(TicketCategory::class, 'category')
            ->where('category.id = :id')
            ->setParameter('id', (int) $id)
            ->getQuery()
            ->getArrayResult()
        ;

        return [] === $rows ? [] : self::withNumericKeys($rows[0]);
    }

    /**
     * @return int
     */
    public static function getCategoriesCount()
    {
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(category.id)')
            ->from(TicketCategory::class, 'category')
        ;
        $projectId = isset($_GET['project_id']) ? (int) $_GET['project_id'] : 0;
        if (!empty($projectId)) {
            $qb->where('IDENTITY(category.project) = :projectId')->setParameter('projectId', $projectId);
        }

        return $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @param int   $id
     * @param array $params
     */
    public static function updateCategory($id, $params)
    {
        $table = Database::get_main_table(TABLE_TICKET_CATEGORY);
        $id = (int) $id;
        Database::update($table, $params, ['id = ?' => $id]);
    }

    /**
     * @param array $params
     */
    public static function addCategory($params)
    {
        $table = Database::get_main_table(TABLE_TICKET_CATEGORY);
        Database::insert($table, $params);
    }

    /**
     * @param int $id
     *
     * @return bool
     */
    public static function deleteCategory($id)
    {
        $id = (int) $id;
        if (empty($id)) {
            return false;
        }

        $em = Container::getEntityManager();
        $em->createQueryBuilder()
            ->update(Ticket::class, 'ticket')
            ->set('ticket.category', 'NULL')
            ->where('IDENTITY(ticket.category) = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->execute()
        ;

        $em->createQueryBuilder()
            ->delete(TicketCategory::class, 'category')
            ->where('category.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->execute()
        ;

        return true;
    }

    /**
     * @param int   $categoryId
     * @param array $users
     *
     * @return bool
     */
    public static function addUsersToCategory($categoryId, $users)
    {
        if (empty($users) || empty($categoryId)) {
            return false;
        }

        $table = Database::get_main_table(TABLE_TICKET_CATEGORY_REL_USER);
        foreach ($users as $userId) {
            if (false === self::userIsAssignedToCategory($userId, $categoryId)) {
                $params = [
                    'category_id' => $categoryId,
                    'user_id' => $userId,
                ];
                Database::insert($table, $params);
            }
        }

        return true;
    }

    /**
     * @param int $userId
     * @param int $categoryId
     *
     * @return bool
     */
    public static function userIsAssignedToCategory($userId, $categoryId)
    {
        $count = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(rel.id)')
            ->from(TicketCategoryRelUser::class, 'rel')
            ->where('IDENTITY(rel.category) = :categoryId')
            ->andWhere('IDENTITY(rel.user) = :userId')
            ->setParameter('categoryId', (int) $categoryId)
            ->setParameter('userId', (int) $userId)
            ->getQuery()
            ->getSingleScalarResult()
        ;

        return (int) $count > 0;
    }

    /**
     * @param int $categoryId
     *
     * @return array
     */
    public static function getUsersInCategory($categoryId)
    {
        return Container::getEntityManager()->createQueryBuilder()
            ->select(
                'rel.id AS id',
                'IDENTITY(rel.category) AS category_id',
                'IDENTITY(rel.user) AS user_id'
            )
            ->from(TicketCategoryRelUser::class, 'rel')
            ->where('IDENTITY(rel.category) = :categoryId')
            ->setParameter('categoryId', (int) $categoryId)
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * @param int $categoryId
     */
    public static function deleteAllUserInCategory($categoryId)
    {
        Container::getEntityManager()->createQueryBuilder()
            ->delete(TicketCategoryRelUser::class, 'rel')
            ->where('IDENTITY(rel.category) = :categoryId')
            ->setParameter('categoryId', (int) $categoryId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * Get all possible tickets statuses.
     *
     * @return array
     */
    public static function get_all_tickets_status()
    {
        return Container::getEntityManager()->createQueryBuilder()
            ->select(
                'status.id AS id',
                'IDENTITY(status.accessUrl) AS access_url_id',
                'status.code AS code',
                'status.title AS title',
                'status.description AS description'
            )
            ->from(TicketStatus::class, 'status')
            ->getQuery()
            ->getArrayResult()
        ;
    }

    /**
     * Inserts a new ticket in the corresponding tables.
     *
     * @param int      $category_id
     * @param int      $course_id
     * @param int      $sessionId
     * @param int      $project_id
     * @param string   $other_area
     * @param string   $subject
     * @param string   $content
     * @param string   $personalEmail
     * @param array    $fileAttachments
     * @param string   $source
     * @param string   $priority
     * @param string   $status
     * @param int|null $assignedUserId
     * @param int      $exerciseId
     * @param int      $lpId
     *
     * @return bool
     */
    public static function add(
        $category_id,
        $course_id,
        $sessionId,
        $project_id,
        $other_area,
        $subject,
        $content,
        $personalEmail = '',
        $fileAttachments = [],
        $source = '',
        $priority = '',
        $status = '',
        $assignedUserId = null,
        $exerciseId = null,
        $lpId = null
    ) {
        $table_support_tickets = Database::get_main_table(TABLE_TICKET_TICKET);
        $table_support_category = Database::get_main_table(TABLE_TICKET_CATEGORY);

        if (empty($category_id)) {
            return false;
        }

        $currentUserId = api_get_user_id();
        $currentUserInfo = api_get_user_info();
        $now = api_get_utc_datetime();
        $course_id = (int) $course_id;
        $category_id = (int) $category_id;
        $project_id = (int) $project_id;
        $priority = empty($priority) ? self::PRIORITY_NORMAL : (int) $priority;

        if ('' === $status) {
            $status = self::STATUS_NEW;
            if ($other_area > 0) {
                $status = self::STATUS_FORWARDED;
            }
        }

        if (empty($assignedUserId)) {
            $usersInCategory = self::getUsersInCategory($category_id);
            if (!empty($usersInCategory) && count($usersInCategory) > 0) {
                $userCategoryInfo = $usersInCategory[0];
                if (isset($userCategoryInfo['user_id'])) {
                    $assignedUserId = $userCategoryInfo['user_id'];
                }
            }
        }

        $assignedUserInfo = [];
        if (!empty($assignedUserId)) {
            $assignedUserInfo = api_get_user_info($assignedUserId);
            if (empty($assignedUserInfo)) {
                return false;
            }
        }

        // insert_ticket
        $params = [
            'project_id' => $project_id,
            'category_id' => $category_id,
            'priority_id' => $priority,
            'personal_email' => $personalEmail,
            'status_id' => $status,
            'start_date' => $now,
            'sys_insert_user_id' => $currentUserId,
            'sys_insert_datetime' => $now,
            'sys_lastedit_user_id' => $currentUserId,
            'sys_lastedit_datetime' => $now,
            'source' => $source,
            'assigned_last_user' => $assignedUserId,
            'subject' => $subject,
            'message' => $content,
            'code' => '',
            'total_messages' => 0,
            'access_url_id' => Container::getAccessUrlUtil()->getCurrent()->getId(),
        ];

        if (!empty($exerciseId)) {
            $params['exercise_id'] = $exerciseId;
        }

        if (!empty($lpId)) {
            $params['lp_id'] = $lpId;
        }
        if (!empty($course_id)) {
            $params['course_id'] = $course_id;
        }

        if (!empty($sessionId)) {
            $params['session_id'] = $sessionId;
        }
        $ticketId = Database::insert($table_support_tickets, $params);

        if ($ticketId) {
            self::subscribeUserToTicket($ticketId, $currentUserId);
            $ticket_code = 'A'.str_pad($ticketId, 11, '0', STR_PAD_LEFT);
            $titleCreated = sprintf(
                get_lang('Ticket %s created'),
                $ticket_code
            );

            Display::addFlash(Display::return_message(
                $titleCreated,
                'normal',
                false
            ));

            if (0 != $assignedUserId) {
                self::assignTicketToUser(
                    $ticketId,
                    $assignedUserId
                );

                Display::addFlash(Display::return_message(
                    sprintf(
                        get_lang('Ticket <b>#%s</b> assigned to user <b>%s</b>'),
                        $ticket_code,
                        $assignedUserInfo['complete_name']
                    ),
                    'normal',
                    false
                ));
            }

            if (!empty($fileAttachments)) {
                $attachmentCount = 0;
                foreach ($fileAttachments as $attach) {
                    if (!empty($attach['tmp_name'])) {
                        $attachmentCount++;
                    }
                }
                if ($attachmentCount > 0) {
                    self::insertMessage(
                        $ticketId,
                        '',
                        '',
                        $fileAttachments,
                        $currentUserId
                    );
                }
            }

            // Update code
            $em = Container::getEntityManager();
            $em->createQueryBuilder()
                ->update(Ticket::class, 'ticket')
                ->set('ticket.code', ':code')
                ->where('ticket.id = :id')
                ->setParameter('code', $ticket_code)
                ->setParameter('id', (int) $ticketId)
                ->getQuery()
                ->execute()
            ;

            // Update total
            $em->createQueryBuilder()
                ->update(TicketCategory::class, 'category')
                ->set('category.totalTickets', 'category.totalTickets + 1')
                ->where('category.id = :id')
                ->setParameter('id', $category_id)
                ->getQuery()
                ->execute()
            ;

            $helpDeskMessage =
                '<table>
                        <tr>
                            <td width="100px"><b>'.get_lang('User').'</b></td>
                            <td width="400px">'.htmlspecialchars((string) ($currentUserInfo['complete_name'] ?? ''), ENT_QUOTES).'</td>
                        </tr>
                        <tr>
                            <td width="100px"><b>'.get_lang('Username').'</b></td>
                            <td width="400px">'.htmlspecialchars((string) ($currentUserInfo['username'] ?? ''), ENT_QUOTES).'</td>
                        </tr>
                        <tr>
                            <td width="100px"><b>'.get_lang('E-mail').'</b></td>
                            <td width="400px">'.htmlspecialchars((string) ($currentUserInfo['email'] ?? ''), ENT_QUOTES).'</td>
                        </tr>
                        <tr>
                            <td width="100px"><b>'.get_lang('Phone').'</b></td>
                            <td width="400px">'.htmlspecialchars((string) ($currentUserInfo['phone'] ?? ''), ENT_QUOTES).'</td>
                        </tr>
                        <tr>
                            <td width="100px"><b>'.get_lang('Date').'</b></td>
                            <td width="400px">'.api_convert_and_format_date($now, DATE_TIME_FORMAT_LONG).'</td>
                        </tr>
                        <tr>
                            <td width="100px"><b>'.get_lang('Title').'</b></td>
                            <td width="400px">'.Security::remove_XSS($subject).'</td>
                        </tr>
                        <tr>
                            <td width="100px"><b>'.get_lang('Description').'</b></td>
                            <td width="400px">'.Security::remove_XSS($content).'</td>
                        </tr>
                    </table>';

            if (0 != $assignedUserId) {
                $href = api_get_path(WEB_CODE_PATH).'ticket/ticket_details.php?ticket_id='.$ticketId;
                $helpDeskMessage .= sprintf(
                    get_lang("Ticket assigned to %s. Follow-up at <a href='%s'>#%s</a>."),
                    htmlspecialchars((string) $assignedUserInfo['complete_name'], ENT_QUOTES),
                    $href,
                    $ticketId
                );
            }

            if (empty($category_id)) {
                if ('true' === api_get_setting('ticket_send_warning_to_all_admins')) {
                    $warningSubject = sprintf(
                        get_lang('Ticket %s was created without a category'),
                        $ticket_code
                    );
                    Display::addFlash(Display::return_message($warningSubject));

                    $admins = UserManager::get_all_administrators();
                    foreach ($admins as $userId => $data) {
                        if ($data['active']) {
                            MessageManager::send_message_simple(
                                $userId,
                                $warningSubject,
                                $helpDeskMessage
                            );
                        }
                    }
                }
            } else {
                $categoryInfo = self::getCategory($category_id);
                $usersInCategory = self::getUsersInCategory($category_id);
                $message = '<h2>'.get_lang('Ticket info').'</h2><br />'.$helpDeskMessage;

                if ('true' === api_get_setting('ticket_warn_admin_no_user_in_category')) {
                    $usersInCategory = self::getUsersInCategory($category_id);
                    if (empty($usersInCategory)) {
                        $subject = sprintf(
                            get_lang('Warning: No one has been assigned to category %s'),
                            $categoryInfo['title']
                        );

                        if ('true' === api_get_setting('ticket_send_warning_to_all_admins')) {
                            Display::addFlash(Display::return_message(
                                sprintf(
                                    get_lang(
                                        'A notification was sent to the administrators to report this category has no user assigned'
                                    ),
                                    $categoryInfo['title']
                                ),
                                null,
                                false
                            ));

                            $admins = UserManager::get_all_administrators();
                            foreach ($admins as $userId => $data) {
                                if ($data['active']) {
                                    self::sendNotification(
                                        $ticketId,
                                        $subject,
                                        $message,
                                        $userId
                                    );
                                }
                            }
                        } else {
                            Display::addFlash(Display::return_message($subject));
                        }
                    }
                }

                // Send notification to all users
                if (!empty($usersInCategory)) {
                    foreach ($usersInCategory as $data) {
                        if ($data['user_id'] && $data['user_id'] !== $currentUserId) {
                            self::sendNotification(
                                $ticketId,
                                $titleCreated,
                                $helpDeskMessage,
                                $data['user_id']
                            );
                        }
                    }
                }
            }

            if (!empty($personalEmail)) {
                api_mail_html(
                    get_lang('Virtual support'),
                    $personalEmail,
                    get_lang('The incident has been sent to the virtual support team again'),
                    $helpDeskMessage
                );
            }

            self::sendNotification(
                $ticketId,
                $titleCreated,
                $helpDeskMessage
            );

            return true;
        }

        return false;
    }

    /**
     * Assign ticket to admin.
     *
     * @param int $ticketId
     * @param int $userId
     *
     * @return bool
     */
    public static function assignTicketToUser(
        $ticketId,
        $userId
    ) {
        $ticketId = (int) $ticketId;
        $userId = (int) $userId;

        if (empty($ticketId)) {
            return false;
        }

        $ticket = self::get_ticket_detail_by_id($ticketId);

        if ($ticket) {
            Container::getEntityManager()->createQueryBuilder()
                ->update(Ticket::class, 'ticket')
                ->set('ticket.assignedLastUser', ':userId')
                ->where('ticket.id = :id')
                ->setParameter('userId', $userId)
                ->setParameter('id', $ticketId)
                ->getQuery()
                ->execute()
            ;

            $table = Database::get_main_table(TABLE_TICKET_ASSIGNED_LOG);
            $params = [
                'ticket_id' => $ticketId,
                'user_id' => $userId,
                'sys_insert_user_id' => api_get_user_id(),
                'assigned_date' => api_get_utc_datetime(),
            ];
            Database::insert($table, $params);

            return true;
        } else {
            return false;
        }
    }

    /**
     * Insert message between Users and Admins.
     *
     * @param int    $ticketId
     * @param string $subject
     * @param string $content
     * @param array  $fileAttachments
     * @param int    $userId
     * @param string $status
     * @param bool   $sendConfirmation
     *
     * @return bool false (and nothing is stored) when a file has an upload error other than "no file";
     *              true once the message is stored and counted
     */
    public static function insertMessage(
        $ticketId,
        $subject,
        $content,
        $fileAttachments,
        $userId,
        $status = 'NOL',
        $sendConfirmation = false
    ) {
        $ticketId = (int) $ticketId;
        $userId = (int) $userId;
        $table_support_messages = Database::get_main_table(TABLE_TICKET_MESSAGE);
        $table_support_tickets = Database::get_main_table(TABLE_TICKET_TICKET);
        if ($sendConfirmation) {
            $form =
                '<form action="ticket_details.php?ticket_id='.$ticketId.'" id="confirmticket" method="POST" >
                     <p>'.get_lang('Was this answer satisfactory?').'</p>
                     <button class="btn btn--primary responseyes" name="response" id="responseyes" value="1">'.
                get_lang('Yes').'</button>
                     <button class="btn btn--danger responseno" name="response" id="responseno" value="0">'.
                get_lang('No').'</button>
                 </form>';
            $content .= $form;
        }

        // Reject the whole message on an upload error before anything is written ("no file" entries are ignored).
        if (is_array($fileAttachments)) {
            foreach ($fileAttachments as $file_attach) {
                if (0 != $file_attach['error'] && UPLOAD_ERR_NO_FILE != $file_attach['error']) {
                    return false;
                }
            }
        }

        $now = api_get_utc_datetime();

        $params = [
            'ticket_id' => $ticketId,
            'subject' => $subject,
            'message' => $content,
            'ip_address' => api_get_real_ip(),
            'sys_insert_user_id' => $userId,
            'sys_insert_datetime' => $now,
            'sys_lastedit_user_id' => $userId,
            'sys_lastedit_datetime' => $now,
            'status' => $status,
        ];
        $messageId = Database::insert($table_support_messages, $params);
        if ($messageId) {
            // update_total_message
            $em = Container::getEntityManager();
            $em->createQueryBuilder()
                ->update(Ticket::class, 'ticket')
                ->set('ticket.lastEditUserId', ':userId')
                ->set('ticket.lastEditDateTime', ':now')
                ->set(
                    'ticket.totalMessages',
                    '(SELECT COUNT(message.id) FROM '.TicketMessage::class.' message WHERE IDENTITY(message.ticket) = :id)'
                )
                ->where('ticket.id = :id')
                ->setParameter('userId', $userId)
                ->setParameter('now', $now)
                ->setParameter('id', $ticketId)
                ->getQuery()
                ->execute()
            ;

            if (is_array($fileAttachments)) {
                foreach ($fileAttachments as $file_attach) {
                    if (0 == $file_attach['error']) {
                        // A refused attachment (e.g. prohibited extension) is reported by a flash message; the
                        // message itself is kept.
                        self::saveMessageAttachmentFile(
                            $file_attach,
                            $ticketId,
                            $messageId
                        );
                    }
                }
            }

            if (!self::isUserSubscribedToTicket($ticketId, $userId)) {
                self::subscribeUserToTicket($ticketId, $userId);
            }
        }

        return true;
    }

    /**
     * Attachment files when a message is sent.
     *
     * @throws \Doctrine\ORM\ORMException
     * @throws \Doctrine\ORM\OptimisticLockException
     * @throws \Doctrine\ORM\TransactionRequiredException
     */
    public static function saveMessageAttachmentFile(
        $fileAttach,
        $ticketId,
        $messageId
    ): bool {
        if (!is_array($fileAttach) || UPLOAD_ERR_OK != $fileAttach['error']) {
            return false;
        }

        $em = Database::getManager();

        $ticket = $em->find(Ticket::class, $ticketId);
        $message = $em->find(TicketMessage::class, $messageId);

        $newFileName = add_ext_on_mime(
            stripslashes($fileAttach['name']),
            $fileAttach['type']
        );

        $fileName = $fileAttach['name'];

        if (!filter_extension($newFileName)) {
            Display::addFlash(
                Display::return_message(
                    get_lang('File upload failed: this file extension or file type is prohibited'),
                    'error'
                )
            );

            return false;
        }

        $currentUser = api_get_user_entity();

        $repo = Container::getTicketMessageAttachmentRepository();
        $attachment = (new TicketMessageAttachment())
            ->setFilename($fileName)
            ->setPath(uniqid('ticket_message', true))
            ->setMessage($message)
            ->setSize((int) $fileAttach['size'])
            ->setTicket($ticket)
            ->setInsertUserId($currentUser->getId())
            ->setInsertDateTime(api_get_utc_datetime(null, false, true))
            ->setParent($currentUser)
        ;

        if (null !== $ticket->getAssignedLastUser()) {
            $attachment->addUserLink($ticket->getAssignedLastUser());
        }

        $em->persist($attachment);
        $em->flush();

        $file = new UploadedFile($fileAttach['tmp_name'], $fileAttach['name'], $fileAttach['type'], $fileAttach['error']);

        $repo->addFile($attachment, $file);

        return true;
    }

    /**
     * Get tickets by userId.
     *
     * @param int $from
     * @param int $number_of_items
     * @param $column
     * @param $direction
     *
     * @return array
     */
    public static function getTicketsByCurrentUser($from, $number_of_items, $column, $direction)
    {
        $table_support_category = Database::get_main_table(TABLE_TICKET_CATEGORY);
        $table_support_tickets = Database::get_main_table(TABLE_TICKET_TICKET);
        $table_support_priority = Database::get_main_table(TABLE_TICKET_PRIORITY);
        $table_support_status = Database::get_main_table(TABLE_TICKET_STATUS);
        $direction = strtoupper(trim((string) $direction));
        if (!in_array($direction, ['ASC', 'DESC'], true)) {
            $direction = 'DESC';
        }
        $from = (int) $from;
        $number_of_items = (int) $number_of_items;
        $userId = api_get_user_id();
        $userInfo = api_get_user_info($userId);
        $accessUrlId = Container::getAccessUrlUtil()->getCurrent()->getId();

        if (empty($userInfo)) {
            return [];
        }
        $isAdmin = UserManager::is_admin($userId);

        if (!isset($_GET['project_id'])) {
            $projectId = 1;
        } else {
            $projectId = (int) $_GET['project_id'];
        }

        switch ($column) {
            case 0:
                $column = 'ticket_id';
                break;
            case 1:
                $column = 'status_title';
                break;
            case 2:
                $column = 'start_date';
                break;
            case 3:
                $column = 'sys_lastedit_datetime';
                break;
            case 4:
                $column = 'category_title';
                break;
            case 5:
                $column = 'sys_insert_user_id';
                break;
            case 6:
                $column = 'assigned_last_user';
                break;
            case 7:
                $column = 'total_messages';
                break;
            case 8:
                $column = 'subject';
                break;
            default:
                $column = 'ticket_id';
        }

        [$conditions, $params] = self::getTicketListConditions($userId, (int) $accessUrlId, $projectId);

        $sql = "SELECT DISTINCT
                ticket.*,
                ticket.id ticket_id,
                status.title AS status_title,
                cat.title AS category_title,
                priority.title AS priority_title
            FROM $table_support_tickets ticket
            LEFT JOIN $table_support_category cat
            ON (cat.id = ticket.category_id)
            INNER JOIN $table_support_priority priority
            ON (ticket.priority_id = priority.id)
            INNER JOIN $table_support_status status
            ON (ticket.status_id = status.id)
            WHERE 1=1 $conditions";
        $sql .= " ORDER BY $column $direction";
        $sql = Database::addLimit($sql, $number_of_items, $from);

        $result = Database::getManager()->getConnection()->executeQuery($sql, $params);
        $tickets = [];
        $webPath = api_get_path(WEB_PATH);
        while ($row = $result->fetchAssociative()) {
            $userInfo = api_get_user_info($row['sys_insert_user_id']);
            $hrefUser = $webPath.'main/admin/user_information.php?user_id='.$userInfo['user_id'];
            $name = "<a href='$hrefUser'> {$userInfo['complete_name_with_username']} </a>";
            if (0 != $row['assigned_last_user']) {
                $assignedUserInfo = api_get_user_info($row['assigned_last_user']);
                if (!empty($assignedUserInfo)) {
                    $hrefResp = $webPath.'main/admin/user_information.php?user_id='.$assignedUserInfo['user_id'];
                    $row['assigned_last_user'] = "<a href='$hrefResp'> {$assignedUserInfo['complete_name_with_username']} </a>";
                } else {
                    $row['assigned_last_user'] = get_lang('Unknown user');
                }
            } else {
                if (self::STATUS_FORWARDED !== $row['status_id']) {
                    $row['assigned_last_user'] = '<span style="color:#ff0000;">'.get_lang('To be assigned').'</span>';
                } else {
                    $row['assigned_last_user'] = '<span style="color:#00ff00;">'.get_lang('Message resent').'</span>';
                }
            }

            switch ($row['source']) {
                case self::SOURCE_PRESENTIAL:
                    $img_source = ObjectIcon::USER;
                    break;
                case self::SOURCE_EMAIL:
                    $img_source = ObjectIcon::EMAIL;
                    break;
                case self::SOURCE_PHONE:
                    $img_source = ObjectIcon::PHONE;
                    break;
                default:
                    $img_source = ObjectIcon::TICKET;
                    break;
            }

            $row['start_date'] = Display::dateToStringAgoAndLongDate($row['start_date']);
            $row['sys_lastedit_datetime'] = Display::dateToStringAgoAndLongDate($row['sys_lastedit_datetime']);

            $icon = Display::getMdiIcon(
                $img_source,
                'ch-tool-icon',
                'margin-inline-end: 10px; float: inline-start;',
                ICON_SIZE_SMALL,
                get_lang('Information'),
            );

            $icon .= '<a href="ticket_details.php?ticket_id='.$row['id'].'">'.$row['code'].'</a>';

            if ($isAdmin) {
                $ticket = [
                    $icon.' '.Security::remove_XSS($row['subject']),
                    $row['status_title'],
                    $row['start_date'],
                    $row['sys_lastedit_datetime'],
                    $row['category_title'],
                    $name,
                    $row['assigned_last_user'],
                    $row['total_messages'],
                ];
            } else {
                $ticket = [
                    $icon.' '.Security::remove_XSS($row['subject']),
                    $row['status_title'],
                    $row['start_date'],
                    $row['sys_lastedit_datetime'],
                    $row['category_title'],
                ];
            }
            if ($isAdmin) {
                $ticket['0'] .= '&nbsp;&nbsp;<a
                href="javascript:void(0)"
                onclick="load_history_ticket(\'div_'.$row['ticket_id'].'\','.$row['ticket_id'].')">
                    <a
                        onclick="load_course_list(\'div_'.$row['ticket_id'].'\','.$row['ticket_id'].')"
					    onmouseover="clear_course_list (\'div_'.$row['ticket_id'].'\')"
					    title="'.get_lang('History').'"
					    alt="'.get_lang('History').'"
                    >
                    '.Display::getMdiIcon('history').'
                    </a>

					<div class="blackboard_hide" id="div_'.$row['ticket_id'].'">&nbsp;&nbsp;</div>
					</a>&nbsp;&nbsp;';
            }
            $tickets[] = $ticket;
        }

        return $tickets;
    }

    /**
     * @return int
     */
    public static function getTotalTicketsCurrentUser()
    {
        $table_support_category = Database::get_main_table(TABLE_TICKET_CATEGORY);
        $table_support_tickets = Database::get_main_table(TABLE_TICKET_TICKET);
        $table_support_priority = Database::get_main_table(TABLE_TICKET_PRIORITY);
        $table_support_status = Database::get_main_table(TABLE_TICKET_STATUS);

        $userInfo = api_get_user_info();
        if (empty($userInfo)) {
            return 0;
        }
        $userId = $userInfo['id'];

        if (!isset($_GET['project_id'])) {
            $projectId = 1;
        } else {
            $projectId = (int) $_GET['project_id'];
        }

        $accessUrlId = Container::getAccessUrlUtil()->getCurrent()->getId();

        [$conditions, $params] = self::getTicketListConditions((int) $userId, (int) $accessUrlId, $projectId);

        // Same FROM/JOINs and same conditions as getTicketsByCurrentUser(): the total is the list's row count.
        $sql = "SELECT COUNT(DISTINCT ticket.id) AS total
                FROM $table_support_tickets ticket
                LEFT JOIN $table_support_category cat
                ON (cat.id = ticket.category_id)
                INNER JOIN $table_support_priority priority
                ON (ticket.priority_id = priority.id)
                INNER JOIN $table_support_status status
                ON (ticket.status_id = status.id)
                WHERE 1 = 1 $conditions";

        $total = Database::getManager()->getConnection()->fetchOne($sql, $params);

        return (int) $total;
    }

    /**
     * Builds the access-control and search conditions shared by getTicketsByCurrentUser() and
     * getTotalTicketsCurrentUser(), so that the count always matches the rows listed.
     * The tickets must be selected as "ticket", joined to "cat", "priority" and "status".
     * Every user-provided value is a bound parameter (positional).
     *
     * Non-admins (users whose role is not allowed in the project) only see tickets they created or are assigned to.
     *
     * @return array{0: string, 1: array} SQL fragment starting with " AND ..." and its parameters
     */
    private static function getTicketListConditions(int $userId, int $accessUrlId, int $projectId): array
    {
        $params = [];
        $sql = ' AND ticket.access_url_id = ? ';
        $params[] = $accessUrlId;

        // Check if a role was set to the project
        if (false == self::userIsAllowInProject($projectId)) {
            $sql .= ' AND (ticket.assigned_last_user = ? OR ticket.sys_insert_user_id = ?) ';
            $params[] = $userId;
            $params[] = $userId;
        }

        $getTrimmed = static function (string $name): string {
            return isset($_GET[$name]) && is_scalar($_GET[$name]) ? trim((string) $_GET[$name]) : '';
        };

        // Search simple
        $keyword = $getTrimmed('keyword');
        if ('' !== $keyword) {
            // PostgreSQL has no LIKE on a number: the ticket id is compared as text there.
            $ticketId = Database::getManager()->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform ? 'CAST(ticket.id AS TEXT)' : 'ticket.id';
            $sql .= " AND (
                      $ticketId LIKE ? OR
                      ticket.code LIKE ? OR
                      ticket.subject LIKE ? OR
                      ticket.message LIKE ? OR
                      ticket.keyword LIKE ? OR
                      ticket.source LIKE ? OR
                      cat.title LIKE ? OR
                      status.title LIKE ? OR
                      priority.title LIKE ? OR
                      ticket.personal_email LIKE ?
            )";
            for ($i = 0; $i < 10; $i++) {
                $params[] = '%'.$keyword.'%';
            }
        }

        $filters = [
            'project_id' => 'ticket.project_id',
            'keyword_category' => 'ticket.category_id',
            'keyword_assigned_to' => 'ticket.assigned_last_user',
            'keyword_source' => 'ticket.source',
            'keyword_status' => 'ticket.status_id',
            'keyword_priority' => 'ticket.priority_id',
        ];
        foreach ($filters as $name => $column) {
            $data = $getTrimmed($name);
            if ('' !== $data && '0' !== $data) {
                $sql .= " AND $column = ? ";
                $params[] = $data;
            }
        }

        // Search advanced: dd/mm/YYYY input compared as real dates; a value that is not a date is ignored.
        $start = self::parseTicketFilterDate($getTrimmed('keyword_start_date_start'));
        $end = self::parseTicketFilterDate($getTrimmed('keyword_start_date_end'));
        if (null !== $start) {
            // Whole days, written as a range on the column (no database-specific DATE() on it).
            $sql .= ' AND ticket.start_date >= ? ';
            $params[] = $start.' 00:00:00';
            if (null !== $end) {
                $sql .= ' AND ticket.start_date < ? ';
                $params[] = (new DateTimeImmutable($end.' 00:00:00', new DateTimeZone('UTC')))->modify('+1 day')->format('Y-m-d H:i:s');
            }
        }

        $course = $getTrimmed('keyword_course');
        if ('' !== $course) {
            $sql .= ' AND ticket.course_id IN (
                     SELECT id FROM '.Database::get_main_table(TABLE_MAIN_COURSE).'
                     WHERE (title LIKE ? OR code LIKE ? OR visual_code LIKE ?)
            )';
            for ($i = 0; $i < 3; $i++) {
                $params[] = '%'.$course.'%';
            }
        }

        return [$sql, $params];
    }

    /**
     * The day after a "Y-m-d" date, as "Y-m-d".
     */
    private static function dayAfter(string $date): string
    {
        return (new DateTime($date))->modify('+1 day')->format('Y-m-d');
    }

    /**
     * DQL hydrates datetime columns as DateTime objects, while the raw rows used to carry "Y-m-d H:i:s" strings.
     */
    private static function toLegacyDate(?DateTimeInterface $date): ?string
    {
        return $date?->format('Y-m-d H:i:s');
    }

    /**
     * Same shape as Database::fetch_array(): the associative row followed by the same values under numeric keys.
     */
    private static function withNumericKeys(array $row): array
    {
        return array_merge($row, array_values($row));
    }

    /**
     * Converts a dd/mm/YYYY string to YYYY-mm-dd, or null when it is empty or not a real date.
     */
    private static function parseTicketFilterDate(string $value): ?string
    {
        if ('' === $value) {
            return null;
        }
        $date = DateTime::createFromFormat('!d/m/Y', $value);
        $errors = DateTime::getLastErrors();
        if (false === $date || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        return $date->format('Y-m-d');
    }

    /**
     * @param int $id
     *
     * @return false|TicketMessageAttachment
     */
    public static function getTicketMessageAttachment($id)
    {
        $id = (int) $id;
        $em = Database::getManager();
        $item = $em->getRepository(TicketMessageAttachment::class)->find($id);
        if ($item) {
            return $item;
        }

        return false;
    }

    /**
     * @param int $id
     *
     * @return TicketMessageAttachment[]|false the attachments of the ticket, or false (not an empty array) when it
     *                                          has none
     */
    public static function getTicketMessageAttachmentsByTicketId($id)
    {
        $id = (int) $id;
        $em = Database::getManager();
        $items = $em->getRepository(TicketMessageAttachment::class)->findBy(['ticket' => $id]);
        if ($items) {
            return $items;
        }

        return false;
    }

    /**
     * Ticket row ('ticket', whose 'title' is the category title, NULL for a ticket without category), its author
     * ('user') and its visible messages ('messages': message columns, with 'id' and 'message_id' being the message
     * id, plus 'user_id', 'admin', 'user_info' and 'attachments').
     *
     * @param int $ticketId
     *
     * @return array empty when the ticket does not exist
     */
    public static function get_ticket_detail_by_id($ticketId)
    {
        $attachmentRepo = Container::getTicketMessageAttachmentRepository();

        $ticketId = (int) $ticketId;
        $table_support_category = Database::get_main_table(TABLE_TICKET_CATEGORY);
        $table_support_tickets = Database::get_main_table(TABLE_TICKET_TICKET);
        $table_support_priority = Database::get_main_table(TABLE_TICKET_PRIORITY);
        $table_support_status = Database::get_main_table(TABLE_TICKET_STATUS);
        $table_support_messages = Database::get_main_table(TABLE_TICKET_MESSAGE);
        $table_main_user = Database::get_main_table(TABLE_MAIN_USER);

        $em = Container::getEntityManager();
        $rows = $em->createQueryBuilder()
            ->select(
                'ticket.id AS id',
                'IDENTITY(ticket.project) AS project_id',
                'IDENTITY(ticket.category) AS category_id',
                'IDENTITY(ticket.priority) AS priority_id',
                'IDENTITY(ticket.course) AS course_id',
                'IDENTITY(ticket.session) AS session_id',
                'IDENTITY(ticket.assignedLastUser) AS assigned_last_user',
                'IDENTITY(ticket.status) AS status_id',
                'IDENTITY(ticket.accessUrl) AS access_url_id',
                'ticket.code AS code',
                'ticket.subject AS subject',
                'ticket.message AS message',
                'ticket.personalEmail AS personal_email',
                'ticket.totalMessages AS total_messages',
                'ticket.keyword AS keyword',
                'ticket.source AS source',
                'ticket.startDate AS start_date',
                'ticket.endDate AS end_date',
                'ticket.insertUserId AS sys_insert_user_id',
                'ticket.insertDateTime AS sys_insert_datetime',
                'ticket.lastEditUserId AS sys_lastedit_user_id',
                'ticket.lastEditDateTime AS sys_lastedit_datetime',
                'ticket.exerciseId AS exercise_id',
                'ticket.lpId AS lp_id',
                'cat.title AS title',
                'ticketStatus.title AS status',
                'ticketPriority.title AS priority'
            )
            ->from(Ticket::class, 'ticket')
            ->leftJoin('ticket.category', 'cat')
            ->innerJoin('ticket.priority', 'ticketPriority')
            ->innerJoin('ticket.status', 'ticketStatus')
            ->where('ticket.id = :id')
            ->setParameter('id', $ticketId)
            ->getQuery()
            ->getArrayResult()
        ;
        $ticket = [];

        $repo = Container::getLpRepository();
        if ([] !== $rows) {
            foreach ($rows as $row) {
                foreach (['start_date', 'end_date', 'sys_insert_datetime', 'sys_lastedit_datetime'] as $dateField) {
                    $row[$dateField] = self::toLegacyDate($row[$dateField]);
                }
                $row['course'] = null;
                $row['start_date_from_db'] = $row['start_date'];
                $row['start_date'] = api_convert_and_format_date(
                    api_get_local_time($row['start_date']),
                    DATE_TIME_FORMAT_LONG,
                    api_get_timezone()
                );
                $row['end_date_from_db'] = $row['end_date'];
                $row['end_date'] = api_convert_and_format_date(
                    api_get_local_time($row['end_date']),
                    DATE_TIME_FORMAT_LONG,
                    api_get_timezone()
                );
                $row['sys_lastedit_datetime_from_db'] = $row['sys_lastedit_datetime'];
                $row['sys_lastedit_datetime'] = api_convert_and_format_date(
                    api_get_local_time($row['sys_lastedit_datetime']),
                    DATE_TIME_FORMAT_LONG,
                    api_get_timezone()
                );
                $row['course_url'] = null;
                // An empty value is no course: NULL, 0, and the '' that Oracle gives for a NULL.
                if (!empty($row['course_id'])) {
                    $course = api_get_course_info_by_id((int) $row['course_id']);
                    $sessionId = 0;
                    if ($row['session_id']) {
                        $sessionId = $row['session_id'];
                    }
                    if ($course) {
                        $row['course_url'] = '<a href="'.$course['course_public_url'].'?sid='.$sessionId.'">'.$course['name'].'</a>';
                    }
                    $row['exercise_url'] = null;

                    if (!empty($row['exercise_id'])) {
                        $exerciseTitle = ExerciseLib::getExerciseTitleById($row['exercise_id']);
                        $dataExercise = [
                            'cidReq' => $course['code'],
                            'id_session' => $sessionId,
                            'exerciseId' => $row['exercise_id'],
                        ];
                        $urlParamsExercise = http_build_query($dataExercise);

                        $row['exercise_url'] = '<a href="'.api_get_path(WEB_CODE_PATH).'exercise/overview.php?'.$urlParamsExercise.'">'.$exerciseTitle.'</a>';
                    }

                    $row['lp_url'] = null;

                    if (!empty($row['lp_id'])) {
                        /** @var CLp $lp */
                        $lp = $repo->find($row['lp_id']);
                        $dataLp = [
                            'cidReq' => $course['code'],
                            'id_session' => $sessionId,
                            'lp_id' => $row['lp_id'],
                            'action' => 'view',
                        ];
                        $urlParamsLp = http_build_query($dataLp);

                        $row['lp_url'] = '<a
                            href="'.api_get_path(WEB_CODE_PATH).'lp/lp_controller.php?'.$urlParamsLp.'">'.
                            $lp->getTitle().
                        '</a>';
                    }
                }

                $userInfo = api_get_user_info($row['sys_insert_user_id']);
                $row['user_url'] = '<a href="'.api_get_path(WEB_PATH).'main/admin/user_information.php?user_id='.($userInfo['user_id'] ?? '').'">
                '.($userInfo['complete_name'] ?? '').'</a>';
                $ticket['user'] = $userInfo;
                $ticket['ticket'] = $row;
            }

            $messageRows = $em->createQueryBuilder()
                ->select(
                    'ticketMessage.id AS id',
                    'IDENTITY(ticketMessage.ticket) AS ticket_id',
                    'ticketMessage.subject AS subject',
                    'ticketMessage.message AS message',
                    'ticketMessage.status AS status',
                    'ticketMessage.ipAddress AS ip_address',
                    'ticketMessage.insertUserId AS sys_insert_user_id',
                    'ticketMessage.lastEditUserId AS sys_lastedit_user_id',
                    'ticketMessage.insertDateTime AS sys_insert_datetime',
                    'ticketMessage.lastEditDateTime AS sys_lastedit_datetime',
                    'ticketMessage.id AS message_id',
                    'usr.id AS user_id'
                )
                ->from(TicketMessage::class, 'ticketMessage')
                ->innerJoin(User::class, 'usr', 'WITH', 'ticketMessage.insertUserId = usr.id')
                ->where('usr.active <> :softDeleted')
                ->andWhere('IDENTITY(ticketMessage.ticket) = :ticketId')
                ->setParameter('softDeleted', USER_SOFT_DELETED)
                ->setParameter('ticketId', $ticketId)
                ->getQuery()
                ->getArrayResult()
            ;
            $ticket['messages'] = [];
            $attach_icon = Display::getMdiIcon(ObjectIcon::ATTACHMENT, 'ch-tool-icon', null, ICON_SIZE_SMALL);

            foreach ($messageRows as $row) {
                foreach (['sys_insert_datetime', 'sys_lastedit_datetime'] as $dateField) {
                    $row[$dateField] = self::toLegacyDate($row[$dateField]);
                }
                $message = $row;
                $message['admin'] = UserManager::is_admin($message['user_id']);
                $message['user_info'] = api_get_user_info($message['user_id']);

                $messageAttachments = $attachmentRepo->findBy(['ticket' => $ticketId, 'message' => $row['message_id']]);

                /** @var TicketMessageAttachment $messageAttachment */
                foreach ($messageAttachments as $messageAttachment) {
                    $archiveURL = $attachmentRepo->getResourceFileDownloadUrl($messageAttachment);
                    $link = Display::url(
                        sprintf("%s (%d)", $messageAttachment->getFilename(), $messageAttachment->getSize()),
                        $archiveURL
                    );

                    $message['attachments'][] = $attach_icon.PHP_EOL.$link;
                }
                $ticket['messages'][] = $message;
            }
        }

        return $ticket;
    }

    /**
     * @param int $ticketId
     * @param int $userId
     *
     * @return bool
     */
    public static function update_message_status($ticketId, $userId)
    {
        $ticketId = (int) $ticketId;
        $userId = (int) $userId;
        $table_support_messages = Database::get_main_table(TABLE_TICKET_MESSAGE);
        $table_support_tickets = Database::get_main_table(TABLE_TICKET_TICKET);
        $now = api_get_utc_datetime();
        $em = Container::getEntityManager();
        $qb = $em->createQueryBuilder()
            ->update(TicketMessage::class, 'message')
            ->set('message.status', ':read')
            ->set('message.lastEditUserId', ':editor')
            ->set('message.lastEditDateTime', ':now')
            ->where('IDENTITY(message.ticket) = :ticketId')
            ->setParameter('read', 'LEI')
            ->setParameter('editor', (int) api_get_user_id())
            ->setParameter('now', $now)
            ->setParameter('ticketId', $ticketId)
        ;

        if (api_is_platform_admin()) {
            $qb->andWhere('message.insertUserId = :userId');
        } else {
            $qb->andWhere('message.insertUserId <> :userId');
        }
        $affected = $qb->setParameter('userId', $userId)->getQuery()->execute();
        if ($affected > 0) {
            $em->createQueryBuilder()
                ->update(Ticket::class, 'ticket')
                ->set('ticket.status', ':pending')
                ->where('ticket.id = :ticketId')
                ->andWhere('IDENTITY(ticket.status) = :newStatus')
                ->setParameter('pending', self::STATUS_PENDING)
                ->setParameter('ticketId', $ticketId)
                ->setParameter('newStatus', self::STATUS_NEW)
                ->getQuery()
                ->execute()
            ;

            return true;
        }

        return false;
    }

    /**
     * Send notification to a user through the internal messaging system.
     */
    public static function sendNotification($ticketId, $title, $message, $onlyToUserId = 0, $debug = false)
    {
        $ticketInfo = self::get_ticket_detail_by_id($ticketId);

        if (empty($ticketInfo)) {
            return false;
        }

        $assignedUserInfo = api_get_user_info($ticketInfo['ticket']['assigned_last_user']);
        $requestUserInfo = $ticketInfo['user'];
        $ticketCode = $ticketInfo['ticket']['code'];
        $status = $ticketInfo['ticket']['status'];
        $priority = $ticketInfo['ticket']['priority'];
        $creatorId = $ticketInfo['ticket']['sys_insert_user_id'];

        // Subject
        $titleEmail = "[$ticketCode] ".Security::remove_XSS($title);

        // Content
        $href = api_get_path(WEB_CODE_PATH) . 'ticket/ticket_details.php?ticket_id=' . $ticketId;
        $ticketUrl = Display::url($ticketCode, $href);
        $messageEmailBase = get_lang('Ticket number') . ": $ticketUrl <br />";
        $messageEmailBase .= get_lang('Status') . ": $status <br />";
        $messageEmailBase .= get_lang('Priority') . ": $priority <br />";
        $messageEmailBase .= '<hr /><br />';
        $messageEmailBase .= $message;

        $currentUserId = api_get_user_id();
        $recipients = [];

        if (!empty($onlyToUserId) && $currentUserId != $onlyToUserId) {
            $recipients[$onlyToUserId] = $onlyToUserId;
        } else {
            if (
                $requestUserInfo &&
                $currentUserId != $requestUserInfo['id'] &&
                self::isUserSubscribedToTicket($ticketId, $requestUserInfo['id'])
            ) {
                $recipients[$requestUserInfo['id']] = $requestUserInfo['complete_name_with_username'];
            }

            if ($assignedUserInfo && $currentUserId != $assignedUserInfo['id']) {
                $recipients[$assignedUserInfo['id']] = $assignedUserInfo['complete_name_with_username'];
            }

            $followers = self::getFollowers($ticketId);
            /* @var User $follower */
            foreach ($followers as $follower) {
                if (
                    $follower->getId() !== $currentUserId &&
                    (
                        $follower->getId() !== $creatorId ||
                        self::isUserSubscribedToTicket($ticketId, $follower->getId())
                    )
                ) {
                    $recipients[$follower->getId()] = $follower->getFullName();
                }
            }
        }

        if ($debug) {
            echo "<pre>";
            echo "Title: $titleEmail\n";
            echo "Message Preview:\n\n";

            foreach ($recipients as $recipientId => $recipientName) {
                $unsubscribeLink = self::generateUnsubscribeLink($ticketId, $recipientId);
                $finalMessageEmail = $messageEmailBase;
                $finalMessageEmail .= '<br /><hr /><br />';
                $finalMessageEmail .= '<small>'.sprintf(get_lang('To unsubscribe from notifications, click here: %s'), '<a href="' . $unsubscribeLink . '">' . $unsubscribeLink . '</a>').'</small>';

                echo "------------------------------------\n";
                echo "Recipient: $recipientName (User ID: $recipientId)\n";
                echo "Message:\n$finalMessageEmail\n";
                echo "------------------------------------\n\n";
            }

            echo "</pre>";
            exit;
        }

        foreach ($recipients as $recipientId => $recipientName) {
            $unsubscribeLink = self::generateUnsubscribeLink($ticketId, $recipientId);

            $finalMessageEmail = $messageEmailBase;
            $finalMessageEmail .= '<br /><hr /><br />';
            $finalMessageEmail .= '<small>'.sprintf(get_lang('To unsubscribe from notifications, click here: %s'), '<a href="' . $unsubscribeLink . '">' . $unsubscribeLink . '</a>').'</small>';

            MessageManager::send_message_simple(
                $recipientId,
                $titleEmail,
                $finalMessageEmail,
                0,
                false,
                false,
                false
            );
        }

        return true;
    }

    /**
     * @param array $params
     * @param int   $ticketId
     * @param int   $userId
     *
     * @return bool
     */
    public static function updateTicket(
        $params,
        $ticketId,
        $userId
    ) {
        $now = api_get_utc_datetime();
        $table = Database::get_main_table(TABLE_TICKET_TICKET);
        $newParams = [
            'sys_lastedit_user_id' => (int) $userId,
            'sys_lastedit_datetime' => $now,
        ];
        // Only the given columns change: a missing one used to be written as '' and made the query fail.
        if (isset($params['priority_id'])) {
            $newParams['priority_id'] = (int) $params['priority_id'];
        }
        if (isset($params['status_id'])) {
            $newParams['status_id'] = (int) $params['status_id'];
        }
        Database::update($table, $newParams, ['id = ? ' => (int) $ticketId]);

        return true;
    }

    /**
     * @param int $status_id
     * @param int $ticketId
     * @param int $userId
     *
     * @return bool
     */
    public static function update_ticket_status(
        $status_id,
        $ticketId,
        $userId
    ) {
        $table_support_tickets = Database::get_main_table(TABLE_TICKET_TICKET);

        $ticketId = (int) $ticketId;
        $status_id = (int) $status_id;
        $userId = (int) $userId;
        $now = api_get_utc_datetime();

        $affected = Container::getEntityManager()->createQueryBuilder()
            ->update(Ticket::class, 'ticket')
            ->set('ticket.status', ':statusId')
            ->set('ticket.lastEditUserId', ':userId')
            ->set('ticket.lastEditDateTime', ':now')
            ->where('ticket.id = :id')
            ->setParameter('statusId', $status_id)
            ->setParameter('userId', $userId)
            ->setParameter('now', $now)
            ->setParameter('id', $ticketId)
            ->getQuery()
            ->execute()
        ;

        if ($affected > 0) {
            self::sendNotification(
                $ticketId,
                get_lang('Ticket updated'),
                get_lang('Ticket updated')
            );

            return true;
        }

        return false;
    }

    /**
     * Number of tickets with unread messages ("NOL") for the current user: for an administrator, tickets with an
     * unread message written by a non-administrator (forwarded tickets excluded); for anybody else, own tickets
     * (the requester is ticket.sys_insert_user_id) with an unread message written by an administrator.
     *
     * @return int
     */
    public static function getNumberOfMessages()
    {
        $userId = (int) api_get_user_id();
        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select('COUNT(DISTINCT ticket.id)')
            ->from(Ticket::class, 'ticket')
            ->from(TicketMessage::class, 'message')
            ->from(User::class, 'usr')
            ->where('ticket.id = IDENTITY(message.ticket)')
            ->andWhere('message.status = :unread')
            ->andWhere('usr.id = message.insertUserId')
            ->setParameter('unread', 'NOL')
        ;
        if (!api_is_platform_admin()) {
            $qb
                ->andWhere('ticket.insertUserId = :userId')
                ->andWhere('(usr.roles LIKE :roleAdmin OR usr.roles LIKE :roleGlobalAdmin)')
                ->setParameter('userId', $userId)
            ;
        } else {
            $qb
                ->andWhere('usr.roles NOT LIKE :roleAdmin')
                ->andWhere('usr.roles NOT LIKE :roleGlobalAdmin')
                ->andWhere('IDENTITY(ticket.status) <> :forwarded')
                ->setParameter('forwarded', self::STATUS_FORWARDED)
            ;
        }
        $qb
            ->andWhere('IDENTITY(ticket.accessUrl) = :accessUrlId')
            // The raw "project_id != ''" compared the id with 0.
            ->andWhere('IDENTITY(ticket.project) <> 0')
            ->setParameter('roleAdmin', '%ROLE_ADMIN%')
            ->setParameter('roleGlobalAdmin', '%ROLE_GLOBAL_ADMIN%')
            ->setParameter('accessUrlId', (int) Container::getAccessUrlUtil()->getCurrent()->getId())
        ;

        return (int) $qb->getQuery()->getSingleScalarResult();
    }

    /**
     * @param int $ticketId
     * @param int $userId
     */
    public static function send_alert($ticketId, $userId)
    {
        $table_support_tickets = Database::get_main_table(TABLE_TICKET_TICKET);
        $now = api_get_utc_datetime();

        $ticketId = (int) $ticketId;
        $userId = (int) $userId;

        Container::getEntityManager()->createQueryBuilder()
            ->update(Ticket::class, 'ticket')
            ->set('ticket.priority', ':priority')
            ->set('ticket.lastEditUserId', ':userId')
            ->set('ticket.lastEditDateTime', ':now')
            ->where('ticket.id = :id')
            ->setParameter('priority', self::PRIORITY_HIGH)
            ->setParameter('userId', $userId)
            ->setParameter('now', $now)
            ->setParameter('id', $ticketId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * @param int $ticketId
     * @param int $userId
     */
    public static function close_ticket($ticketId, $userId)
    {
        $ticketId = (int) $ticketId;
        $userId = (int) $userId;

        $table_support_tickets = Database::get_main_table(TABLE_TICKET_TICKET);
        $now = api_get_utc_datetime();
        Container::getEntityManager()->createQueryBuilder()
            ->update(Ticket::class, 'ticket')
            ->set('ticket.status', ':closed')
            ->set('ticket.lastEditUserId', ':userId')
            ->set('ticket.lastEditDateTime', ':now')
            ->set('ticket.endDate', ':now')
            ->where('ticket.id = :id')
            ->setParameter('closed', self::STATUS_CLOSED)
            ->setParameter('userId', $userId)
            ->setParameter('now', $now)
            ->setParameter('id', $ticketId)
            ->getQuery()
            ->execute()
        ;

        self::sendNotification(
            $ticketId,
            get_lang('Ticket closed'),
            get_lang('Ticket closed')
        );
    }

    /**
     * Close old tickets.
     */
    public static function close_old_tickets()
    {
        $table = Database::get_main_table(TABLE_TICKET_TICKET);
        $now = api_get_utc_datetime();
        $userId = api_get_user_id();
        $accessUrlId = (int) Container::getAccessUrlUtil()->getCurrent()->getId();
        // More than 7 days between the dates (DATE_DIFF) is a last edit before the midnight that starts the day 7 days
        // ago: a plain comparison, which every database takes (Oracle's TRUNC() does not take a bound text).
        $nowDate = new DateTime($now, new DateTimeZone('UTC'));
        $cutoff = (clone $nowDate)->setTime(0, 0)->modify('-7 days');

        Container::getEntityManager()->createQueryBuilder()
            ->update(Ticket::class, 'ticket')
            ->set('ticket.status', ':closed')
            ->set('ticket.lastEditUserId', ':userId')
            ->set('ticket.lastEditDateTime', ':now')
            ->set('ticket.endDate', ':now')
            ->where('ticket.lastEditDateTime < :cutoff')
            ->andWhere('IDENTITY(ticket.status) <> :closed')
            ->andWhere('IDENTITY(ticket.status) <> :newStatus')
            ->andWhere('IDENTITY(ticket.status) <> :forwarded')
            ->andWhere('IDENTITY(ticket.accessUrl) = :accessUrlId')
            ->setParameter('closed', self::STATUS_CLOSED)
            ->setParameter('newStatus', self::STATUS_NEW)
            ->setParameter('forwarded', self::STATUS_FORWARDED)
            ->setParameter('userId', (int) $userId)
            ->setParameter('now', $nowDate, Types::DATETIME_MUTABLE)
            ->setParameter('cutoff', $cutoff, Types::DATETIME_MUTABLE)
            ->setParameter('accessUrlId', $accessUrlId)
            ->getQuery()
            ->execute()
        ;
    }

    /**
     * @param int $ticketId
     *
     * @return array
     */
    public static function get_assign_log($ticketId)
    {
        $rows = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'assignLog.id AS id',
                'IDENTITY(assignLog.ticket) AS ticket_id',
                'IDENTITY(assignLog.user) AS user_id',
                'assignLog.insertUserId AS sys_insert_user_id',
                'assignLog.assignedDate AS assigned_date'
            )
            ->from(TicketAssignedLog::class, 'assignLog')
            ->where('IDENTITY(assignLog.ticket) = :ticketId')
            ->orderBy('assignLog.assignedDate', 'DESC')
            ->setParameter('ticketId', (int) $ticketId)
            ->getQuery()
            ->getArrayResult()
        ;
        $history = [];
        $webpath = api_get_path(WEB_PATH);
        foreach ($rows as $row) {
            $row['assigned_date'] = self::toLegacyDate($row['assigned_date']);
            if (0 != $row['user_id']) {
                $assignuser = api_get_user_info($row['user_id']);
                $row['assignuser'] = '<a href="'.$webpath.'main/admin/user_information.php?user_id='.$row['user_id'].'"  target="_blank">'.
                $assignuser['username'].'</a>';
            } else {
                $row['assignuser'] = get_lang('Unassign');
            }
            $row['assigned_date'] = Display::dateToStringAgoAndLongDate($row['assigned_date']);
            $insertuser = api_get_user_info($row['sys_insert_user_id']);
            $row['insertuser'] = '<a href="'.$webpath.'main/admin/user_information.php?user_id='.$row['sys_insert_user_id'].'"  target="_blank">'.
                $insertuser['username'].'</a>';
            $history[] = $row;
        }

        return $history;
    }

    /**
     * @param $from
     * @param $number_of_items
     * @param $column
     * @param $direction
     * @param null $userId
     *
     * @return array
     */
    public static function export_tickets_by_user_id(
        $from,
        $number_of_items,
        $column,
        $direction,
        $userId = null
    ) {
        $from = (int) $from;
        $number_of_items = (int) $number_of_items;
        if (is_null($direction)) {
            $direction = 'DESC';
        }
        if (is_null($userId) || 0 == $userId) {
            $userId = api_get_user_id();
        }

        $qb = Container::getEntityManager()->createQueryBuilder()
            ->select(
                'ticket.code AS code',
                'ticket.insertDateTime AS sys_insert_datetime',
                'ticket.lastEditDateTime AS sys_lastedit_datetime',
                'cat.title AS category',
                "CONCAT(usr.lastname, ' ', usr.firstname) AS fullname",
                'ticketStatus.title AS status',
                'ticket.totalMessages AS messages',
                'IDENTITY(ticket.assignedLastUser) AS responsable'
            )
            ->from(Ticket::class, 'ticket')
            ->from(TicketCategory::class, 'cat')
            ->from(TicketPriority::class, 'ticketPriority')
            ->from(TicketStatus::class, 'ticketStatus')
            ->from(User::class, 'usr')
            ->where('IDENTITY(ticket.category) = cat.id')
            ->andWhere('IDENTITY(ticket.priority) = ticketPriority.id')
            ->andWhere('IDENTITY(ticket.status) = ticketStatus.id')
            ->andWhere('usr.id = ticket.insertUserId')
            ->andWhere('IDENTITY(ticket.accessUrl) = :accessUrlId')
            ->setParameter('accessUrlId', (int) Container::getAccessUrlUtil()->getCurrent()->getId())
        ;

        // Search simple
        if (isset($_GET['submit_simple'])) {
            if ('' !== $_GET['keyword']) {
                $keyword = trim($_GET['keyword']);
                $qb
                    ->andWhere(
                        '(ticket.code = :keyword
                          OR usr.firstname LIKE :keywordLike
                          OR usr.lastname LIKE :keywordLike
                          OR CONCAT(usr.firstname, \' \', usr.lastname) LIKE :keywordLike
                          OR CONCAT(usr.lastname, \' \', usr.firstname) LIKE :keywordLike
                          OR usr.username LIKE :keywordLike)'
                    )
                    ->setParameter('keyword', $keyword)
                    ->setParameter('keywordLike', '%'.$keyword.'%')
                ;
            }
        }
        // Search advanced
        if (isset($_GET['submit_advanced'])) {
            $keyword_category = trim($_GET['keyword_category']);
            $keyword_request_user = trim($_GET['keyword_request_user']);
            $keywordAssignedTo = (int) $_GET['keyword_assigned_to'];
            $keyword_start_date_start = trim($_GET['keyword_start_date_start']);
            $keyword_start_date_end = trim($_GET['keyword_start_date_end']);
            $keyword_status = trim($_GET['keyword_status']);
            $keyword_source = trim($_GET['keyword_source']);
            $keyword_priority = trim($_GET['keyword_priority']);
            $keyword_range = trim($_GET['keyword_dates']);
            $keyword_unread = trim($_GET['keyword_unread']);
            $keyword_course = trim($_GET['keyword_course']);

            if ('' != $keyword_category) {
                $qb->andWhere('IDENTITY(ticket.category) = :keywordCategory')
                    ->setParameter('keywordCategory', $keyword_category);
            }
            if ('' != $keyword_request_user) {
                $qb
                    ->andWhere(
                        '(ticket.insertUserId = :requestUser
                          OR usr.firstname LIKE :requestUserLike
                          OR usr.officialCode LIKE :requestUserLike
                          OR usr.lastname LIKE :requestUserLike
                          OR CONCAT(usr.firstname, \' \', usr.lastname) LIKE :requestUserLike
                          OR CONCAT(usr.lastname, \' \', usr.firstname) LIKE :requestUserLike
                          OR usr.username LIKE :requestUserLike)'
                    )
                    ->setParameter('requestUser', (int) $keyword_request_user)
                    ->setParameter('requestUserLike', '%'.$keyword_request_user.'%')
                ;
            }
            if (!empty($keywordAssignedTo)) {
                $qb->andWhere('IDENTITY(ticket.assignedLastUser) = :assignedTo')
                    ->setParameter('assignedTo', $keywordAssignedTo);
            }
            if ('' != $keyword_status) {
                $qb->andWhere('IDENTITY(ticket.status) = :keywordStatus')
                    ->setParameter('keywordStatus', $keyword_status);
            }
            // dd/mm/YYYY input compared as real dates (a value that is not a date is ignored). A day is the
            // half-open range [00:00:00 of that day, 00:00:00 of the next one).
            $dateStart = self::parseTicketFilterDate($keyword_start_date_start);
            $dateEnd = self::parseTicketFilterDate($keyword_start_date_end);
            if ('' == $keyword_range && null !== $dateStart) {
                $qb->andWhere('ticket.startDate >= :dateStart AND ticket.startDate < :dayAfterDateStart')
                    ->setParameter('dateStart', $dateStart.' 00:00:00')
                    ->setParameter('dayAfterDateStart', self::dayAfter($dateStart).' 00:00:00');
            }
            if ('1' == $keyword_range && null !== $dateStart && null !== $dateEnd) {
                $qb->andWhere('ticket.startDate >= :rangeStart AND ticket.startDate < :dayAfterRangeEnd')
                    ->setParameter('rangeStart', $dateStart.' 00:00:00')
                    ->setParameter('dayAfterRangeEnd', self::dayAfter($dateEnd).' 00:00:00');
            }
            if ('' != $keyword_priority) {
                $qb->andWhere('IDENTITY(ticket.priority) = :keywordPriority')
                    ->setParameter('keywordPriority', $keyword_priority);
            }
            if ('' != $keyword_source) {
                $qb->andWhere('ticket.source = :keywordSource')
                    ->setParameter('keywordSource', $keyword_source);
            }
            if ('' != $keyword_course) {
                $qb->andWhere(
                    'IDENTITY(ticket.course) IN (
                        SELECT course.id
                        FROM '.Course::class.' course
                        WHERE (course.title LIKE :keywordCourse
                            OR course.code LIKE :keywordCourse
                            OR course.visualCode LIKE :keywordCourse))'
                )->setParameter('keywordCourse', '%'.$keyword_course.'%');
            }
            if ('yes' == $keyword_unread || 'no' == $keyword_unread) {
                $qb->andWhere(
                    'ticket.id '.('yes' == $keyword_unread ? 'IN' : 'NOT IN').' (
                        SELECT unreadTicket.id
                        FROM '.Ticket::class.' unreadTicket,
                            '.TicketMessage::class.' unreadMessage,
                            '.User::class.' unreadUser
                        WHERE unreadTicket.id = IDENTITY(unreadMessage.ticket)
                            AND unreadMessage.status = :unreadStatus
                            AND unreadMessage.insertUserId = unreadUser.id
                            AND unreadUser.roles NOT LIKE :roleAdmin
                            AND unreadUser.roles NOT LIKE :roleGlobalAdmin
                            AND IDENTITY(unreadTicket.status) <> :forwarded
                        GROUP BY unreadTicket.id)'
                )
                    ->setParameter('unreadStatus', 'NOL')
                    ->setParameter('roleAdmin', '%ROLE_ADMIN%')
                    ->setParameter('roleGlobalAdmin', '%ROLE_GLOBAL_ADMIN%')
                    ->setParameter('forwarded', self::STATUS_FORWARDED)
                ;
            }
        }

        $qb->andWhere('usr.active <> :softDeleted')
            ->setParameter('softDeleted', USER_SOFT_DELETED)
            ->setFirstResult($from)
            ->setMaxResults($number_of_items)
        ;

        $result = $qb->getQuery()->getArrayResult();
        $tickets[0] = [
            utf8_decode('Ticket#'),
            utf8_decode('Fecha'),
            utf8_decode('Fecha Edicion'),
            utf8_decode('Categoria'),
            utf8_decode('Usuario'),
            utf8_decode('Estado'),
            utf8_decode('Mensajes'),
            utf8_decode('Responsable'),
            utf8_decode('Programa'),
        ];

        foreach ($result as $row) {
            $row['sys_insert_datetime'] = self::toLegacyDate($row['sys_insert_datetime']);
            $row['sys_lastedit_datetime'] = self::toLegacyDate($row['sys_lastedit_datetime']);
            if (0 != $row['responsable']) {
                $row['responsable'] = api_get_user_info($row['responsable']);
                $row['responsable'] = $row['responsable']['firstname'].' '.$row['responsable']['lastname'];
            }
            $row['sys_insert_datetime'] = api_format_date(
                $row['sys_insert_datetime'],
                '%d/%m/%y - %I:%M:%S %p'
            );
            $row['sys_lastedit_datetime'] = api_format_date(
                $row['sys_lastedit_datetime'],
                '%d/%m/%y - %I:%M:%S %p'
            );
            $row['category'] = utf8_decode($row['category']);
            $row['programa'] = utf8_decode($row['fullname']);
            $row['fullname'] = utf8_decode($row['fullname']);
            $row['responsable'] = utf8_decode($row['responsable']);
            $tickets[] = $row;
        }

        return $tickets;
    }

    /**
     * @param string $url
     * @param int    $projectId
     *
     * @return FormValidator
     */
    public static function getCategoryForm($url, $projectId)
    {
        $form = new FormValidator('category', 'post', $url);
        $form->addText('name', get_lang('Name'));
        $form->addHtmlEditor('description', get_lang('Description'));
        $form->addHidden('project_id', $projectId);
        $form->addButtonUpdate(get_lang('Save'));

        return $form;
    }

    /**
     * @return array
     */
    public static function getStatusList()
    {
        $accessUrl = Container::getAccessUrlUtil()->getCurrent();
        $items = Database::getManager()
            ->getRepository(TicketStatus::class)
            ->findBy(['accessUrl' => $accessUrl]);

        if (empty($items)) {
            $items = Database::getManager()
                ->getRepository(TicketStatus::class)
                ->findBy(['accessUrl' => NULL]);
        }
        $list = [];
        /** @var TicketStatus $row */
        foreach ($items as $row) {
            $list[$row->getId()] = $row->getTitle();
        }

        return $list;
    }

    /**
     * @param array $criteria
     *
     * @return array
     */
    public static function getTicketsFromCriteria($criteria)
    {
        $items = Database::getManager()->getRepository(Ticket::class)->findBy($criteria);
        $list = [];
        /** @var Ticket $row */
        foreach ($items as $row) {
            $list[$row->getId()] = $row->getCode();
        }

        return $list;
    }

    /**
     * @param string $code
     *
     * @return int
     */
    public static function getStatusIdFromCode($code)
    {
        $item = Database::getManager()
            ->getRepository(TicketStatus::class)
            ->findOneBy(['code' => $code])
        ;

        if ($item) {
            return $item->getId();
        }

        return 0;
    }

    /**
     * @return array
     */
    public static function getPriorityList()
    {
        $accessUrl = Container::getAccessUrlUtil()->getCurrent();
        $priorities = Database::getManager()
            ->getRepository(TicketPriority::class)
            ->findBy(['accessUrl' => $accessUrl]);

        if (empty($priorities)) {
            $priorities = Database::getManager()
                ->getRepository(TicketPriority::class)
                ->findBy(['accessUrl' => NULL]);
        }
        $list = [];
        /** @var TicketPriority $row */
        foreach ($priorities as $row) {
            $list[$row->getId()] = $row->getTitle();
        }

        return $list;
    }

    /**
     * @return array
     */
    public static function getProjects()
    {
        $accessUrl = Container::getAccessUrlUtil()->getCurrent();
        $projects = Database::getManager()
            ->getRepository(TicketProject::class)
            ->findBy(['accessUrl' => $accessUrl]);

        if (empty($projects)) {
            $projects = Database::getManager()
                ->getRepository(TicketProject::class)
                ->findBy(['accessUrl' => NULL]);
        }

        $list = [];
        /** @var TicketProject $row */
        foreach ($projects as $row) {
            $list[] = [
                'id' => $row->getId(),
                '0' => $row->getId(),
                '1' => $row->getTitle(),
                '2' => $row->getDescription(),
                '3' => $row->getId(),
            ];
        }

        return $list;
    }

    /**
     * @return array
     */
    public static function getProjectsSimple()
    {
        $accessUrl = Container::getAccessUrlUtil()->getCurrent();
        $projects = Database::getManager()
            ->getRepository(TicketProject::class)
            ->findBy(['accessUrl' => $accessUrl]);

        if (empty($projects)) {
            $projects = Database::getManager()
                ->getRepository(TicketProject::class)
                ->findBy(['accessUrl' => NULL]);
        }
        $list = [];
        /** @var TicketProject $row */
        foreach ($projects as $row) {
            $list[] = [
                'id' => $row->getId(),
                '0' => $row->getId(),
                '1' => Display::url(
                    $row->getTitle(),
                    api_get_path(WEB_CODE_PATH).'ticket/tickets.php?project_id='.$row->getId()
                ),
                '2' => $row->getDescription(),
            ];
        }

        return $list;
    }

    /**
     * @return int
     */
    public static function getProjectsCount()
    {
        return Database::getManager()->getRepository(TicketProject::class)->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param array $params
     */
    public static function addProject($params)
    {
        $project = new TicketProject();
        $project->setTitle($params['title']);
        $project->setDescription($params['description']);
        $project->setInsertUserId(api_get_user_id());
        $project->setAccessUrl(Container::getAccessUrlUtil()->getCurrent());

        Database::getManager()->persist($project);
        Database::getManager()->flush();
    }

    /**
     * @param int $id
     *
     * @return TicketProject
     */
    public static function getProject($id)
    {
        return Database::getManager()->getRepository(TicketProject::class)->find($id);
    }

    /**
     * @param int   $id
     * @param array $params
     */
    public static function updateProject($id, $params)
    {
        $project = self::getProject($id);
        $project->setTitle($params['title']);
        $project->setDescription($params['description']);
        $project->setLastEditDateTime(new DateTime($params['sys_lastedit_datetime']));
        $project->setLastEditUserId($params['sys_lastedit_user_id']);
        $project->setAccessUrl(Container::getAccessUrlUtil()->getCurrent());

        Database::getManager()->persist($project);
        Database::getManager()->flush();
    }

    /**
     * @param int $id
     */
    public static function deleteProject($id)
    {
        $project = self::getProject($id);
        if ($project) {
            Database::getManager()->remove($project);
            Database::getManager()->flush();
        }
    }

    /**
     * @param string $url
     *
     * @return FormValidator
     */
    public static function getProjectForm($url)
    {
        $form = new FormValidator('project', 'post', $url);
        $form->addText('name', get_lang('Name'));
        $form->addHtmlEditor('description', get_lang('Description'));
        $form->addButtonUpdate(get_lang('Save'));

        return $form;
    }

    /**
     * @return array
     */
    public static function getStatusAdminList()
    {
        $accessUrl = Container::getAccessUrlUtil()->getCurrent();
        $items = Database::getManager()
            ->getRepository(TicketStatus::class)
            ->findBy(['accessUrl' => $accessUrl]);

        if (empty($items)) {
            $items = Database::getManager()
                ->getRepository(TicketStatus::class)
                ->findBy(['accessUrl' => NULL]);
        }

        $list = [];
        /** @var TicketStatus $row */
        foreach ($items as $row) {
            $list[] = [
                'id' => $row->getId(),
                'code' => $row->getCode(),
                '0' => $row->getId(),
                '1' => $row->getTitle(),
                '2' => $row->getDescription(),
                '3' => $row->getId(),
            ];
        }

        return $list;
    }

    /**
     * @return array
     */
    /*public static function getStatusSimple()
    {
        $projects = Database::getManager()->getRepository(TicketStatus::class)->findAll();
        $list = [];
        // @var TicketProject $row
        foreach ($projects as $row) {
            $list[] = [
                'id' => $row->getId(),
                '0' => $row->getId(),
                '1' => Display::url($row->getName()),
                '2' => $row->getDescription(),
            ];
        }

        return $list;
    }*/

    /**
     * @return int
     */
    public static function getStatusCount()
    {
        return Database::getManager()->getRepository(TicketStatus::class)->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param array $params
     */
    public static function addStatus($params)
    {
        $item = new TicketStatus();
        $item->setCode(URLify::filter($params['title']));
        $item->setTitle($params['title']);
        $item->setDescription($params['description']);
        $item->setAccessUrl(Container::getAccessUrlUtil()->getCurrent());

        Database::getManager()->persist($item);
        Database::getManager()->flush();
    }

    /**
     * @param $id
     *
     * @return TicketProject
     */
    public static function getStatus($id)
    {
        return Database::getManager()->getRepository(TicketStatus::class)->find($id);
    }

    /**
     * @param int   $id
     * @param array $params
     */
    public static function updateStatus($id, $params)
    {
        $item = self::getStatus($id);
        $item->setTitle($params['title']);
        $item->setDescription($params['description']);
        $item->setAccessUrl(Container::getAccessUrlUtil()->getCurrent());

        Database::getManager()->persist($item);
        Database::getManager()->flush();
    }

    /**
     * @param int $id
     */
    public static function deleteStatus($id)
    {
        $item = self::getStatus($id);
        if ($item) {
            Database::getManager()->remove($item);
            Database::getManager()->flush();
        }
    }

    /**
     * @param string $url
     *
     * @return FormValidator
     */
    public static function getStatusForm($url)
    {
        $form = new FormValidator('status', 'post', $url);
        $form->addText('name', get_lang('Name'));
        $form->addHtmlEditor('description', get_lang('Description'));
        $form->addButtonUpdate(get_lang('Save'));

        return $form;
    }

    /**
     * @return array
     */
    public static function getPriorityAdminList(): array
    {
        $accessUrl = Container::getAccessUrlUtil()->getCurrent();
        $items = Database::getManager()
            ->getRepository(TicketPriority::class)
            ->findBy(['accessUrl' => $accessUrl]);

        if (empty($items)) {
            $items = Database::getManager()
                ->getRepository(TicketPriority::class)
                ->findBy(['accessUrl' => NULL]);
        }

        $list = [];
        /** @var TicketPriority $row */
        foreach ($items as $row) {
            $list[] = [
                'id' => $row->getId(),
                'code' => $row->getCode(),
                '0' => $row->getId(),
                '1' => $row->getTitle(),
                '2' => $row->getDescription(),
                '3' => $row->getId(),
            ];
        }

        return $list;
    }

    /**
     * @return int
     */
    public static function getPriorityCount()
    {
        return Database::getManager()->getRepository(TicketPriority::class)->createQueryBuilder('p')
            ->select('COUNT(p.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param array $params
     */
    public static function addPriority($params)
    {
        $item = new TicketPriority();
        $item
            ->setCode(URLify::filter($params['title']))
            ->setTitle($params['title'])
            ->setDescription($params['description'])
            ->setColor('')
            ->setInsertUserId(api_get_user_id())
            ->setUrgency('')
            ->setAccessUrl(Container::getAccessUrlUtil()->getCurrent());

        Database::getManager()->persist($item);
        Database::getManager()->flush();
    }

    /**
     * @param $id
     *
     * @return TicketPriority
     */
    public static function getPriority($id)
    {
        return Database::getManager()->getRepository(TicketPriority::class)->find($id);
    }

    /**
     * @param int   $id
     * @param array $params
     */
    public static function updatePriority($id, $params)
    {
        $item = self::getPriority($id);
        $item->setTitle($params['title']);
        $item->setDescription($params['description']);
        $item->setAccessUrl(Container::getAccessUrlUtil()->getCurrent());

        Database::getManager()->persist($item);
        Database::getManager()->flush();
    }

    /**
     * @param int $id
     */
    public static function deletePriority($id)
    {
        $item = self::getPriority($id);
        if ($item) {
            Database::getManager()->remove($item);
            Database::getManager()->flush();
        }
    }

    /**
     * @param string $url
     *
     * @return FormValidator
     */
    public static function getPriorityForm($url)
    {
        $form = new FormValidator('priority', 'post', $url);
        $form->addText('name', get_lang('Name'));
        $form->addHtmlEditor('description', get_lang('Description'));
        $form->addButtonUpdate(get_lang('Save'));

        return $form;
    }

    /**
     * Returns a list of menu elements for the tickets system's configuration.
     *
     * @param ?string $exclude The element to exclude from the list
     *
     * @return array
     */
    public static function getSettingsMenuItems(?string $exclude = null): array
    {
        $project = [
            'icon' => ObjectIcon::PROJECT,
            'url' => 'projects.php',
            'content' => get_lang('Projects'),
        ];
        $status = [
            'icon' => StateIcon::COMPLETE,
            'url' => 'status.php',
            'content' => get_lang('Status'),
        ];
        $priority = [
            'icon' => StateIcon::EXPIRED,
            'url' => 'priorities.php',
            'content' => get_lang('Priority'),
        ];
        switch ($exclude) {
            case 'project':
                $items = [$status, $priority];
                break;
            case 'status':
                $items = [$project, $priority];
                break;
            case 'priority':
                $items = [$project, $status];
                break;
            default:
                $items = [$project, $status, $priority];
                break;
        }

        return $items;
    }

    /**
     * Returns a list of strings representing the default statuses.
     *
     * @return array
     */
    public static function getDefaultStatusList()
    {
        return [
            self::STATUS_NEW,
            self::STATUS_PENDING,
            self::STATUS_UNCONFIRMED,
            self::STATUS_CLOSED,
            self::STATUS_FORWARDED,
        ];
    }

    /**
     * @return array
     */
    public static function getDefaultPriorityList()
    {
        return [
            self::PRIORITY_NORMAL,
            self::PRIORITY_HIGH,
            self::PRIORITY_LOW,
        ];
    }

    /**
     * Deletes the user from all the ticket system.
     *
     * Nullable references (assignee, last editor, assignment log user) are set to NULL and the category assignments
     * are removed. The NOT NULL "sys_insert_user_id" author columns cannot be emptied: the rows are kept for the
     * audit trail and handed to the platform's fallback user, like UserManager::delete_user() does for other tools.
     * Everything runs in one transaction: it is applied completely or not at all.
     *
     * @param int $userId
     *
     * @throws RuntimeException when there is no fallback user to take over the authored rows
     */
    public static function deleteUserFromTicketSystem($userId)
    {
        $userId = (int) $userId;
        $fallbackUser = Container::getUserRepository()->getFallbackUser();
        if (null === $fallbackUser) {
            throw new RuntimeException('Cannot remove a user from the ticket system without a fallback user');
        }
        $fallbackId = (int) $fallbackUser->getId();
        if ($fallbackId === $userId) {
            return;
        }

        $connection = Database::getManager()->getConnection();
        $schema = $connection->createSchemaManager();

        // table => [columns set to NULL, columns handed to the fallback user]
        $references = [
            'ticket_assigned_log' => [['user_id'], ['sys_insert_user_id']],
            'ticket_ticket' => [['assigned_last_user', 'sys_lastedit_user_id'], ['sys_insert_user_id']],
            'ticket_category' => [['sys_lastedit_user_id'], ['sys_insert_user_id']],
            'ticket_message' => [['sys_lastedit_user_id'], ['sys_insert_user_id']],
            'ticket_message_attachments' => [['sys_lastedit_user_id'], ['sys_insert_user_id']],
            'ticket_priority' => [['sys_lastedit_user_id'], ['sys_insert_user_id']],
            'ticket_project' => [['sys_lastedit_user_id'], ['sys_insert_user_id']],
        ];

        $connection->transactional(function () use ($connection, $schema, $references, $userId, $fallbackId): void {
            foreach ($references as $table => [$nullable, $authored]) {
                if (!$schema->tablesExist($table)) {
                    continue;
                }
                foreach ($nullable as $column) {
                    $connection->executeStatement("UPDATE $table SET $column = NULL WHERE $column = ?", [$userId]);
                }
                foreach ($authored as $column) {
                    $connection->executeStatement("UPDATE $table SET $column = ? WHERE $column = ?", [$fallbackId, $userId]);
                }
            }

            if ($schema->tablesExist('ticket_category_rel_user')) {
                $connection->executeStatement('DELETE FROM ticket_category_rel_user WHERE user_id = ?', [$userId]);
            }
        });
    }

    /**
     * @deprecated Use TicketProjectHelper::userIsAllowInProject instead
     */
    public static function userIsAllowInProject(int $projectId): bool
    {
        $authorizationChecked = Container::getAuthorizationChecker();

        if ($authorizationChecked->isGranted('ROLE_ADMIN')) {
            return true;
        }

        $allowRoleList = self::getAllowedRolesFromProject($projectId);

        // Roles allowed for this project are read from the ticket.ticket_project_user_roles
        // platform setting (Configuration > Ticket). When that setting is empty (the default)
        // or has no entry for this project, no non-admin role is granted and only ROLE_ADMIN
        // (checked above) can access it — so an admin must populate that setting to open the
        // project to teachers, students, etc.
        if (!empty($allowRoleList)) {
            $result = false;
            foreach ($allowRoleList as $role) {
                if ($authorizationChecked->isGranted($role)) {
                    $result = true;
                    break;
                }
            }

            return $result;
        }

        return false;
    }

    /**
     * @deprecated Use TicketProjectHelper::getAllowedRolesFromProject instead
     */
    public static function getAllowedRolesFromProject(int $projectId): array
    {
        // Define a mapping from role IDs to role names
        $roleMap = [
            1 => 'ROLE_TEACHER',
            17 => 'ROLE_STUDENT_BOSS',
            4 => 'ROLE_HR',
            3 => 'ROLE_SESSION_MANAGER',
            // ... other mappings can be added as needed
        ];

        $jsonString = Container::getSettingsManager()->getSetting('ticket.ticket_project_user_roles');

        if (empty($jsonString)) {
            return [];
        }

        $data = json_decode($jsonString, true);

        if (JSON_ERROR_NONE !== json_last_error()) {
            // Invalid JSON
            return [];
        }

        if (!isset($data['permissions'][$projectId])) {
            // No permissions for the given projectId
            return [];
        }

        $roleIds = $data['permissions'][$projectId];

        // Transform role IDs into role names using the defined mapping
        return array_map(function ($roleId) use ($roleMap) {
            return $roleMap[$roleId] ?? "$roleId";
        }, $roleIds);
    }

    /**
     * Subscribes a user to a ticket.
     */
    public static function subscribeUserToTicket(int $ticketId, int $userId): void
    {
        $em = Database::getManager();
        $ticket = $em->getRepository(Ticket::class)->find($ticketId);
        $user = $em->getRepository(User::class)->find($userId);

        if ($ticket && $user) {
            $repository = $em->getRepository(TicketRelUser::class);
            $repository->subscribeUserToTicket($user, $ticket);

            Event::addEvent(
                'ticket_subscribe',
                'ticket_event',
                ['user_id' => $userId, 'ticket_id' => $ticketId, 'action' => 'subscribe']
            );
        }
    }

    /**
     * Unsubscribes a user from a ticket.
     */
    public static function unsubscribeUserFromTicket(int $ticketId, int $userId): void
    {
        $em = Database::getManager();
        $ticket = $em->getRepository(Ticket::class)->find($ticketId);
        $user = $em->getRepository(User::class)->find($userId);

        if ($ticket && $user) {
            $repository = $em->getRepository(TicketRelUser::class);
            $repository->unsubscribeUserFromTicket($user, $ticket);

            Event::addEvent(
                'ticket_unsubscribe',
                'ticket_event',
                ['user_id' => $userId, 'ticket_id' => $ticketId, 'action' => 'unsubscribe']
            );
        }
    }

    /**
     * Checks if a user is subscribed to a ticket.
     */
    public static function isUserSubscribedToTicket(int $ticketId, int $userId): bool
    {
        $em = Database::getManager();
        $ticket = $em->getRepository(Ticket::class)->find($ticketId);
        $user = $em->getRepository(User::class)->find($userId);

        if ($ticket && $user) {
            $repository = $em->getRepository(TicketRelUser::class);
            return $repository->isUserSubscribedToTicket($user, $ticket);
        }

        return false;
    }

    /**
     * Retrieves the followers of a ticket.
     */
    public static function getFollowers($ticketId): array
    {
        $em = Database::getManager();
        $repository = $em->getRepository(TicketRelUser::class);
        $ticket = $em->getRepository(Ticket::class)->find($ticketId);

        $followers = $repository->findBy(['ticket' => $ticket]);

        $users = [];
        foreach ($followers as $follower) {
            $users[] = $follower->getUser();
        }

        return $users;
    }

    /**
     * Generates an unsubscribe link for a ticket.
     */
    public static function generateUnsubscribeLink($ticketId, $userId): string
    {
        $secret = bin2hex(random_bytes(32));
        $token = new ValidationToken(
            ValidationTokenHelper::TYPE_TICKET,
            (int) $ticketId,
            ValidationTokenHelper::bindHashToUser($secret, (int) $userId)
        );
        Database::getManager()->persist($token);
        Database::getManager()->flush();

        return api_get_path(WEB_PATH).'validate/ticket/'.$secret.'?user_id='.(int) $userId;
    }
}
