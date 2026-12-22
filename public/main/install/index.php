<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Helpers\LanguageHelper;
use Chamilo\CoreBundle\Helpers\ScimHelper;
use Chamilo\CoreBundle\Installer\InstallerDatabase;
use Chamilo\CoreBundle\Installer\InstallerGate;
use Chamilo\CoreBundle\Installer\InstallerState;
use Chamilo\Kernel;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\ErrorHandler\Debug;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session as HttpSession;
use Symfony\Component\Translation\Loader\PoFileLoader;
use Symfony\Component\Translation\Translator;

/**
 * Chamilo installation.
 *
 * As seen from the user, the installation proceeds in 6 steps.
 * The user is presented with several pages where he/she has to make choices
 * and/or fill in data.
 *
 * The aim is, as always, to have good default settings and suggestions.
 *
 * @todo reduce high level of duplication in this code
 * @todo (busy) organise code into functions
 */
$originalDisplayErrors = ini_get('display_errors');
$originalMemoryLimit = ini_get('memory_limit');

ini_set('display_errors', '1');
ini_set('log_errors', '1');
ini_set('memory_limit', -1);
ini_set('max_execution_time', 0);
error_reporting(-1);

/*
 * PCRE JIT probe. PHP compiles regular expressions to machine code (pcre.jit=1, the default), which needs memory that
 * is both writable and executable. Some servers forbid it (SELinux, systemd's MemoryDenyWriteExecute, hardened kernels,
 * containers), and PHP then emits "Allocation of JIT memory failed" the first time a regular expression is used.
 * Symfony's error handler turns that warning into an exception and the installer ends in an HTTP 500 error, so it is
 * detected here, before anything else uses a regular expression, to explain how to solve it.
 */
$pcreJitError = null;
set_error_handler(static function (int $errno, string $errstr) use (&$pcreJitError): bool {
    if (false !== stripos($errstr, 'JIT')) {
        $pcreJitError = $errstr;

        return true;
    }

    return false;
});
preg_match('/^(?:ab|cd)+\d{2}$/u', 'abcd12');
restore_error_handler();

if (null !== $pcreJitError) {
    $docUrl = 'https://www.php.net/manual/en/pcre.configuration.php#ini.pcre.jit';
    $steps = [
        'Disable PCRE JIT (simplest, regular expressions are just a bit slower)' => [
            'In php.ini, for both the web server and the command line: pcre.jit = 0',
            'or in an Apache virtual host: php_admin_value pcre.jit 0',
            'or in a PHP-FPM pool file: php_admin_value[pcre.jit] = 0',
            'Then restart the web server (or PHP-FPM).',
        ],
        'Allow PHP to allocate executable memory (keeps PCRE JIT, which is faster)' => [
            'systemd: remove MemoryDenyWriteExecute=yes from the service, or set MemoryDenyWriteExecute=no in a drop-in file '
                .'(systemctl show apache2 -p MemoryDenyWriteExecute tells you), then reload systemd and restart the service.',
            'SELinux: setsebool -P httpd_execmem 1',
            'Containers and other sandboxes: use a security profile that does not forbid executable memory mappings.',
        ],
    ];

    if ('cli' === PHP_SAPI) {
        fwrite(STDERR, "PCRE JIT is not allowed on this server: $pcreJitError\n");
        foreach ($steps as $title => $lines) {
            fwrite(STDERR, "\n$title\n  - ".implode("\n  - ", $lines)."\n");
        }
        fwrite(STDERR, "\nSee $docUrl\n");

        exit(1);
    }

    $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    http_response_code(500);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>Chamilo installation - PCRE JIT is not allowed</title>'
        .'<style>body{font-family:Arial,sans-serif;background:#f4f6f8;color:#222;margin:0;padding:2rem}'
        .'main{max-width:46rem;margin:0 auto;background:#fff;border-radius:8px;padding:1.5rem 2rem;box-shadow:0 1px 4px rgba(0,0,0,.15)}'
        .'h1{font-size:1.4rem;margin-top:0}code,pre{background:#eef1f4;border-radius:4px;padding:.1rem .35rem}'
        .'pre{padding:.6rem;white-space:pre-wrap}li{margin:.3rem 0}.err{border-left:4px solid #c0392b;padding:.4rem .8rem;background:#fdf1f0}</style></head><body><main>'
        .'<h1>The installation cannot start: PCRE JIT is not allowed on this server</h1>'
        .'<p>PHP speeds up regular expressions by compiling them to machine code (PCRE JIT). That needs the permission to '
        .'allocate executable memory, and this server does not give it to PHP. PHP reported:</p>'
        .'<p class="err">'.$e($pcreJitError).'</p>'
        .'<p>Chamilo cannot work around this by itself. Solve it in one of the two following ways, then reload this page:</p>';
    $n = 1;
    foreach ($steps as $title => $lines) {
        echo '<h2 style="font-size:1.1rem">'.$n++.'. '.$e($title).'</h2><ul>';
        foreach ($lines as $line) {
            echo '<li>'.$e($line).'</li>';
        }
        echo '</ul>';
    }
    echo '<p>See the <a href="'.$e($docUrl).'" target="_blank" rel="noopener">PHP documentation about pcre.jit</a>.</p>'
        .'</main></body></html>';

    exit;
}

require_once __DIR__.'/../../../vendor/autoload.php';

define('SYSTEM_INSTALLATION', 1);
define('INSTALL_TYPE_UPDATE', 'update');
define('FORM_FIELD_DISPLAY_LENGTH', 40);
define('DATABASE_FORM_FIELD_DISPLAY_LENGTH', 25);
define('MAX_FORM_FIELD_LENGTH', 80);

api_check_php_version();
ob_implicit_flush();
Debug::enable();

// Create .env file
/*$envFile = api_get_path(SYMFONY_SYS_PATH).'.env';
if (file_exists($envFile)) {
    echo "Chamilo is already installed. File $envFile exists.";
    exit;
}*/

// Defaults settings
putenv('APP_LOCALE=en_US');
putenv('APP_ENCRYPT_METHOD="bcrypt"');
putenv('DATABASE_HOST=');
putenv('DATABASE_PORT=');
putenv('DATABASE_NAME=');
putenv('DATABASE_USER=');
putenv('DATABASE_PASSWORD=');
putenv('APP_ENV=dev');
putenv('APP_DEBUG=1');

session_start();

Container::$session = new HttpSession();

require_once 'install.lib.php';

