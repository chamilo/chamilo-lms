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
