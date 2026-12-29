<?php
/* For licensing terms, see /license.txt */

$strings['plugin_title'] = 'User Remote Services';
$strings['plugin_comment'] = 'Appends site-specific iframe-targeted user-identifying links to the menu bar.';

$strings['salt'] = 'Salt';
$strings['salt_help'] =
'Secret character string, used to derive the per-service verification key shown for each remote
service in the table below. The longest, the best.
<br/><strong>Never give this salt itself to a remote service</strong> - only give each one its own
derived "Verification key" value, shown in the services table. Only Chamilo needs to know this
salt; a service only needs to know its own derived key.
<br/><strong>Upgrading from an older version?</strong> Rotate this value now. Every service you
had already configured was previously given this salt directly (the old scheme), so rotating it
invalidates everything a remote service may have learned from it, and you will need to give each
service its newly derived "Verification key" again.';
$strings['ConfigureSaltFirst'] = 'Configure the salt above first to see this service\'s verification key.';
$strings['VerificationKey'] = 'Verification key';
$strings['VerificationKeyHelp'] =
'Give this value to this service only - never the Salt setting itself. The remote service can
check the generated URL authenticity with the following PHP expression :
<br/><code class="php">hash_equals(hash_hmac(\'sha256\', json_encode([(int) $uid, $username, $serviceId, (int) $expires], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $verificationKey), $hash) && time() <= $expires</code>
<br/>Where
<br/><code>$verificationKey</code> is this value,
<br/><code>$uid</code>, <code>$username</code>, <code>$expires</code> and <code>$hash</code> contain the matching URL parameter values, and
<br/><code>$serviceId</code> is this remote service\'s own numeric id (shown in the service management URLs above).
<br/>The hash is only valid until the <em>expires</em> timestamp, and only verifies with this
service\'s own key: a different configured service cannot verify or forge it, even though every
service\'s key is derived from the same salt.';
$strings['hide_link_from_navigation_menu'] = 'hide links from the menu';

// Please keep alphabetically sorted
$strings['CreateService'] = 'Add service to menu bar';
$strings['DeleteServices'] = 'Remove services from menu bar';
$strings['ServicesToDelete'] = 'Services to remove from menu bar';
$strings['ServiceTitle'] = 'Service title';
$strings['ServiceURL'] = 'Service web site location (URL)';
$strings['RedirectAccessURL'] = "URL to use in Chamilo to redirect user to the service (URL)";
$strings['Actions'] = 'Actions';
$strings['AddRemoteService'] = 'Add remote service';
$strings['AllUsers'] = 'All users';
$strings['CurrentServices'] = 'Current services';
$strings['DeleteService'] = 'Delete service';
$strings['EditRoles'] = 'Edit roles';
$strings['EditIcon'] = 'Change icon';
$strings['Icon'] = 'Icon';
$strings['IconHelp'] = 'The icon shown before the title of the service in the sidebar menu.';
$strings['InvalidSecurityToken'] = 'Invalid security token.';
$strings['InvalidServiceTitle'] = 'Please enter a service title.';
$strings['InvalidServiceUrl'] = 'Please enter a valid HTTP or HTTPS URL.';
$strings['MissingSaltWarning'] = 'Configure a salt before exposing remote service links. The salt is required to generate signed user URLs.';
$strings['NoServicesConfigured'] = 'No remote services have been configured yet.';
$strings['OpenInIframe'] = 'Open in iframe';
$strings['OpenRedirect'] = 'Open redirect URL';
$strings['PluginDisabledWarning'] = 'The plugin is disabled on this URL: the services do not appear in the menu and cannot be opened. Enable it in the plugin list.';
$strings['RemoteServicesDescription'] = 'Manage external services that receive signed user URLs from Chamilo. Only authenticated users can open these links.';
$strings['Roles'] = 'Roles';
$strings['RolesHelp'] = 'Only users who hold one of the checked roles see the service in the menu and can open it. Leave every role unchecked to show it to all logged-in users.';
$strings['SaveIcon'] = 'Save icon';
$strings['SaveRoles'] = 'Save roles';
$strings['ServiceCreated'] = 'The remote service has been created.';
$strings['ServiceDeleted'] = 'The remote service has been deleted.';
$strings['ServiceIconUpdated'] = 'The icon of the remote service has been updated.';
$strings['ServiceManagement'] = 'Remote service management';
$strings['ServiceRolesUpdated'] = 'The roles of the remote service have been updated.';
$strings['ServiceUnavailable'] = 'This remote service is not available. Check that the plugin is enabled, the salt is configured and the URL is valid.';