$envFile = api_get_path(SYMFONY_SYS_PATH).'.env';
$versionInfo = require __DIR__.'/version.php';
$installerVersion = $versionInfo['new_version'] ?? null;

// The wizard has no authentication of its own, so it stays reachable only while it
// still has work to do: a fresh install, a half-installed instance, or an installed
// platform with pending migrations (the 1.11.x and 2.x upgrades).
if (isInstallerLocked()) {
    $lockedState = resolveInstallerState();
    $needsUpgradeFlag = InstallerState::UpgradeNotAuthorised === $lockedState;
    $needsRecoveryFlag = InstallerState::RecoveryNotAuthorised === $lockedState;

    header('HTTP/1.1 409 Conflict');
    echo '<!doctype html><meta charset="utf-8">';
    $title = 'Chamilo already installed';
    if ($needsUpgradeFlag) {
        $title = 'Upgrade not enabled';
    } elseif ($needsRecoveryFlag) {
        $title = 'Installer unavailable';
    }
    echo '<title>'.$title.'</title>';
    echo '<div style="font-family:system-ui;max-width:760px;margin:64px auto;padding:24px;border:1px solid #e5e7eb;border-radius:12px">';

    if ($needsUpgradeFlag) {
        echo '<h1>No '.InstallerGate::UPGRADE_FLAG_FILE.' found in the project root</h1>';
        echo '<p>This platform has pending migrations, but the upgrade is not enabled yet.</p>';
        echo '<p>Create an empty <code>'.InstallerGate::UPGRADE_FLAG_FILE.'</code> file next to';
        echo ' <code>.env</code>, then reload this page. The installer deletes it once the upgrade';
        echo ' is over.</p>';
    } elseif ($needsRecoveryFlag) {
        echo '<h1>The installer is unavailable</h1>';
        echo '<p>Chamilo is installed and the installer cannot run right now.</p>';
        echo '<p>Check the server and its database connection, then reload this page.</p>';
    } else {
        echo '<h1>Chamilo is already installed</h1>';
        echo '<p>The install wizard is disabled because the platform is already installed and up-to-date.</p>';
        echo '<p>If an upgrade is pending, run <code>php bin/console doctrine:migrations:status</code> to check it.';
        echo ' An installation that predates the migration metadata seeding needs its migration';
        echo ' history recorded once, from the Health check block of the administration page.</p>';
        echo '<p>If you need a fresh install, set <code>APP_INSTALLED=0</code> or remove <code>.env</code> first.</p>';
    }

    echo '</div>';
    exit;
}

$httpRequest = Request::createFromGlobals();
$installationLanguage = 'en_US';

// Request::get() is deprecated since symfony/http-foundation 7.4; check the
// bags directly in the same attributes -> query -> request priority order.
$langParam = $httpRequest->attributes->get('language_list')
    ?? $httpRequest->query->get('language_list')
    ?? $httpRequest->request->get('language_list');
if ($langParam !== null && $langParam !== '') {
    $search = ['../', '\\0'];
    $candidate = str_replace($search, '', urldecode($langParam));
    // Accept only a locale-shaped value. This value reaches the Symfony
    // Translator, which throws Invalid "<value>" locale verbatim into the PHP
    // error log for anything else; reflecting attacker text (e.g. inline PHP)
    // there is the write half of a log-poisoning chain. Fall back to the
    // default rather than pass an unvalidated locale through.
    $installationLanguage = 1 === preg_match('/^[A-Za-z0-9_-]{1,32}$/', $candidate)
        ? $candidate
        : 'en_US';
    ChamiloSession::write('install_language', $installationLanguage);
} elseif (ChamiloSession::has('install_language')) {
    $installationLanguage = ChamiloSession::read('install_language');
} else {
    $installationLanguage = detectBrowserLanguage($httpRequest);
}

// Set translation
$translator = new Translator($installationLanguage);
$translator->addLoader('po', new PoFileLoader());

$translationsPath = api_get_path(SYMFONY_SYS_PATH).'translations/';
$baseInstallationLanguage = explode('_', $installationLanguage, 2)[0];
$langResourceCandidates = array_unique([
    $translationsPath.'messages.'.$installationLanguage.'.po',
    $translationsPath.'messages.'.$baseInstallationLanguage.'.po',
]);

foreach ($langResourceCandidates as $langResourceFile) {
    if (file_exists($langResourceFile)) {
        $translator->addResource('po', $langResourceFile, $installationLanguage);
        break;
    }
}

Container::$translator = $translator;

// The function api_get_setting() might be called within the installation scripts.
// We need to provide some limited support for it through initialization of the
// global array-type variable $_setting.
$_setting = [
    'platform_charset' => 'UTF-8',
    'server_type' => 'production', // 'production' | 'test'
    'permissions_for_new_directories' => '0770',
    'permissions_for_new_files' => '0660',
    'stylesheets' => 'chamilo',
];

$encryptPassForm = 'bcrypt';
$urlAppendPath = '';
$urlForm = '';
$pathForm = '';
$emailForm = '';
$dbHostForm = 'localhost';
$dbUsernameForm = 'root';
$dbPassForm = '';
$dbNameForm = 'chamilo';
$dbPortForm = 3306;
$dbDriverForm = InstallerDatabase::MYSQL;
$dbSqlitePathForm = InstallerDatabase::DEFAULT_SQLITE_PATH;
$dbTrustServerCertificateForm = '';
$allowSelfReg = 'approval';
$allowSelfRegProf = 1;
$adminLastName = get_lang('Doe');
$adminFirstName = get_lang('John');
$loginForm = 'admin';
$passForm = '';
$institutionUrlForm = 'https://chamilo.org';
$languageForm = $installationLanguage;
$campusForm = 'My campus';
$educationForm = 'Albert Einstein';
$adminPhoneForm = '(000) 001 02 03';
$institutionForm = 'My Organisation';
$timezoneForm = getInstallerDefaultTimezone();
$session_lifetime = 360000;
$installationGuideLink = '../../documentation/installation_guide.html';
$mailerFromEmail = $_POST['mailerFromEmail'] ?? '';
$mailerFromName = $_POST['mailerFromName'] ?? '';
$mailerDsn = $_POST['mailerDsn'] ?? ($_POST['mailer_dsn'] ?? '');

// Setting the error reporting levels.
error_reporting(E_ALL);

