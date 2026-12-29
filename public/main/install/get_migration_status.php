<?php
/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Installer\InstallerGate;
use Chamilo\CoreBundle\Installer\InstallerState;

ini_set('memory_limit', '1024M');
require_once __DIR__.'/../../../vendor/autoload.php';
require_once api_get_path(SYS_CODE_PATH).'install/install.lib.php';

// Security: this endpoint carries no authentication of its own. Refuse it, exactly like
// migrate.php already does, once the instance is installed and has no pending migration --
// otherwise an anonymous caller can read internal migration/version state on every
// installed instance (see GHSA-mfgc-693v-xq5v).
if (isInstallerLocked()) {
    http_response_code(409);
    header('Content-Type: application/json');
    echo json_encode([
        'status' => false,
        'message' => match (resolveInstallerState()) {
            InstallerState::UpgradeNotAuthorised => 'No '.InstallerGate::UPGRADE_FLAG_FILE.' found in the project root.',
            InstallerState::RecoveryNotAuthorised => 'The installer is unavailable.',
            default => 'Chamilo is already installed.',
        },
        'progress_percentage' => 0,
        'current_migration' => '',
        'redirect_to_step7' => false,
    ]);

    exit;
}

$result = checkMigrationStatus();

// Prepare the response array
$response = [
    'progress_percentage' => $result['progress_percentage'],
    'current_migration' => $result['current_migration'],
];

// Send the response as JSON
header('Content-Type: application/json');
echo json_encode($response);
