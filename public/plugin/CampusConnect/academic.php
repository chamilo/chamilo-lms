<?php

/* For licensing terms, see /license.txt */

declare(strict_types=1);

use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\PluginBundle\CampusConnect\AcademicAccess;
use Chamilo\PluginBundle\CampusConnect\AssignmentStore;
use Chamilo\PluginBundle\CampusConnect\CourseExchange;
use Chamilo\PluginBundle\CampusConnect\EcsConnection;
use Chamilo\PluginBundle\CampusConnect\FederatedLaunch;
use Chamilo\PluginBundle\CampusConnect\RemoteEnrolment;
use Doctrine\DBAL\Exception;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

$cidReset = true;

require_once __DIR__.'/../../main/inc/global.inc.php';

require_once __DIR__.'/src/CampusConnectPlugin.php';

require_once __DIR__.'/src/EcsClient.php';

require_once __DIR__.'/src/EcsConnection.php';

require_once __DIR__.'/src/CourseExchange.php';

require_once __DIR__.'/src/AcademicAccess.php';

require_once __DIR__.'/src/AssignmentStore.php';

require_once __DIR__.'/src/RemoteEnrolment.php';

require_once __DIR__.'/src/LaunchTicket.php';

require_once __DIR__.'/src/FederatedLaunch.php';

$plugin = CampusConnectPlugin::create();
$helper = Container::getAccessUrlUtil();
$portal = $helper->getCurrent();
$request = Container::getRequest();
$actor = api_get_current_user();
$portalId = (int) $portal?->getId();
if (!$plugin->isEnabled() || null === $actor || api_is_anonymous() || $portalId <= 0 || null === $request
    || ($helper->isMultiple() && $portal->getUrl() !== $request->getSchemeAndHttpHost().'/')) {
    api_not_allowed(true);
}
$actorId = (int) $actor->getId();
$admin = api_is_platform_admin_by_id($actorId, $portalId);
$em = Database::getManager();
$access = new AcademicAccess($em, $portal, $actor, $admin);
if (!$access->canEnter()) {
    api_not_allowed(true);
}
$manage = $access->canManage();
$student = $actor->isStudent();
$courses = $access->courses();
$publish = $admin || [] !== $courses;
if (!$publish && !$manage && !$student) {
    api_not_allowed(true);
}
$sections = [];
if ($publish) {
    $sections['publications'] = 'AcademicPublications';
}
if ($manage) {
    $sections['external'] = 'AcademicExternal';
}
if ($manage || $student) {
    $sections['assignments'] = 'AcademicAssignments';
}
$section = $request->query->getString('section', (string) array_key_first($sections));
if (!isset($sections[$section])) {
    api_not_allowed(true);
}
$base = api_get_path(WEB_PLUGIN_PATH).'CampusConnect/';
$page = $base.'academic.php?section='.$section;
$escape = static fn (string $value): string => htmlspecialchars($value, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');
$label = static fn (string $key): string => $escape($plugin->get_lang($key));
$positive = static function (mixed $value): int {
    if ((!is_string($value) && !is_int($value)) || false === ($id = filter_var($value, \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]))) {
        throw new InvalidArgumentException('Invalid identifier.');
    }

    return $id;
};
$resource = static function (mixed $value): string {
    if ((!is_string($value) && !is_int($value)) || !preg_match('~\A[1-9][0-9]{0,19}\z~D', (string) $value)) {
        throw new InvalidArgumentException('Invalid resource identifier.');
    }

    return (string) $value;
};
$store = new AssignmentStore($em->getConnection());
$remoteStore = new RemoteEnrolment($em->getConnection());
$remoteAvailable = false;
$remoteRows = [];
$notice = $error = null;
$partial = count($courses) > AcademicAccess::LIMIT;
$courses = array_slice($courses, 0, AcademicAccess::LIMIT);
$local = $courseOptions = $students = $studentOptions = $received = $sent = $recipientOptions = $assignmentOptions = [];
$rows = $memberships = [];
$client = null;
$scope = null;
$portalUrl = $portal->getUrl();
if (AccessUrl::DEFAULT_ACCESS_URL === $portalUrl) {
    $portalUrl = getenv('CHAMILO_CAMPUSCONNECT_'.$portalId.'_PORTAL_URL');
}
$canonical = is_string($portalUrl) && str_starts_with($portalUrl, 'https://') && $request->getSchemeAndHttpHost() === rtrim($portalUrl, '/');
$portalUrl = $canonical ? rtrim($portalUrl, '/') : '';
$metadata = static fn ($course): array => [
    'name' => $course->getTitle(),
    'url' => $portalUrl.'/course/'.$course->getId().'/home?sid=0&gid=0',
    'courseID' => CourseExchange::courseKey($portalUrl, (int) $course->getId()),
    'description' => '', 'status' => 'online', 'lang' => $course->getCourseLanguage(),
];
$posted = 'POST' === $request->getMethod();
// The opt-in lab launch form is separate from all manager operations.
$studentLaunch = 'assignments' === $section && !$manage && $student && $canonical && FederatedLaunch::enabled($portalId)
    && Container::getAuthorizationChecker()->isGranted('IS_AUTHENTICATED_FULLY')
    && !(Container::getTokenStorage()->getToken() instanceof SwitchUserToken);