// Upgrading from any subversion of 1.11.x
$upgradeFromVersion = [
    '1.11.0',
    '1.11.1',
    '1.11.2',
    '1.11.4',
    '1.11.6',
    '1.11.8',
    '1.11.10',
    '1.11.11',
    '1.11.12',
    '1.11.14',
    '1.11.16',
    '1.11.18',
    '1.11.20',
    '1.11.22',
    '1.11.24',
    '1.11.26',
    '1.11.28',
    '1.11.30',
    '1.11.32',
    '1.11.34',
    '1.11.36',
    '1.11.38',
    '1.11.40',
    // Not released yet: security fixes planned for the 1.11 branch.
    '1.11.42',
];

$my_old_version = '';
if (empty($tmp_version)) {
    $tmp_version = get_config_param('system_version');
}

if (!empty($_POST['old_version'])) {
    $my_old_version = $_POST['old_version'];
} elseif (!empty($tmp_version)) {
    $my_old_version = $tmp_version;
}

$versionData = require __DIR__.'/version.php';
$new_version = $versionData['new_version'];

// A protection measure for already installed systems.
/*if (isAlreadyInstalledSystem()) {
    echo 'Portal already installed';
    exit;
}*/

/* STEP 1 : INITIALIZES FORM VARIABLES IF IT IS THE FIRST VISIT */
$badUpdatePath = false;
$upgradeNotAuthorised = false;
$emptyUpdatePath = true;
$proposedUpdatePath = '';

if (!empty($_POST['updatePath'])) {
    $proposedUpdatePath = $_POST['updatePath'];
}

$checkMigrationStatus = [];
$isUpdateAvailable = isUpdateAvailable();

// A modern upgrade is recognised from the schema. isInstallerLocked() above already
// refused an installed platform with no pending migration, so reaching this point with
// a 2.x schema means an upgrade is due.
$isModernUpdate = false;

if ($isUpdateAvailable) {
    try {
        $isModernUpdate = InstallerGate::isModernSchema(Database::getManager()->getConnection());
    } catch (\Throwable $e) {
        error_log('Installer: Could not inspect the source database schema: '.$e->getMessage());
    }
}

if ($isModernUpdate && empty($proposedUpdatePath)) {
    // Chamilo 2.x already stores DB configuration in .env and its 2.x schema no
    // longer needs the 1.11 source-tree path. Keep the active update tree as the
    // path so the wizard can continue without asking for a legacy directory.
    $proposedUpdatePath = api_add_trailing_slash(api_get_path(SYMFONY_SYS_PATH));
    $emptyUpdatePath = false;
}

if ($isModernUpdate) {
    $existingEncryptMethod = get_config_param('password_encryption', $proposedUpdatePath);
    if (is_string($existingEncryptMethod) && '' !== trim($existingEncryptMethod)) {
        $encryptPassForm = trim($existingEncryptMethod);
    }
}

// Step2.vue intentionally navigates to this GET URL for the upgrade action.
// Normalize it into the same internal state as the historical POST flow.
if ('step2_update_8' === ($_GET['step'] ?? '')) {
    $_POST['step2_update_8'] = '1';
    $_POST['updatePath'] = $proposedUpdatePath;
    $_POST['old_version'] = $my_old_version;
}

if (isset($_POST['step2_install']) || isset($_POST['step2_update_8']) || isset($_POST['step2_update_6'])) {
    if (isset($_POST['step2_install'])) {
        $installType = 'new';
        $_POST['step2'] = 1;
    } else {
        $installType = 'update';

        // An upgrade needs a deliberate act on the server, because these endpoints carry
        // no authentication. Ask for it here, before the database form: step 4 writes
        // .env, and from that request on the gate treats this platform as installed and
        // refuses the wizard without the flag file.
        $upgradeNotAuthorised = !InstallerGate::isUpgradeAuthorised(api_get_path(SYMFONY_SYS_PATH));

        if (!$upgradeNotAuthorised && isset($_POST['step2_update_8'])) {
            $emptyUpdatePath = false;
            $proposedUpdatePath = api_add_trailing_slash(empty($_POST['updatePath']) ? api_get_path(SYMFONY_SYS_PATH) : $_POST['updatePath']);

            if (file_exists($proposedUpdatePath)) {
                // Recompute from the path just submitted rather than trusting $my_old_version:
                // that value was derived earlier from the stale 'old_version' hidden field (echoed
                // back from the previous, path-less render), which otherwise silently overrides the
                // correct detection for this submission.
                $detectedOldVersion = get_config_param('system_version', $proposedUpdatePath);
                $isLegacy111Update = 1 === preg_match('/^1\.11\.\d+$/', (string) $detectedOldVersion);
                if ($isLegacy111Update || $isModernUpdate) {
                    $_POST['step2'] = 1;
                    $my_old_version = $detectedOldVersion;
                } else {
                    $badUpdatePath = true;
                }
            } else {
                $badUpdatePath = true;
            }
        }
    }
} elseif (isset($_POST['step1'])) {
    $_POST['updatePath'] = '';
    $installType = $_GET['installType'] ?? '';
    $updateFromConfigFile = '';
    unset($_GET['running']);
} else {
    $installType = $_GET['installType'] ?? '';
    $updateFromConfigFile = $_GET['updateFromConfigFile'] ?? false;
}

$showEmailNotCheckedToStudent = 1;
$userMailCanBeEmpty = null;
$checkEmailByHashSent = null;

