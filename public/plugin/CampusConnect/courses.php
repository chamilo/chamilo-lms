<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\Course;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\PluginBundle\CampusConnect\CourseExchange;
use Chamilo\PluginBundle\CampusConnect\EcsConnection;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

$cidReset = true;

require_once __DIR__.'/../../main/inc/global.inc.php';

require_once __DIR__.'/src/CampusConnectPlugin.php';

require_once __DIR__.'/src/EcsClient.php';

require_once __DIR__.'/src/EcsConnection.php';

require_once __DIR__.'/src/CourseExchange.php';

api_protect_admin_script();
$plugin = CampusConnectPlugin::create();
$accessUrlHelper = Container::getAccessUrlUtil();
$accessUrl = $accessUrlHelper->getCurrent();
$request = Container::getRequest();
$accessUrlId = (int) $accessUrl?->getId();
if (!$plugin->isEnabled() || $accessUrlId <= 0 || null === $request
    || ($accessUrlHelper->isMultiple() && $accessUrl->getUrl() !== $request->getSchemeAndHttpHost().'/')
    || !api_is_platform_admin_by_id(api_get_user_id(), $accessUrlId)
) {
    api_not_allowed(true);
}

$escape = static fn (string $value): string => htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
$label = static fn (string $key): string => $escape($plugin->get_lang($key));
$base = api_get_path(WEB_PLUGIN_PATH).'CampusConnect/';
$interbreadcrumb[] = ['url' => $base.'admin.php', 'name' => $plugin->get_title()];

$form = new FormValidator('campusconnect_exchange', 'post', $base.'courses.php');
$form->addSelect('operation', $plugin->get_lang('ExchangeAction'), [
    'list' => $plugin->get_lang('ExchangeList'),
    'inspect' => $plugin->get_lang('ExchangeInspect'),
    'publish' => $plugin->get_lang('ExchangePublish'),
    'update' => $plugin->get_lang('ExchangeUpdate'),
    'withdraw' => $plugin->get_lang('ExchangeWithdraw'),
]);
$form->addText('course_id', $plugin->get_lang('LocalCourseId'), false);
$form->addText('resource_id', $plugin->get_lang('EcsResourceId'), false);
$form->addText('receiver_mid', $plugin->get_lang('ReceiverMid'), false);
$form->addSelect('confirm_change', $plugin->get_lang('ConfirmChange'), ['no' => get_lang('No'), 'yes' => get_lang('Yes')]);
$form->addButton('submit_exchange', $plugin->get_lang('ExchangeRun'), 'check', 'primary');
$form->protect();
$posted = 'POST' === $request->getMethod();
$valid = $posted && $form->validate();
$values = $valid ? $form->exportValues() : [];
$client = null;

try {
    $client = EcsConnection::forPortal($accessUrlId);
} catch (InvalidArgumentException) {
    // Configuration and credentials are not shown in the browser.
}

