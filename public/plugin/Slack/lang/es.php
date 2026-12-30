<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

$strings['plugin_title'] = 'Slack';
$strings['plugin_comment'] = 'Envía notificaciones y recordatorios de los cursos a un espacio de trabajo de Slack.';

$strings['webhook_url'] = 'URL del webhook entrante';
$strings['webhook_url_help'] = 'Publica las notificaciones de curso en el canal elegido al crear el webhook. Solo se usa si no hay token de bot y canal. Manténgala en secreto.';
$strings['bot_token'] = 'Token del bot';
$strings['bot_token_help'] = 'Bot User OAuth Token (xoxb-...) con los permisos chat:write, im:write, users:read y users:read.email. Necesario para los mensajes directos. Manténgalo en secreto.';
$strings['SecretKept'] = 'Ya hay un secreto guardado. Déjelo vacío para conservarlo.';
$strings['channel'] = 'Canal';
$strings['channel_help'] = 'ID del canal (p. ej. C0123456789) para las notificaciones de curso con el token del bot. Invite primero la aplicación al canal.';
$strings['notify_announcements'] = 'Anuncios del curso';
$strings['notify_announcements_help'] = 'Publica en el canal los nuevos anuncios enviados a todo el curso.';
$strings['notify_assignments'] = 'Nuevas tareas';
$strings['notify_assignments_help'] = 'Publica en el canal las nuevas tareas, con su fecha límite.';
$strings['notify_forum_posts'] = 'Mensajes del foro';
$strings['notify_forum_posts_help'] = 'Publica en el canal los nuevos temas y respuestas del foro, cuando son visibles.';
$strings['notify_grades'] = 'Notas';
$strings['notify_grades_help'] = 'Envía un mensaje directo al estudiante cuando un profesor guarda su nota en una evaluación visible del cuaderno de notas. Necesita el token del bot.';
$strings['remind_deadlines'] = 'Recordatorios de fecha límite';
$strings['remind_deadlines_help'] = 'Publica un recordatorio en el canal antes de la fecha límite de una tarea. Necesita ejecutar el comando slack:send-reminders cada día.';
$strings['deadline_days'] = 'Días antes de la fecha límite';
$strings['remind_unfinished_courses'] = 'Recordatorios de cursos sin terminar';
$strings['remind_unfinished_courses_help'] = 'Envía un mensaje directo a los estudiantes que no han terminado las lecciones de un curso y no lo han abierto desde hace unos días. Necesita el token del bot y el comando slack:send-reminders.';
$strings['inactivity_days'] = 'Días sin acceso antes del recordatorio';

$strings['NewAnnouncement'] = 'Nuevo anuncio en %s';
$strings['NewAssignment'] = 'Nueva tarea en %s';
$strings['NewForumThread'] = 'Nuevo tema del foro en %s';
$strings['NewForumReply'] = 'Nueva respuesta del foro en %s';
$strings['NewGrade'] = 'Nueva nota en %s';
$strings['GradeDetails'] = 'Tu nota en %s: %s';
$strings['DeadlineReminder'] = 'Tarea con fecha límite próxima en %s';
$strings['DueOn'] = 'Fecha límite: %s';
$strings['NoDeadline'] = 'Sin fecha límite';
$strings['UnfinishedCourseReminder'] = 'Todavía no has terminado %s';
$strings['UnfinishedCourseDetails'] = 'Tu progreso: %s %%. Continúa donde lo dejaste.';
$strings['PostedBy'] = 'Publicado por %s';
$strings['Open'] = 'Abrir';
$strings['OpenCourse'] = 'Abrir el curso';