if (!isset($_GET['running'])) {
    // Extract the path to append to the url if Chamilo is not installed on the web root directory.
    $urlAppendPath = api_remove_trailing_slash(api_get_path(REL_PATH));
    $urlForm = api_get_path(WEB_PATH);
    $pathForm = api_get_path(SYS_PATH);
    $emailForm = 'webmaster@localhost';
    if (!empty($_SERVER['SERVER_ADMIN'])) {
        $emailForm = $_SERVER['SERVER_ADMIN'];
    }
    $email_parts = explode('@', $emailForm);
    if (isset($email_parts[1]) && 'localhost' === $email_parts[1]) {
        $emailForm .= '.localdomain';
    }

    $loginForm = 'admin';
    // CHAMILO_INSTALLER_DEFAULT_ADMIN_PASSWORD is a server-side-only escape
    // hatch for automated test installs (set via Apache's SetEnv in the
    // CI-only .github/gh-apache vhost, never reachable via any request
    // parameter) so a deterministic admin password can be asserted
    // afterward instead of an unpredictable generated one. Checks $_SERVER
    // as well as getenv(): under mod_php specifically, getenv() doesn't
    // reliably see values Apache sets via SetEnv, while $_SERVER does.
    // Falls back to the normal random generation whenever neither is set,
    // i.e. for every real install.
    $defaultAdminPassword = getenv('CHAMILO_INSTALLER_DEFAULT_ADMIN_PASSWORD');
    if (false === $defaultAdminPassword || '' === $defaultAdminPassword) {
        $defaultAdminPassword = $_SERVER['CHAMILO_INSTALLER_DEFAULT_ADMIN_PASSWORD'] ?? '';
    }
    $passForm = '' !== $defaultAdminPassword ? $defaultAdminPassword : api_generate_password(12, false);
    $institutionUrlForm = 'https://chamilo.org';
    $checkEmailByHashSent = 0;
    $userMailCanBeEmpty = 1;
    $allowSelfReg = 'approval';
    $allowSelfRegProf = 1; //by default, a user can register as teacher (but moderation might be in place)
    if (!empty($_GET['profile'])) {
        $installationProfile = htmlentities($_GET['profile']);
    }
} else {
    // Walk the leaves only: trim() throws a TypeError on the intermediate arrays
    // that a nested input such as a[b][c] produces.
    array_walk_recursive($_POST, static function (&$val): void {
        if (is_string($val)) {
            $val = trim($val);
        }
    });

    foreach ($_POST as $key => $val) {
        $GLOBALS[$key] = $val;
    }
}

// Only a PHP timezone identifier may reach the settings table.
if (!is_string($timezoneForm) || !isValidInstallerTimezone($timezoneForm)) {
    $timezoneForm = getInstallerDefaultTimezone();
}

/* NEXT STEPS IMPLEMENTATION */
$total_steps = 7;
$current_step = 1;
if (!$_POST) {
    $current_step = 1;
} elseif ($httpRequest->request->get('language_list') || !empty($_POST['step1']) || ((isset($_POST['step2_update_8']) || isset($_POST['step2_update_6'])) && ($emptyUpdatePath || $badUpdatePath || $upgradeNotAuthorised))) {
    $current_step = 2;
} elseif (!empty($_POST['step2']) || (isset($_POST['step2_update_8']) || isset($_POST['step2_update_6']))) {
    $current_step = 3;
} elseif (isset($_POST['step3'])) {
    $current_step = 4;
} elseif (isset($_POST['step4'])) {
    $current_step = 5;
} elseif (isset($_POST['step5'])) {
    $current_step = 6;
} elseif (isset($_POST['step6'])) {
    $current_step = 7;
}

error_log("Step: $current_step");

if (empty($installationProfile)) {
    $installationProfile = '';
    if (!empty($_POST['installationProfile'])) {
        $installationProfile = htmlentities($_POST['installationProfile']);
    }
}

$institutionUrlFormResult = '';
$institutionUrlFormResult = $institutionUrlForm;

$stepData = [];

// SQLite, PostgreSQL, SQL Server and Oracle are beta, and only for new installations: anything else is
// MySQL/MariaDB. Only the systems whose PHP extension is loaded can be chosen (the requirements step refuses to
// go on when there is none).
$availableDatabaseTypes = InstallerDatabase::availableTypes();
$dbDriverForm = 'update' === $installType
    ? InstallerDatabase::MYSQL
    : InstallerDatabase::typeAmong($dbDriverForm, $availableDatabaseTypes);
if (InstallerDatabase::MYSQL !== $dbDriverForm && (int) $dbPortForm <= 0) {
    $dbPortForm = InstallerDatabase::defaultPort($dbDriverForm);
}
// A checkbox posts nothing when it is off.
$dbTrustServerCertificate = InstallerDatabase::SQLSERVER === $dbDriverForm
    && \in_array((string) $dbTrustServerCertificateForm, ['1', 'true', 'on'], true);