$notice = null;
$error = $posted && !$valid ? $plugin->get_lang('AcademicInvalid') : null;
$result = null;
$received = null;
$sent = null;
$memberships = null;
$courseNames = [];
if ($valid && null !== $client) {
    $operation = $values['operation'] ?? null;
    $rawId = $values['resource_id'] ?? '';
    $rawCourse = $values['course_id'] ?? '';
    $rawMid = $values['receiver_mid'] ?? '';
    $lock = null;

    try {
        if (!in_array($operation, ['list', 'inspect', 'publish', 'update', 'withdraw'], true)) {
            throw new InvalidArgumentException('Invalid operation.');
        }
        $resourceId = is_string($rawId) && preg_match('~\A[1-9][0-9]{0,19}\z~D', $rawId) ? $rawId : null;
        if (in_array($operation, ['inspect', 'update', 'withdraw'], true) && null === $resourceId) {
            throw new InvalidArgumentException('Invalid ECS resource ID.');
        }
        $course = null;
        $metadata = null;
        $mid = null;
        if (in_array($operation, ['publish', 'update', 'withdraw'], true)) {
            if ('yes' !== ($values['confirm_change'] ?? null)) {
                throw new InvalidArgumentException('Explicit confirmation required.');
            }
            $courseId = is_string($rawCourse) ? filter_var($rawCourse, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if (false === $courseId) {
                throw new InvalidArgumentException('Invalid local course ID.');
            }
            $course = Database::getManager()->createQueryBuilder()
                ->select('c')
                ->from(Course::class, 'c')
                ->innerJoin('c.urls', 'u')
                ->where('c.id = :id')
                ->andWhere('u.url = :url')
                ->setParameter('id', $courseId)
                ->setParameter('url', $accessUrl)
                ->getQuery()->getOneOrNullResult()
            ;
            if (!$course instanceof Course) {
                throw new InvalidArgumentException('Course not available on this portal.');
            }
            // The canonical URL comes from trusted deployment configuration, never from form input.
            $portalUrl = $accessUrl->getUrl();
            if (AccessUrl::DEFAULT_ACCESS_URL === $portalUrl) {
                $portalUrl = getenv('CHAMILO_CAMPUSCONNECT_'.$accessUrlId.'_PORTAL_URL');
            }
            if (false === $portalUrl || $request->getSchemeAndHttpHost() !== rtrim($portalUrl, '/')
                || !str_starts_with($portalUrl, 'https://')) {
                throw new InvalidArgumentException('Invalid canonical portal URL.');
            }
            $portalUrl = rtrim($portalUrl, '/');
            $metadata = [
                'name' => $course->getTitle(),
                'url' => $portalUrl.'/course/'.$courseId.'/home?sid=0&gid=0',
                'courseID' => CourseExchange::courseKey($portalUrl, $courseId),
                // Do not export rich descriptions or potentially private course contents in this pilot.
                'description' => '',
                'status' => 'online',
                'lang' => $course->getCourseLanguage(),
            ];
            if ('withdraw' !== $operation) {
                if (!in_array($course->getVisibility(), [COURSE_VISIBILITY_REGISTERED, COURSE_VISIBILITY_OPEN_PLATFORM, COURSE_VISIBILITY_OPEN_WORLD], true)) {
                    throw new InvalidArgumentException('Hidden or closed courses cannot be published.');
                }
                $mid = is_string($rawMid) ? filter_var($rawMid, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
                if (false === $mid) {
                    throw new InvalidArgumentException('Invalid recipient membership.');
                }
            }
            // Avoid concurrent duplicate submissions on the same Chamilo host.
            $lock = (new LockFactory(new FlockStore()))->createLock('campusconnect-'.$metadata['courseID']);
            if (!$lock->acquire()) {
                throw new RuntimeException('A publication operation is already running.');
            }
        }
        if (\PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }

        switch ($operation) {
            case 'list':
                $memberships = $client->memberships();
                $received = $client->receivedCourseLinks();
                $sent = $client->sentCourseLinks();
                $previewStarted = microtime(true);
                foreach (array_unique(array_merge(array_slice($received, 0, 5), array_slice($sent, 0, 5))) as $id) {
                    if (microtime(true) - $previewStarted > 8) {
                        break;
                    }

                    try {
                        $courseNames[$id] = $client->courseLink($id)['name'];
                    } catch (RuntimeException) {
                        // A removed or malformed entry must not hide the other references.
                    }
                }

                break;

            case 'inspect':
                $details = $client->courseLinkDetails($resourceId);
                if (!$details['owned'] && !$details['received']) {
                    throw new RuntimeException('Resource not available to this participant.');
                }
                $result = ['id' => $resourceId, 'course' => $client->courseLink($resourceId), 'details' => $details];

                break;

            case 'publish':
                $resourceId = (new CourseExchange($client))->publish($metadata, $mid);
                $notice = $plugin->get_lang('ExchangePublished').' '.$resourceId;

                break;

            case 'update':
                $client->updateCourse($resourceId, $metadata, $mid);
                $notice = $plugin->get_lang('ExchangeUpdated');

                break;

            case 'withdraw':
                $client->withdrawCourse($resourceId, $metadata['courseID'], $metadata['url']);
                $notice = $plugin->get_lang('ExchangeWithdrawn');

                break;
        }
    } catch (InvalidArgumentException) {
        $error = $plugin->get_lang('ExchangeInvalid');
    } catch (RuntimeException) {
        $error = $plugin->get_lang('ExchangeFailed');
    } finally {
        $lock?->release();
    }
}

Display::display_header($plugin->get_title());
echo '<h2>'.$label('ExchangeHeading').'</h2><p>'.$label('ExchangeWarning').'</p>';
echo '<p><a href="'.$escape($base.'admin.php').'">'.$label('Discovery').'</a></p>';
echo '<p><a href="'.$escape($base.'academic.php').'">'.$label('AcademicHeading').'</a></p>';
if (null === $client) {
    echo Display::return_message($label('ConfigurationMissing'), 'warning');
} else {
    echo $form->returnForm();
    if (null !== $notice) {
        echo Display::return_message($escape($notice), 'success');
    }
    if (null !== $error) {
        echo Display::return_message($escape($error), 'error');
    }
    if (null !== $memberships) {
        echo '<h3>'.$label('ExchangeRecipients').'</h3><ul>';
        foreach (array_slice($memberships, 0, 100) as $row) {
            if (!$row['self']) {
                echo '<li>'.$escape($row['participant']).' — '.$escape($row['community']).' (MID '.$row['mid'].')</li>';
            }
        }
        echo '</ul>';
    }
    foreach (['ExchangeReceived' => $received, 'ExchangeSent' => $sent] as $key => $ids) {
        if (null !== $ids) {
            echo '<h3>'.$label($key).' ('.count($ids).')</h3><ul>';
            foreach (array_slice($ids, 0, 100) as $id) {
                echo '<li>'.$escape($id).(isset($courseNames[$id]) ? ' — '.$escape($courseNames[$id]) : '').'</li>';
            }
            echo '</ul>';
        }
    }
    if (null !== $result) {
        echo '<h3>'.$escape($result['course']['name']).'</h3><dl>';
        foreach ([
            'EcsResourceId' => $result['id'],
            'ExchangeOwner' => (string) $result['details']['ownerPid'],
            'ExchangeRecipients' => implode(', ', $result['details']['receiverMids']),
            'ExchangeCourseKey' => $result['course']['courseID'],
            'ExchangeCourseUrl' => $result['course']['url'],
            'ExchangeDescription' => mb_strimwidth(CourseExchange::descriptionText($result['course']['description']), 0, 4096, '…', 'UTF-8'),
        ] as $key => $value) {
            echo '<dt>'.$label($key).'</dt><dd>'.$escape($value).'</dd>';
        }
        echo '</dl>';
    }
}
Display::display_footer();