if ($posted && 'assignments' === $section && !$manage && !$studentLaunch) {
    api_not_allowed(true);
}
$form = null;
$schema = false;

try {
    if ('publications' !== $section) {
        $schema = $store->available();
        if (!$schema) {
            throw new RuntimeException('Assignment schema missing.');
        }
        if ($manage) {
            $students = $access->students();
            $partial = $partial || count($students) > AcademicAccess::LIMIT;
            $students = array_slice($students, 0, AcademicAccess::LIMIT);
            foreach ($students as $user) {
                $studentOptions[$user->getId()] = $escape($user->getFullNameWithUsername());
            }
        }
        if ('assignments' === $section) {
            $remoteAvailable = $remoteStore->available();
            $ids = $manage ? array_keys($studentOptions) : [$actorId];
            $rows = $store->forStudents($portalId, $ids);
            $partial = $partial || count($rows) > AcademicAccess::LIMIT;
            $rows = array_slice($rows, 0, AcademicAccess::LIMIT);
            if ($remoteAvailable) {
                foreach ($rows as $row) {
                    $remoteRows[$row['id']] = $remoteStore->find($portalId, (int) $row['id']);
                }
            }
            if ($manage) {
                foreach ($rows as $row) {
                    $assignmentOptions[$row['id']] = $escape($row['course_name']).' — '.$studentOptions[$row['student_id']];
                }
            }
        }
    }
    if ('assignments' !== $section) {
        if ('publications' === $section && !$canonical) {
            throw new RuntimeException('Invalid canonical portal URL.');
        }
        $client = EcsConnection::forPortal($portalId);
        $memberships = $client->memberships();
        $selfPids = $institutions = [];
        foreach ($memberships as $row) {
            if ($row['self']) {
                $selfPids[$row['pid']] = true;
            } else {
                $institutions[$row['pid']] = $row['participant'];
                $recipientOptions[$row['mid']] = $escape($row['participant'].' — '.$row['community']);
            }
        }
        if (1 !== count($selfPids)) {
            throw new RuntimeException('Ambiguous ECS participant identity.');
        }
        $scope = $client->assignmentScope((int) array_key_first($selfPids));
        $start = microtime(true);
        if ('publications' === $section) {
            foreach ($courses as $course) {
                $data = $metadata($course);
                $local[$data['courseID']] = $course;
                if (AcademicAccess::publishable($course)) {
                    $courseOptions[$course->getId()] = $escape($course->getTitleAndCode());
                }
            }
            $ids = $client->sentCourseLinks();
            $partial = $partial || count($ids) > 20;
            foreach (array_slice($ids, 0, 20) as $id) {
                if (microtime(true) - $start > 8) {
                    $partial = true;

                    break;
                }

                try {
                    $data = $client->courseLink($id);
                    $course = $local[$data['courseID']] ?? null;
                    if (null === $course || $metadata($course)['url'] !== $data['url']) {
                        continue;
                    }
                    $details = $client->courseLinkDetails($id);
                    if ($details['owned'] && !$details['received']) {
                        $sent[$id] = ['course' => $course, 'data' => $data, 'details' => $details];
                    }
                } catch (RuntimeException) {
                    $partial = true;
                }
            }
        } else {
            $ids = $client->receivedCourseLinks();
            $partial = $partial || count($ids) > 20;
            foreach (array_slice($ids, 0, 20) as $id) {
                if (microtime(true) - $start > 8) {
                    $partial = true;

                    break;
                }

                try {
                    $details = $client->courseLinkDetails($id);
                    if ($details['received'] && !$details['owned'] && isset($institutions[$details['ownerPid']])) {
                        $data = $client->courseLink($id);
                        $received[$id] = ['data' => $data, 'details' => $details, 'institution' => $institutions[$details['ownerPid']]];
                    }
                } catch (RuntimeException) {
                    $partial = true;
                }
            }
        }
    }
    if ('publications' === $section || $manage) {
        $form = new FormValidator('campusconnect_academic', 'post', $page);
        $none = ['' => $plugin->get_lang('AcademicSelect')];
        if ('publications' === $section) {
            $form->addSelect('operation', $plugin->get_lang('ExchangeAction'), [
                'publish' => $plugin->get_lang('ExchangePublish'), 'update' => $plugin->get_lang('ExchangeUpdate'), 'withdraw' => $plugin->get_lang('ExchangeWithdraw'),
            ]);
            $form->addSelect('course_id', $plugin->get_lang('AcademicLocalCourse'), $none + $courseOptions);
            $options = [];
            foreach ($sent as $id => $item) {
                $options[$id] = $escape($item['data']['name']);
            }
            $form->addSelect('resource_id', $plugin->get_lang('AcademicPublication'), $none + $options);
            $form->addSelect('receiver_mid', $plugin->get_lang('AcademicInstitution'), $none + $recipientOptions);
        } elseif ('external' === $section) {
            $options = [];
            foreach ($received as $id => $item) {
                if ('' !== trim($item['data']['courseID'])) {
                    $options[$id] = $escape($item['data']['name'].' — '.$item['institution']);
                }
            }
            $form->addSelect('resource_id', $plugin->get_lang('AcademicExternalCourse'), $none + $options);
            $form->addSelect('student_id', $plugin->get_lang('AcademicStudent'), $none + $studentOptions);
        } else {
            $form->addSelect('assignment_id', $plugin->get_lang('AcademicAssignment'), $none + $assignmentOptions);
            if ($remoteAvailable) {
                $form->addSelect('assignment_operation', $plugin->get_lang('ExchangeAction'), [
                    'remove_local' => $plugin->get_lang('AcademicRevoke'), 'submit_remote' => $plugin->get_lang('RemoteSubmit'),
                    'refresh_remote' => $plugin->get_lang('RemoteRefresh'), 'withdraw_remote' => $plugin->get_lang('RemoteWithdraw'),
                ]);
            }
        }
        $form->addSelect('confirm_change', $plugin->get_lang('AcademicConfirm'), ['no' => get_lang('No'), 'yes' => get_lang('Yes')]);
        $form->addButton('submit_academic', $plugin->get_lang(match ($section) {
            'external' => 'AcademicAssign', 'assignments' => $remoteAvailable ? 'ExchangeRun' : 'AcademicRevoke', default => 'ExchangeRun'
        }), 'check', 'primary');
        $form->protect();
    }
    if ($studentLaunch && $remoteAvailable) {
        $launchOptions = [];
        foreach ($rows as $row) {
            if ('submitted' === ($remoteRows[$row['id']]['state'] ?? null)) {
                $launchOptions[$row['id']] = $escape($row['course_name']);
            }
        }
        if ([] !== $launchOptions) {
            $form = new FormValidator('campusconnect_student_launch', 'post', $page);
            $form->addSelect('assignment_id', $plugin->get_lang('AcademicExternalCourse'), ['' => $plugin->get_lang('AcademicSelect')] + $launchOptions);
            $form->addButton('submit_launch', $plugin->get_lang('FederatedLaunch'), 'check', 'primary');
            $form->protect();
        }
    }
    if ($posted && $studentLaunch) {
        if (null === $form || !$form->validate() || $request->headers->get('Origin') !== $request->getSchemeAndHttpHost() || !$access->canEnter()) {
            throw new InvalidArgumentException('Invalid launch form.');
        }
        $id = $positive($form->exportValues()['assignment_id'] ?? null);
        if (!isset($launchOptions[$id])) {
            throw new InvalidArgumentException('Invalid launch assignment.');
        }
        if (\PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        $lock = (new LockFactory(new FlockStore()))->createLock('campusconnect-assignment-'.$portalId.'-'.$id);
        if (!$lock->acquire()) {
            throw new RuntimeException('Concurrent assignment operation.');
        }

        try {
            $assignment = $store->find($portalId, $id);
            $remote = $remoteStore->find($portalId, $id);
            if (false === $assignment || null === $remote) {
                throw new RuntimeException('Launch assignment is unavailable.');
            }
            $ticket = FederatedLaunch::issue(EcsConnection::forPortal($portalId), $assignment, $remote, $portalId, $actorId);
        } finally {
            $lock->release();
        }
        // Never send credentials in the browser URL or to a browser-selected destination.
        header('Cache-Control: no-store, private');
        header('Referrer-Policy: origin');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action ".$ticket['origin']);
        header('Content-Type: text/html; charset=UTF-8');
        echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>CampusConnect</title><h1>'.$label('FederatedLaunch').'</h1>';
        echo '<p>'.$label('FederatedContinueHint').'</p><form method="post" action="'.$escape($ticket['destination']).'">';
        echo '<input type="hidden" name="stage" value="prepare"><input type="hidden" name="ticket" value="'.$escape($ticket['hash']).'">';
        echo '<input type="hidden" name="proof" value="'.$escape($ticket['proof']).'"><button type="submit">'.$label('FederatedContinue').'</button></form></html>';

        exit;
    }
    if ($posted) {
        if (null === $form || !$form->validate()) {
            throw new InvalidArgumentException('Invalid form submission.');
        }
        $values = $form->exportValues();
        if ('yes' !== ($values['confirm_change'] ?? null) || !$access->canEnter()) {
            throw new InvalidArgumentException('Invalid confirmation or actor.');
        }
        if (\PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
        if ('publications' === $section) {
            $operation = $values['operation'] ?? null;
            if (!in_array($operation, ['publish', 'update', 'withdraw'], true)) {
                throw new InvalidArgumentException('Invalid publication operation.');
            }
            $id = null;
            if ('publish' === $operation) {
                $courseId = $positive($values['course_id'] ?? null);
                if (!isset($courseOptions[$courseId])) {
                    throw new InvalidArgumentException('Course is not selectable.');
                }
            } else {
                $id = $resource($values['resource_id'] ?? null);
                if (!isset($sent[$id])) {
                    throw new InvalidArgumentException('Publication is not selectable.');
                }
                $courseId = (int) $sent[$id]['course']->getId();
            }
            $course = $access->course($courseId);
            if (null === $course || ('withdraw' !== $operation && !AcademicAccess::publishable($course))) {
                throw new InvalidArgumentException('Course publication is not allowed.');
            }
            $data = $metadata($course);
            $lock = (new LockFactory(new FlockStore()))->createLock('campusconnect-'.$data['courseID']);
            if (!$lock->acquire()) {
                throw new RuntimeException('Concurrent publication operation.');
            }

            try {
                if ('withdraw' === $operation) {
                    $client->withdrawCourse($id, $data['courseID'], $data['url']);
                    unset($sent[$id]);
                    $notice = 'ExchangeWithdrawn';
                } else {
                    $mid = $positive($values['receiver_mid'] ?? null);
                    if (!isset($recipientOptions[$mid])) {
                        throw new InvalidArgumentException('Recipient is not selectable.');
                    }
                    if ('publish' === $operation) {
                        $id = (new CourseExchange($client))->publish($data, $mid);
                        $notice = 'AcademicPublished';
                    } else {
                        $client->updateCourse($id, $data, $mid);
                        $notice = 'ExchangeUpdated';
                    }
                    $sent[$id] = ['course' => $course, 'data' => $data, 'details' => ['receiverMids' => [$mid]]];
                }
            } finally {
                $lock->release();
            }
        } elseif ('external' === $section && $manage) {
            $id = $resource($values['resource_id'] ?? null);
            $studentId = $positive($values['student_id'] ?? null);
            if (!isset($received[$id], $studentOptions[$studentId]) || null === $access->student($studentId)) {
                throw new InvalidArgumentException('Assignment is not allowed.');
            }
            $details = $client->courseLinkDetails($id);
            $data = $client->courseLink($id);
            $selected = $received[$id];
            if (!$details['received'] || $details['owned'] || $details['ownerPid'] !== $selected['details']['ownerPid']
                || $data['courseID'] !== $selected['data']['courseID'] || null === $access->student($studentId)) {
                throw new RuntimeException('Course identity or assignment scope changed.');
            }
            $notice = $store->assign($portalId, $studentId, $actorId, $scope, $id, $data, $details, $selected['institution']) ? 'AcademicAssigned' : 'AcademicAlreadyAssigned';
        } elseif ('assignments' === $section && $manage) {
            $id = $positive($values['assignment_id'] ?? null);
            $row = $store->find($portalId, $id);
            if (!isset($assignmentOptions[$id]) || false === $row || null === $access->student((int) $row['student_id'])) {
                throw new InvalidArgumentException('Assignment is not available.');
            }
            $operation = $values['assignment_operation'] ?? 'remove_local';
            $lock = (new LockFactory(new FlockStore()))->createLock('campusconnect-assignment-'.$portalId.'-'.$id);
            if (!$lock->acquire()) {
                throw new RuntimeException('Concurrent assignment operation.');
            }

            try {
                if ('remove_local' === $operation) {
                    if ($remoteAvailable && null !== $remoteStore->find($portalId, $id)) {
                        $error = 'RemoteRetainAssignment';
                    } else {
                        if (!$store->revoke($portalId, $id, (int) $row['student_id'])) {
                            throw new RuntimeException('Assignment changed.');
                        }
                        $rows = array_values(array_filter($rows, static fn (array $item): bool => (int) $item['id'] !== $id));
                        $notice = 'AcademicRevoked';
                    }
                } elseif ($remoteAvailable && in_array($operation, ['submit_remote', 'refresh_remote', 'withdraw_remote'], true)) {
                    $current = $store->find($portalId, $id);
                    if (false === $current || null === $access->student((int) $current['student_id'])) {
                        throw new InvalidArgumentException('Assignment is no longer authorised.');
                    }
                    $client = EcsConnection::forPortal($portalId);
                    $remote = $remoteStore->find($portalId, $id);
                    if (null !== $remote && ($remote['student_id'] !== (int) $current['student_id']
                        || $remote['ecs_scope'] !== $current['ecs_scope'] || $remote['catalogue_id'] !== (string) $current['resource_id']
                        || $remote['owner_pid'] !== (int) $current['owner_pid'])) {
                        throw new RuntimeException('Remote request does not match the local assignment.');
                    }
                    if ('submit_remote' === $operation && null === $remote) {
                        $remoteStore->submit($client, $current, RemoteEnrolment::configuredMappings($portalId));
                    } elseif ('refresh_remote' === $operation && null !== $remote) {
                        $remoteStore->refresh($client, $remote);
                    } elseif ('withdraw_remote' === $operation && null !== $remote) {
                        $remoteStore->withdraw($client, $remote);
                    } else {
                        throw new InvalidArgumentException('Invalid remote request operation.');
                    }
                    $notice = 'RemoteProcessed';
                } else {
                    throw new InvalidArgumentException('Invalid assignment operation.');
                }
            } finally {
                try {
                    if ($remoteAvailable) {
                        $remoteRows[$id] = $remoteStore->find($portalId, $id);
                    }
                } finally {
                    $lock->release();
                }
            }
        } else {
            api_not_allowed(true);
        }
    }
} catch (InvalidArgumentException) {
    $error = 'AcademicInvalid';
} catch (Exception|RuntimeException) {
    $error = !$schema && 'publications' !== $section ? 'AcademicSchemaMissing' : 'AcademicFailed';
}

Display::display_header($plugin->get_title());
echo '<h2>'.$label('AcademicHeading').'</h2><p>'.$label('AcademicWarning').'</p><nav aria-label="CampusConnect">';
foreach ($sections as $key => $text) {
    echo '<a class="btn btn--plain" href="'.$escape($base.'academic.php?section='.$key).'">'.$label($text).'</a> ';
}
if ($admin) {
    echo '<a class="btn btn--plain" href="'.$escape($base.'admin.php').'">'.$label('Discovery').'</a>';
}
echo '</nav><h3>'.$label($sections[$section]).'</h3>';
if (null !== $notice) {
    echo Display::return_message($label($notice), 'success');
    echo '<p><a href="'.$escape($page).'">'.$label('AcademicRefresh').'</a></p>';
}
if (null !== $error) {
    echo Display::return_message($label($error), 'warning');
}
if ($partial) {
    echo Display::return_message($label('AcademicPartial'), 'warning');
}
if (null !== $form && null === $notice) {
    echo $form->returnForm();
}
$table = static function (array $headings, array $data) use ($label, $escape): void {
    if ([] === $data) {
        echo '<p>'.$label('AcademicEmpty').'</p>';

        return;
    }
    echo '<div class="table-responsive"><table class="table table-striped"><thead><tr>';
    foreach ($headings as $heading) {
        echo '<th scope="col">'.$label($heading).'</th>';
    }
    echo '</tr></thead><tbody>';
    foreach ($data as $row) {
        echo '<tr>';
        foreach ($row as $cell) {
            echo '<td>'.$escape((string) $cell).'</td>';
        }
        echo '</tr>';
    }
    echo '</tbody></table></div>';
};
if ('publications' === $section) {
    $data = [];
    foreach ($sent as $id => $item) {
        $mids = array_map(static fn (int $mid): string => (string) $mid, $item['details']['receiverMids']);
        $data[] = [$item['data']['name'], implode(', ', $mids), $id];
    }
    $table(['AcademicLocalCourse', 'ExchangeRecipients', 'EcsResourceId'], $data);
} elseif ('external' === $section) {
    $data = [];
    foreach ($received as $item) {
        $data[] = [$item['data']['name'], $item['institution'], mb_strimwidth(CourseExchange::descriptionText($item['data']['description']), 0, 300, '…', 'UTF-8')];
    }
    $table(['AcademicExternalCourse', 'AcademicInstitution', 'ExchangeDescription'], $data);
} else {
    $data = [];
    foreach ($rows as $row) {
        $remoteState = $remoteRows[$row['id']]['state'] ?? null;
        $status = match ($remoteState) {
            'submitting' => 'RemoteSubmitting', 'submitted' => 'RemoteSubmitted', 'withdrawing' => 'RemoteWithdrawing',
            'withdrawn' => 'RemoteWithdrawn', 'missing' => 'RemoteMissing', default => 'AcademicPending',
        };
        $data[] = [$row['course_name'], $row['institution_name'], $manage ? html_entity_decode($studentOptions[$row['student_id']] ?? '', \ENT_QUOTES, 'UTF-8') : $actor->getFullName(), $row['assigned_at'], $plugin->get_lang($status)];
    }
    $table(['AcademicExternalCourse', 'AcademicInstitution', 'AcademicStudent', 'AcademicAssignedAt', 'AcademicStatus'], $data);
}
Display::display_footer();