if (isset($_POST['step2'])) {
    // STEP 3 : LICENSE
    $current_step = 3;
    $stepData = display_license_agreement();
} elseif (isset($_POST['step3'])) {
    $current_step = 4;
    // STEP 4 : DATABASE SETTINGS (MySQL/MariaDB, or the beta SQLite and PostgreSQL)
    $stepData = display_database_settings_form(
        $installType,
        $dbHostForm,
        $dbUsernameForm,
        $dbPassForm,
        $dbNameForm,
        (int) $dbPortForm,
        $dbDriverForm,
        $dbSqlitePathForm,
        $dbTrustServerCertificate
    );
} elseif (isset($_POST['step4'])) {
    $current_step = 5;
    // STEP 5 : CONFIGURATION SETTINGS
    if ('update' === $installType) {
        // Create .env file
        $envFile = api_get_path(SYMFONY_SYS_PATH) . '.env';
        $distFile = api_get_path(SYMFONY_SYS_PATH) . '.env.dist';
        $params = [
            '{{DATABASE_HOST}}' => $dbHostForm,
            '{{DATABASE_PORT}}' => $dbPortForm,
            '{{DATABASE_NAME}}' => $dbNameForm,
            '{{DATABASE_USER}}' => $dbUsernameForm,
            '{{DATABASE_PASSWORD}}' => $dbPassForm,
            '{{APP_INSTALLED}}' => 1,
            '{{APP_ENCRYPT_METHOD}}' => $encryptPassForm,
            '{{APP_SECRET}}' => generateRandomToken(),
            '{{DB_MANAGER_ENABLED}}' => '0',
            '{{SOFTWARE_NAME}}' => 'Chamilo',
            '{{SOFTWARE_URL}}' => $institutionUrlForm,
            '{{DENY_DELETE_USERS}}' => '0',
            '{{HOSTING_TOTAL_SIZE_LIMIT}}' => '0',
            '{{THEME_FALLBACK}}' => 'chamilo',
            '{{PACKAGER}}' => 'chamilo',
            '{{DEFAULT_TEMPLATE}}' => 'default',
            '{{ADMIN_CHAMILO_ANNOUNCEMENTS_DISABLE}}' => '0',
            '{{SCIM_TOKEN}}' => ScimHelper::createToken(),
        ];
        error_log('Update env file');
        updateEnvFile($distFile, $envFile, $params);
        (new Dotenv())->load($envFile);

        $db_name = $dbNameForm;
        connectToDatabase(
            $dbHostForm,
            $dbUsernameForm,
            $dbPassForm,
            $dbNameForm,
            $dbPortForm
        );
        $manager = Database::getManager();

        try {
            $detectedDbServerVersion = $manager->getConnection()->fetchOne('SELECT VERSION()');
            if (is_string($detectedDbServerVersion) && '' !== trim($detectedDbServerVersion)) {
                setEnvDatabaseServerVersion($envFile, trim($detectedDbServerVersion));
            }
        } catch (\Throwable $e) {
            error_log('Could not detect DB server version: ' . $e->getMessage());
        }

        $tmp = get_config_param_from_db('platformLanguage');
        if (!empty($tmp)) {
            $languageForm = $tmp;
        }

        $tmp = get_config_param_from_db('emailAdministrator');
        if (!empty($tmp)) {
            $emailForm = $tmp;
        }

        $tmp = get_config_param_from_db('administratorName');
        if (!empty($tmp)) {
            $adminFirstName = $tmp;
        }

        $tmp = get_config_param_from_db('administratorSurname');
        if (!empty($tmp)) {
            $adminLastName = $tmp;
        }

        $tmp = get_config_param_from_db('administratorTelephone');
        if (!empty($tmp)) {
            $adminPhoneForm = $tmp;
        }

        $tmp = get_config_param_from_db('siteName');
        if (!empty($tmp)) {
            $campusForm = $tmp;
        }

        $tmp = get_config_param_from_db('Institution');
        if (!empty($tmp)) {
            $institutionForm = $tmp;
        }

        $tmp = get_config_param_from_db('InstitutionUrl');
        if (!empty($tmp)) {
            $institutionUrlForm = $tmp;
        }

        // For version 1.9
        $encryptPassForm = get_config_param('password_encryption');
        // Managing the $encryptPassForm
        if ('1' == $encryptPassForm) {
            $encryptPassForm = 'sha1';
        } elseif ('0' == $encryptPassForm) {
            $encryptPassForm = 'none';
        }

        $allowSelfReg = 'approval';
        $tmp = get_config_param_from_db('allow_registration');
        if (!empty($tmp)) {
            $allowSelfReg = $tmp;
        }

        $allowSelfRegProf = false;
        $tmp = get_config_param_from_db('allow_registration_as_teacher');
        if (!empty($tmp)) {
            $allowSelfRegProf = $tmp;
        }
    }

    $stepData = display_configuration_settings_form(
        $installType,
        $urlForm,
        $languageForm,
        $emailForm,
        $adminFirstName,
        $adminLastName,
        $adminPhoneForm,
        $campusForm,
        $institutionForm,
        $institutionUrlForm,
        $encryptPassForm,
        $allowSelfReg,
        $allowSelfRegProf,
        $loginForm,
        $passForm,
        $timezoneForm
    );
} elseif (isset($_POST['step5'])) {
    $current_step = 6;
    //STEP 6 : LAST CHECK BEFORE INSTALL

    if ('new' === $installType) {
        $stepData['loginForm'] = $loginForm;
        $stepData['passForm'] = $passForm;
    }

    $stepData['adminFirstName'] = $adminFirstName;
    $stepData['adminLastName'] = $adminLastName;
    $stepData['emailForm'] = $emailForm;
    $stepData['adminPhoneForm'] = $adminPhoneForm;
    $stepData['mailerFromEmail'] = $mailerFromEmail;
    $stepData['mailerFromName'] = $mailerFromName;
    $stepData['mailerDsn'] = $mailerDsn;

    $allowSelfRegistrationLiteral = match ($allowSelfReg) {
        'true' => get_lang('Yes'),
        'approval' => get_lang('Approval'),
        default => get_lang('No'),
    };

    if ('update' === $installType) {
        $urlForm = get_config_param('root_web');
    }

    $stepData['campusForm'] = $campusForm;
    $stepData['languageForm'] = $languageForm;
    $stepData['timezoneForm'] = $timezoneForm;
    $stepData['allowSelfRegistrationLiteral'] = $allowSelfRegistrationLiteral;
    $stepData['institutionForm'] = $institutionForm;
    $stepData['institutionUrlForm'] = $institutionUrlForm;
    $stepData['encryptPassForm'] = $encryptPassForm;

    if ($isUpdateAvailable) {
        $envFile = api_get_path(SYMFONY_SYS_PATH) . '.env';
        $dotenv = new Dotenv();
        $envFile = api_get_path(SYMFONY_SYS_PATH) . '.env';
        $dotenv->loadEnv($envFile);
        $stepData['dbHostForm'] = $_ENV['DATABASE_HOST'];
        $stepData['dbPortForm'] = $_ENV['DATABASE_PORT'];
        $stepData['dbUsernameForm'] = $_ENV['DATABASE_USER'];
        $stepData['dbPassForm'] = str_repeat('*', api_strlen($_ENV['DATABASE_PASSWORD']));
        $stepData['dbNameForm'] = $_ENV['DATABASE_NAME'];
    } else {
        $stepData['dbHostForm'] = $dbHostForm;
        $stepData['dbPortForm'] = $dbPortForm;
        $stepData['dbUsernameForm'] = $dbUsernameForm;
        $stepData['dbPassForm'] = str_repeat('*', api_strlen($dbPassForm));
        $stepData['dbNameForm'] = $dbNameForm;
        $stepData['dbDriverForm'] = $dbDriverForm;
        $stepData['dbSqlitePathForm'] = $dbSqlitePathForm;
        $stepData['dbTrustServerCertificateForm'] = $dbTrustServerCertificate ? '1' : '';
    }
} elseif (isset($_POST['step6'])) {
    //STEP 6 : INSTALLATION PROCESS
    $current_step = 7;

    if ('update' === $installType) {
        // The migration process for updates has been moved to migrate.php and is now
        // handled via AJAX requests from Vue.js. This section of the code is no longer
        // necessary and has been removed to streamline the update process.

        error_log('Migration process moved to migrate.php');
        error_log('Upgrade 2.0.0 process concluded!  ('.date('Y-m-d H:i:s').')');
    } else {
        error_log('------------------------------');
        $start = date('Y-m-d H:i:s');
        error_log('Chamilo installation starts: (' . $start . ')');

        set_file_folder_permissions();

        // Sanitize database name: only letters, numbers and underscore/hyphen (and dots in an Oracle service name)
        $dbNameForm = InstallerDatabase::sanitizeName($dbDriverForm, (string) $dbNameForm);

        $isSqliteInstall = InstallerDatabase::SQLITE === $dbDriverForm;
        $sqliteAbsolutePath = '';

        if ($isSqliteInstall) {
            // A SQLite database is a file under var/: there is no server to connect to and no
            // database to create, the connection below creates the file.
            $resolvedSqlite = InstallerDatabase::resolveSqlitePath($dbSqlitePathForm, api_get_path(SYMFONY_SYS_PATH));
            $sqliteAbsolutePath = $resolvedSqlite['path'];
            $sqliteErrors = $resolvedSqlite['errors'];
            if ([] === $sqliteErrors) {
                $sqliteErrors = InstallerDatabase::validateSqliteFile($sqliteAbsolutePath);
            }
            if ([] !== $sqliteErrors) {
                error_log('ERROR: SQLite database file refused: '.implode(' ', $sqliteErrors));
                $result = 1;
            }
        } elseif (InstallerDatabase::canCreateDatabase($dbDriverForm)) {
            error_log("Connect to DB server as user {$dbUsernameForm}");

            // Connect to DB server (without selecting a database; PostgreSQL uses its maintenance one)
            connectToDatabase(
                $dbHostForm,
                $dbUsernameForm,
                $dbPassForm,
                null,
                $dbPortForm,
                $dbDriverForm,
                '',
                $dbTrustServerCertificate
            );

            $manager = Database::getManager();
            $schemaManager = $manager->getConnection()->createSchemaManager();

            // Create database if it does not exist (reuse if it exists)
            error_log("Ensure database exists: {$dbNameForm}");

            $dbExists = false;
            try {
                // Some platforms/drivers support listing databases
                $databases = $schemaManager->listDatabases();
                $dbExists = in_array($dbNameForm, $databases, true);
            } catch (\Throwable $e) {
                // If listing is not supported, we'll try to create and ignore "already exists" errors
                error_log('Database listing not supported, falling back to createDatabase() attempt.');
            }

            if (!$dbExists) {
                try {
                    $schemaManager->createDatabase($dbNameForm);
                    error_log("Database created: {$dbNameForm}");
                } catch (\Throwable $e) {
                    // If it already exists or we lack permissions, we will try to continue anyway
                    error_log("Could not create database (may already exist): {$dbNameForm} - " . $e->getMessage());
                }
            } else {
                error_log("Database already exists, it will be reused: {$dbNameForm}");
            }
        }

        // Connect to the target database
        if (empty($result)) {
            error_log($isSqliteInstall
                ? "Connect to SQLite database {$sqliteAbsolutePath}"
                : "Connect to database {$dbNameForm} with user {$dbUsernameForm}");
            try {
                connectToDatabase(
                    $dbHostForm,
                    $dbUsernameForm,
                    $dbPassForm,
                    $dbNameForm,
                    $dbPortForm,
                    $dbDriverForm,
                    $sqliteAbsolutePath,
                    $dbTrustServerCertificate
                );
            } catch (\Throwable $e) {
                error_log('ERROR: Could not connect to target database: ' . $e->getMessage());
                $result = 1;
            }
        }

        if (empty($result)) {
            $manager = Database::getManager();
            $conn = $manager->getConnection();
            $dbSchemaManager = $conn->createSchemaManager();
            $platform = $conn->getDatabasePlatform();

            $detectedDbServerVersion = getInstallerDatabaseServerVersion($conn, $dbDriverForm);

            // If there are tables, drop them (no DROP DATABASE required)
            try {
                $tables = $dbSchemaManager->listTableNames();

                if (count($tables) > 0 && InstallerDatabase::requiresEmptyDatabase($dbDriverForm)) {
                    // SQL Server and Oracle (beta): never drop what a database holds, the installation is for an
                    // empty one (dropping tables one by one cannot get past the foreign keys anyway).
                    error_log('ERROR: the database is not empty ('.count($tables).' tables), it must be empty for this database system.');
                    $result = 1;
                } elseif (count($tables) > 0) {
                    error_log('Existing tables detected. Cleaning database (dropping tables)...');

                    // MySQL / MariaDB: disable FK checks for easier cleanup
                    if ($platform instanceof \Doctrine\DBAL\Platforms\MySQLPlatform) {
                        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=0');
                    }

                    // PostgreSQL: easiest clean is dropping public schema (if permitted)
                    if ($platform instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
                        try {
                            $conn->executeStatement('DROP SCHEMA public CASCADE');
                            $conn->executeStatement('CREATE SCHEMA public');
                            error_log('PostgreSQL public schema recreated.');
                        } catch (\Throwable $e) {
                            // Fallback: try dropping tables one by one (may fail if constraints exist)
                            error_log('Could not recreate public schema, falling back to per-table drop: ' . $e->getMessage());
                            foreach ($tables as $t) {
                                try {
                                    $dbSchemaManager->dropTable($t);
                                } catch (\Throwable $dropError) {
                                    error_log("Could not drop table {$t}: " . $dropError->getMessage());
                                }
                            }
                        }
                    } else {
                        // Default behavior: drop tables one by one
                        foreach ($tables as $t) {
                            try {
                                $dbSchemaManager->dropTable($t);
                            } catch (\Throwable $dropError) {
                                error_log("Could not drop table {$t}: " . $dropError->getMessage());
                            }
                        }
                    }

                    if ($platform instanceof \Doctrine\DBAL\Platforms\MySQLPlatform) {
                        $conn->executeStatement('SET FOREIGN_KEY_CHECKS=1');
                    }

                    error_log('Database cleanup completed.');
                } else {
                    error_log('Database is empty. No cleanup needed.');
                }
            } catch (\Throwable $e) {
                error_log('Database cleanup check failed (continuing): ' . $e->getMessage());
            }
        }

        // PostgreSQL: the identity columns (username, e-mail, codes) are case-insensitive thanks to the citext
        // extension. It is created after the cleanup above, which may have recreated the public schema.
        if (empty($result) && $platform instanceof \Doctrine\DBAL\Platforms\PostgreSQLPlatform) {
            $citextError = InstallerDatabase::createCitextExtension($conn);
            if (null !== $citextError) {
                error_log('ERROR: '.$citextError);
                $result = 1;
            }
        }

        if (empty($result)) {
            // Create .env file
            $envFile = api_get_path(SYMFONY_SYS_PATH) . '.env';
            $distFile = api_get_path(SYMFONY_SYS_PATH) . '.env.dist';

            $params = [
                '{{DATABASE_HOST}}' => $isSqliteInstall ? '' : $dbHostForm,
                '{{DATABASE_PORT}}' => $isSqliteInstall ? '' : $dbPortForm,
                '{{DATABASE_NAME}}' => $isSqliteInstall ? '' : $dbNameForm,
                '{{DATABASE_USER}}' => $isSqliteInstall ? '' : $dbUsernameForm,
                '{{DATABASE_PASSWORD}}' => $isSqliteInstall ? '' : $dbPassForm,
                '{{APP_INSTALLED}}' => 1,
                '{{APP_ENCRYPT_METHOD}}' => $encryptPassForm,
                '{{APP_SECRET}}' => generateRandomToken(),
                '{{DB_MANAGER_ENABLED}}' => '0',
                '{{SOFTWARE_NAME}}' => 'Chamilo',
                '{{SOFTWARE_URL}}' => $institutionUrlForm,
                '{{DENY_DELETE_USERS}}' => '0',
                '{{HOSTING_TOTAL_SIZE_LIMIT}}' => '0',
                '{{THEME_FALLBACK}}' => 'chamilo',
                '{{PACKAGER}}' => 'chamilo',
                '{{DEFAULT_TEMPLATE}}' => 'default',
                '{{ADMIN_CHAMILO_ANNOUNCEMENTS_DISABLE}}' => '0',
                '{{SCIM_TOKEN}}' => ScimHelper::createToken(),
            ];

            updateEnvFile($distFile, $envFile, $params);

            if (is_string($detectedDbServerVersion) && '' !== trim($detectedDbServerVersion)) {
                setEnvDatabaseServerVersion($envFile, trim($detectedDbServerVersion));
            }

            // SQLite and PostgreSQL (beta) are configured by a DATABASE_URL, which Doctrine reads
            // over the DATABASE_* variables kept for MySQL/MariaDB.
            $databaseUrl = InstallerDatabase::buildUrl($dbDriverForm, [
                'host' => $dbHostForm,
                'port' => $dbPortForm,
                'user' => $dbUsernameForm,
                'password' => $dbPassForm,
                'name' => $dbNameForm,
                'path' => $sqliteAbsolutePath,
                'serverVersion' => InstallerDatabase::POSTGRESQL === $dbDriverForm ? (string) $detectedDbServerVersion : '',
                'trustServerCertificate' => $dbTrustServerCertificate,
            ]);
            if (null !== $databaseUrl) {
                setEnvDatabaseUrl($envFile, $databaseUrl);
            }

            (new Dotenv())->load($envFile);

            error_log('Load kernel');
            // Load Symfony Kernel using the environment just written to .env
            // (not hardcoded 'dev'), so a "composer install --no-dev" deployment
            // (no DebugBundle/WebProfilerBundle/etc. installed) can finish installing.
            $installerAppEnv = (string) (
                $_SERVER['APP_ENV']
                ?? $_ENV['APP_ENV']
                ?? getenv('APP_ENV')
                ?? 'dev'
            );
            $kernel = new Kernel($installerAppEnv, true);
            $application = new Application($kernel);

            // Create database schema
            error_log('Create database schema');
            $input = new ArrayInput([]);
            $command = $application->find('doctrine:schema:create');
            $result = $command->run($input, new ConsoleOutput());

            // The schema above is built from the entities, so it is already the final one.
            // Record every migration as executed: without this baseline a later
            // doctrine:migrations:migrate would replay the whole history over a current
            // schema, and the installer gate could not tell a pending upgrade apart from
            // an up-to-date platform.
            if (0 === $result) {
                error_log('Seed migration metadata');

                // sync-metadata-storage creates the `version` table, which the next
                // command needs; it errors out on its own otherwise.
                foreach (['doctrine:migrations:sync-metadata-storage', 'doctrine:migrations:version'] as $baselineName) {
                    $baselineInput = new ArrayInput(
                        'doctrine:migrations:version' === $baselineName
                            ? ['--add' => true, '--all' => true]
                            : []
                    );
                    $baselineInput->setInteractive(false);
                    $baselineResult = $application->find($baselineName)->run($baselineInput, new ConsoleOutput());

                    if (0 !== $baselineResult) {
                        error_log('Installer: could not seed the migration metadata ('.$baselineName.').');

                        break;
                    }
                }
            }

            // Load fixtures (no errors)
            if (0 === $result) {
                $input = new ArrayInput([]);
                $input->setInteractive(false);
                $command = $application->find('doctrine:fixtures:load');
                // Set the selected installation language on the Symfony translator
                // so that fixtures (e.g. TicketFixtures, SysAnnouncementFixtures) store
                // translated strings in the correct locale instead of the default en_US.
                $kernel->getContainer()->get('translator')->setLocale($languageForm);
                $result = $command->run($input, new ConsoleOutput());

                error_log('Delete PHP Session');
                session_unset();
                $_SESSION = [];
                session_destroy();

                error_log('Boot kernel');

                // Boot kernel and get the doctrine from Symfony container
                $kernel->boot();
                $containerDatabase = $kernel->getContainer();
                $sysPath = api_get_path(SYMFONY_SYS_PATH);

                finishInstallationWithContainer(
                    $containerDatabase,
                    $sysPath,
                    $encryptPassForm,
                    $passForm,
                    $adminLastName,
                    $adminFirstName,
                    $loginForm,
                    $emailForm,
                    $adminPhoneForm,
                    $languageForm,
                    $institutionForm,
                    $institutionUrlForm,
                    $campusForm,
                    $allowSelfReg,
                    $allowSelfRegProf,
                    $installationProfile,
                    $mailerDsn,
                    $mailerFromEmail,
                    $mailerFromName,
                    $kernel,
                    (string) $urlForm,
                    $timezoneForm
                );

                // Upload the themes bundled in var/themes to the configured themes
                // filesystem. Does nothing when no remote storage is configured, and never
                // aborts the installation: a storage misconfiguration only costs the theme
                // files, which can be uploaded later with the same command.
                error_log('Upload themes to the configured storage');

                try {
                    $input = new ArrayInput([]);
                    $input->setInteractive(false);
                    $command = $application->find('chamilo:remote-storage:upload-themes');
                    $command->run($input, new ConsoleOutput());
                } catch (Throwable $e) {
                    error_log('Could not upload the themes: '.$e->getMessage());
                }

                error_log('Finish installation');
            } else {
                error_log('ERROR during installation.');
            }
        }
    }
} elseif (isset($_POST['step1']) || $badUpdatePath || $upgradeNotAuthorised) {
    //STEP 1 : REQUIREMENTS
    //make sure that proposed path is set, shouldn't be necessary but...
    if (empty($proposedUpdatePath)) {
        $proposedUpdatePath = $_POST['updatePath'];
    }

    $stepData = display_requirements(
        $installType,
        $badUpdatePath,
        $proposedUpdatePath,
        $upgradeFromVersion
    );
} else {
    // This is the start screen.
    if (!empty($_GET['profile'])) {
        $installationProfile = $_GET['profile'];
    }

    $stepData['installationProfile'] = $installationProfile;
}

if ($isUpdateAvailable) {
    $installType = 'update';
}
$installerData = [
    'poweredBy' => 'Powered by <a href="https://chamilo.org" target="_blank">Chamilo</a> &copy; '.date('Y'),

    'phpRequiredVersion' => REQUIRED_PHP_VERSION,

    'installType' => $installType,

    'badUpdatePath' => $badUpdatePath,

    'upgradeNotAuthorised' => $upgradeNotAuthorised,

    'upgradeFlagFile' => InstallerGate::UPGRADE_FLAG_FILE,

    'upgradeFromVersion' => $upgradeFromVersion,

    'langIso' => $installationLanguage,

    'formAction' => api_get_self().'?'.http_build_query([
            'running' => 1,
            'installType' => $installType,
            'updateFromConfigFile' => $updateFromConfigFile,
        ]),

    'updatePath' => $proposedUpdatePath,
    'urlAppendPath' => $urlAppendPath,
    'pathForm' => $pathForm,
    'urlForm' => $urlForm,
    'dbHostForm' => $dbHostForm,
    'dbPortForm' => $dbPortForm,
    'dbUsernameForm' => $dbUsernameForm,
    'dbPassForm' => $dbPassForm,
    'dbNameForm' => $dbNameForm,
    'dbDriverForm' => $dbDriverForm,
    'dbSqlitePathForm' => $dbSqlitePathForm,
    'dbTrustServerCertificateForm' => $dbTrustServerCertificate ? '1' : '',
    'availableDatabaseTypes' => $availableDatabaseTypes,
    'allowSelfReg' => $allowSelfReg,
    'allowSelfRegProf' => $allowSelfRegProf,
    'emailForm' => $emailForm,
    'adminLastName' => $adminLastName,
    'adminFirstName' => $adminFirstName,
    'adminPhoneForm' => $adminPhoneForm,
    'loginForm' => $loginForm,
    'passForm' => $passForm,
    'languageForm' => $languageForm,
    'campusForm' => $campusForm,
    'timezoneForm' => $timezoneForm,
    'educationForm' => $educationForm,
    'institutionForm' => $institutionForm,
    'institutionUrlForm' => $institutionUrlFormResult,
    'checkEmailByHashSent' => $checkEmailByHashSent,
    'showEmailNotCheckedToStudent' => $showEmailNotCheckedToStudent,
    'userMailCanBeEmpty' => $userMailCanBeEmpty,
    'encryptPassForm' => $encryptPassForm,
    'session_lifetime' => $session_lifetime,
    'old_version' => $my_old_version,
    'new_version' => $new_version,
    'installationProfile' => $installationProfile,
    'currentStep' => $current_step,
    'isUpdateAvailable' => $isUpdateAvailable,
    'checkMigrationStatus' => $checkMigrationStatus,
    'logUrl' => '/main/install/get_migration_status.php',
    'stepData' => $stepData,
];

function getEncoreAssetFromManifest(string $assetName): ?string
{
    $manifestFilePath = __DIR__.'/../../../public/build/manifest.json';

    if (!file_exists($manifestFilePath)) {
        return null;
    }


    $manifestPlain = file_get_contents($manifestFilePath);
    $manifestJson = json_decode($manifestPlain, true);

    if (isset($manifestJson[$assetName])) {
        return $manifestJson[$assetName];
    }

    return null;
}
?>
<!DOCTYPE html>
<?php
$escapedInstallationLanguage = htmlspecialchars($installationLanguage, ENT_QUOTES, 'UTF-8');
$installationTextDirection = in_array($installationLanguage, LanguageHelper::getRtlIsocodes(), true) ? 'rtl' : 'ltr';
?>
<html lang="<?php echo $escapedInstallationLanguage ?>" dir="<?php echo $installationTextDirection ?>" data-lang="<?php echo $escapedInstallationLanguage ?>" class="no-js h-100">
<head>
    <title>
        &mdash; <?php echo $translator->trans('Chamilo installation').' &mdash; '.$translator->trans('Version').' '.$new_version; ?>
    </title>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
    <style>
        :root {
            --color-primary-base: 46 117 163;
            --color-primary-gradient: 36 77 103;
            --color-primary-button-text: 46 117 163;
            --color-primary-button-alternative-text: 255 255 255;

            --color-secondary-base: 243 126 47;
            --color-secondary-gradient: 224 100 16;
            --color-secondary-button-text: 255 255 255;

            --color-tertiary-base: 51 51 51;
            --color-tertiary-gradient: 0 0 0;
            --color-tertiary-button-text: 255 255 255;

            --color-success-base: 119 170 12;
            --color-success-gradient: 83 127 0;
            --color-success-button-text: 255 255 255;

            --color-info-base: 13 123 253;
            --color-info-gradient: 0 84 211;
            --color-info-button-text: 255 255 255;

            --color-warning-base: 245 206 1;
            --color-warning-gradient: 186 152 0;
            --color-warning-button-text: 0 0 0;

            --color-danger-base: 223 59 59;
            --color-danger-gradient: 180 0 21;
            --color-danger-button-text: 255 255 255;

            --color-form-base: 46 117 163;
        }
    </style>
    <link rel="stylesheet" href="<?php echo getEncoreAssetFromManifest('public/build/app.css'); ?>">
    <link rel="stylesheet" href="<?php echo getEncoreAssetFromManifest('public/build/vue.css'); ?>">
</head>
<body class="flex min-h-screen p-2 md:px-16 md:py-8 xl:px-32 xl:py-16 bg-gradient-to-br from-primary to-primary-gradient">
<div id="app" class="m-auto"></div>
<script>
  var installerData = <?php echo json_encode($installerData, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
</script>
<script type="text/javascript" src="<?php echo getEncoreAssetFromManifest('public/build/runtime.js'); ?>"></script>
<script type="text/javascript" src="<?php echo getEncoreAssetFromManifest('public/build/vue_installer.js'); ?>"></script>
</body>
</html>
