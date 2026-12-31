<?php

/* For licensing terms, see /license.txt */

use Chamilo\CoreBundle\DataFixtures\LanguageFixtures;
use Chamilo\CoreBundle\Entity\AccessUrl;
use Chamilo\CoreBundle\Entity\User;
use Chamilo\CoreBundle\Entity\UserAuthSource;
use Chamilo\CoreBundle\Framework\Container;
use Chamilo\CoreBundle\Installer\InstallerDatabase;
use Chamilo\CoreBundle\Installer\InstallerGate;
use Chamilo\CoreBundle\Installer\InstallerState;
use Chamilo\CoreBundle\Migrations\MigrationIssueReporter;
use Chamilo\CoreBundle\Repository\Node\AccessUrlRepository;
use Chamilo\CoreBundle\Tool\ToolChain;
use Doctrine\DBAL\Connection;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\PhpFile;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Version\Direction;
use Doctrine\Migrations\Version\ExecutionResult;
use Doctrine\Migrations\Version\Version;
use Doctrine\ORM\EntityManager;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\DependencyInjection\Container as SymfonyContainer;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\HttpFoundation\Request;

/*
 * Chamilo LMS
 * This file contains functions used by the install and upgrade scripts.
 *
 * Ideas for future additions:
 * - a function get_old_version_settings to retrieve the config file settings
 *   of older versions before upgrading.
 */
define('SYSTEM_CONFIG_FILENAME', 'configuration.dist.php');

/**
 * This function detects whether the system has been already installed.
 * It should be used for prevention from second running the installation
 * script and as a result - destroying a production system.
 *
 * @return bool The detected result;
 *
 * @author Ivan Tcholakov, 2010;
 */
function isAlreadyInstalledSystem()
{
    global $new_version, $_configuration;

    if (empty($new_version)) {
        return true; // Must be initialized.
    }

    $current_config_file = api_get_path(CONFIGURATION_PATH).'configuration.php';
    if (!file_exists($current_config_file)) {
        return false; // Configuration file does not exist, install the system.
    }
    require $current_config_file;

    $current_version = null;
    if (isset($_configuration['system_version'])) {
        $current_version = trim($_configuration['system_version']);
    }

    // If the current version is old, upgrading is assumed, the installer goes ahead.
    return empty($current_version) ? false : version_compare($current_version, $new_version, '>=');
}

/**
 * This function checks if a php extension exists or not and returns an HTML status string.
 *
 * @param string $extensionName Name of the PHP extension to be checked
 * @param string $returnSuccess Text to show when extension is available (defaults to 'Yes')
 * @param string $returnFailure Text to show when extension is available (defaults to 'No')
 * @param bool   $optional      Whether this extension is optional (then show unavailable text in orange rather than
 *                              red)
 * @param string $enabledTerm   If this string is not null, then use to check if the corresponding parameter is = 1.
 *                              If not, mention it's present but not enabled. For example, for opcache, this should be
 *                              'opcache.enable'
 *
 * @return array
 *
 * @author  Christophe Gesch??
 * @author  Patrick Cool <patrick.cool@UGent.be>, Ghent University
 * @author  Yannick Warnier <yannick.warnier@dokeos.com>
 */
function checkExtension(
    string $extensionName,
    string $returnSuccess = 'Yes',
    string $returnFailure = 'No',
    bool $optional = false,
    string $enabledTerm = ''
): array {
    if (extension_loaded($extensionName)) {
        if (!empty($enabledTerm)) {
            $isEnabled = ini_get($enabledTerm);
            if ('1' == $isEnabled) {
                return [
                    'severity' => 'success',
                    'message' => $returnSuccess,
                ];
            } else {
                if ($optional) {
                    return [
                        'severity' => 'warning',
                        'message' => get_lang('Extension installed but not enabled'),
                    ];
                }

                return [
                    'severity' => 'danger',
                    'message' => get_lang('Extension installed but not enabled'),
                ];
            }
        }

        return [
            'severity' => 'success',
            'message' => $returnSuccess,
        ];
    } else {
        if ($optional) {
            return [
                'severity' => 'warning',
                'message' => $returnFailure,
            ];
        }

        return [
            'severity' => 'danger',
            'message' => $returnFailure,
        ];
    }
}

/**
 * GD can be compiled without some image formats or FreeType. The result is a warning: Chamilo can be installed without
 * them, but not display these images or the captcha.
 *
 * @param string $functionName A function GD only has when compiled with the feature
 */
function checkGdFeature(string $functionName): array
{
    if (function_exists($functionName)) {
        return [
            'severity' => 'success',
            'message' => get_lang('Yes'),
        ];
    }

    return [
        'severity' => 'warning',
        'message' => get_lang('No'),
    ];
}

/**
 * This function checks whether a php setting matches the recommended value.
 *
 * @param string $phpSetting       A PHP setting to check
 * @param string $recommendedValue A recommended value to show on screen
 *
 * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
 */
function checkPhpSetting(
    string $phpSetting,
    string $recommendedValue
): array {
    $currentPhpValue = getPhpSetting($phpSetting);

    return $currentPhpValue == $recommendedValue
        ? ['severity' => 'success', 'value' => $currentPhpValue]
        : ['severity' => 'danger', 'value' => $currentPhpValue];
}

/**
 * This function return the value of a php.ini setting if not "" or if exists,
 * otherwise return false.
 *
 * @param string $phpSetting The name of a PHP setting
 *
 * @return mixed The value of the setting, or false if not found
 */
function checkPhpSettingExists($phpSetting)
{
    if ('' != ini_get($phpSetting)) {
        return ini_get($phpSetting);
    }

    return false;
}

/**
 * Returns a textual value ('ON' or 'OFF') based on a requester 2-state ini- configuration setting.
 *
 * @param string $val a php ini value
 *
 * @return bool ON or OFF
 *
 * @author Joomla <http://www.joomla.org>
 */
function getPhpSetting($val)
{
    $value = ini_get($val);
    switch ($val) {
        case 'display_errors':
            global $originalDisplayErrors;
            $value = $originalDisplayErrors;
            break;
    }

    return '1' == $value ? 'ON' : 'OFF';
}

/**
 * This function returns a string "true" or "false" according to the passed parameter.
 *
 * @param int $var The variable to present as text
 *
 * @return string the string "true" or "false"
 *
 * @author Christophe Gesch??
 */
function trueFalse($var)
{
    return $var ? 'true' : 'false';
}

/**
 * This function checks if the given folder is writable.
 *
 * @param string $folder     Full path to a folder
 * @param bool   $suggestion Whether to show a suggestion or not
 *
 * @return string
 */
function check_writable($folder, $suggestion = false)
{
    if (is_writable($folder)) {
        return Display::label(get_lang('Writable'), 'success');
    } else {
        return Display::label(get_lang('Not writable'), 'important');
    }
}

/**
 * This function checks if the given folder is readable.
 *
 * @param string $folder     Full path to a folder
 * @param bool   $suggestion Whether to show a suggestion or not
 *
 * @return string
 */
function checkReadable($folder, $suggestion = false)
{
    if (is_readable($folder)) {
        return Display::label(get_lang('Readable'), 'success');
    } else {
        if ($suggestion) {
            return Display::label(get_lang('Not readable'), 'info');
        } else {
            return Display::label(get_lang('Not readable'), 'important');
        }
    }
}

/**
 * We assume this function is called from install scripts that reside inside the install folder.
 */
function set_file_folder_permissions()
{
    @chmod('.', 0755); //set permissions on install dir
    @chmod('..', 0755); //set permissions on parent dir of install dir
}

/**
 * This function returns the value of a parameter from the configuration file.
 *
 * WARNING - this function relies heavily on global variables $updateFromConfigFile
 * and $configFile, and also changes these globals. This can be rewritten.
 *
 * @param string $param      the parameter of which the value is returned
 * @param string $updatePath If we want to give the path rather than take it from POST
 *
 * @return string the value of the parameter
 *
 * @author Olivier Brouckaert
 * @author Reworked by Ivan Tcholakov, 2010
 */
function get_config_param($param, $updatePath = '')
{
    global $updateFromConfigFile;

    if (empty($updatePath) && !empty($_POST['updatePath'])) {
        $updatePath = $_POST['updatePath'];
    }

    if (empty($updatePath)) {
        $updatePath = api_get_path(SYMFONY_SYS_PATH);
    }

    $resolvedUpdatePath = realpath($updatePath);
    if (false === $resolvedUpdatePath) {
        return null;
    }

    $updatePath = api_add_trailing_slash(str_replace('\\', '/', $resolvedUpdatePath));

    if (empty($updateFromConfigFile)) {
        // Chamilo 1.11.x keeps its connection/configuration values here.
        if (file_exists($updatePath.'app/config/configuration.php')) {
            $updateFromConfigFile = 'app/config/configuration.php';
        } elseif (file_exists($updatePath.'.env')) {
            // Chamilo 2.x no longer has app/config/configuration.php. During a
            // 2.x -> 3.x web update, recover the equivalent values from .env.
            try {
                $contents = file_get_contents($updatePath.'.env');
                if (false === $contents) {
                    return null;
                }

                $env = (new Dotenv())->parse($contents, $updatePath.'.env');
                $envMap = [
                    'db_host' => 'DATABASE_HOST',
                    'db_port' => 'DATABASE_PORT',
                    'db_user' => 'DATABASE_USER',
                    'db_password' => 'DATABASE_PASSWORD',
                    'main_database' => 'DATABASE_NAME',
                    'password_encryption' => 'APP_ENCRYPT_METHOD',
                ];

                if (isset($envMap[$param])) {
                    return $env[$envMap[$param]] ?? null;
                }

                if ('root_sys' === $param) {
                    return $updatePath;
                }

                if ('root_web' === $param) {
                    return api_get_path(WEB_PATH);
                }

                if ('system_version' === $param) {
                    // The source version comes from the package metadata of the tree being
                    // upgraded. It used to be read from chamilo_database_version first, but
                    // that setting held values the regular expressions below never matched
                    // (a 1.11.x database reports "1.11.0.6", not "1.11.28").
                    $versionFiles = [
                        $updatePath.'version.php',
                        $updatePath.'public/main/install/version.php',
                    ];

                    foreach ($versionFiles as $versionFile) {
                        if (!is_file($versionFile)) {
                            continue;
                        }

                        $versionInfo = require $versionFile;
                        if (is_array($versionInfo) && !empty($versionInfo['new_version'])) {
                            return (string) $versionInfo['new_version'];
                        }
                    }
                }

                return null;
            } catch (\Throwable $e) {
                error_log('Could not read modern Chamilo configuration from .env: '.$e->getMessage());

                return null;
            }
        } else {
            return null;
        }
    }

    // $updateFromConfigFile can arrive from the request (GET). Canonicalise the
    // full path with realpath() so any ../ is collapsed, then require it only
    // when it stays inside $updatePath and is the expected legacy config file.
    // This blocks path traversal that would otherwise require an arbitrary file
    // (e.g. the PHP error log for code execution, or .env for disclosure).
    $configFilePath = realpath($updatePath.$updateFromConfigFile);
    if (false !== $configFilePath) {
        $configFilePath = str_replace('\\', '/', $configFilePath);

        if (!is_dir($configFilePath)
            && 'configuration.php' === basename($configFilePath)
            && str_starts_with($configFilePath, $updatePath)
        ) {
            require $configFilePath;

            if (isset($_configuration) && array_key_exists($param, $_configuration)) {
                return $_configuration[$param];
            }

            return null;
        }
    }

    error_log('Config array could not be found in get_config_param()', 0);

    return null;
}

/**
 * Gets a configuration parameter from the database. Returns returns null on failure.
 *
 * @param string $param Name of param we want
 *
 * @return mixed The parameter value or null if not found
 */
function get_config_param_from_db($param = '')
{
    $connection = Database::getConnection();
    $schemaManager = $connection->createSchemaManager();

    if ($schemaManager->tablesExist('settings_current')) {
        $table = 'settings_current';
    } elseif ($schemaManager->tablesExist('settings')) {
        $table = 'settings';
    } else {
        return null;
    }

    $value = $connection->createQueryBuilder()
        ->select('selected_value')
        ->from($table)
        ->where('variable = :variable')
        ->setMaxResults(1)
        ->setParameter('variable', (string) $param)
        ->executeQuery()
        ->fetchOne();

    return false === $value ? null : $value;
}

/**
 * Connect to the database and returns the entity manager.
 *
 * @param string $host
 * @param string $username
 * @param string $password
 * @param string $databaseName
 * @param int $port
 *
 * @throws \Doctrine\DBAL\Exception
 * @throws \Doctrine\ORM\ORMException
 *
 * @return void
 */
function connectToDatabase(
    $host,
    $username,
    $password,
    $databaseName,
    $port = 3306,
    string $databaseType = InstallerDatabase::MYSQL,
    string $sqlitePath = '',
    bool $trustServerCertificate = false
): void
{
    $databaseType = InstallerDatabase::normalizeType($databaseType);

    if (InstallerDatabase::SQLITE === $databaseType) {
        // A SQLite database is a file: there is no server, user or database name.
        Database::connect(
            [
                'driver' => 'pdo_sqlite',
                'path' => $sqlitePath,
            ]
        );

        return;
    }

    if (InstallerDatabase::POSTGRESQL === $databaseType) {
        Database::connect(
            [
                'driver' => 'pdo_pgsql',
                'host' => $host,
                'port' => $port,
                'user' => $username,
                'password' => $password,
                // PostgreSQL always connects to a database: "postgres" is the maintenance one,
                // used to list and create the others.
                'dbname' => $databaseName ?? 'postgres',
            ]
        );

        return;
    }

    if (InstallerDatabase::SQLSERVER === $databaseType) {
        Database::connect(
            [
                'driver' => 'pdo_sqlsrv',
                'host' => $host,
                'port' => $port,
                'user' => $username,
                'password' => $password,
                // Without a database name SQL Server connects to "master", used to list and create the others.
                'dbname' => $databaseName,
                // A string key is a connection string option for pdo_sqlsrv (see SqlServerMiddleware).
                'driverOptions' => $trustServerCertificate ? ['TrustServerCertificate' => 'yes'] : [],
            ]
        );

        return;
    }

    if (InstallerDatabase::ORACLE === $databaseType) {
        // There is no server-level connection on Oracle: the name is the service, the user owns the schema.
        Database::connect(
            [
                'driver' => 'oci8',
                'host' => $host,
                'port' => $port,
                'user' => $username,
                'password' => $password,
                'dbname' => $databaseName,
                'service' => true,
                'charset' => 'AL32UTF8',
            ]
        );

        return;
    }

    Database::connect(
        [
            'driver' => 'pdo_mysql',
            'host' => $host,
            'port' => $port,
            'user' => $username,
            'password' => $password,
            'dbname' => $databaseName,
        ]
    );
}

/**
 * The version of the database server the connection talks to, in the form DATABASE_SERVER_VERSION
 * (MySQL/MariaDB, SQLite) or the serverVersion of DATABASE_URL (PostgreSQL, major only) expects.
 * Null when it cannot be read: Doctrine then falls back to its default.
 */
function getInstallerDatabaseServerVersion(Connection $connection, string $databaseType): ?string
{
    try {
        $version = $connection->fetchOne(InstallerDatabase::versionQuery($databaseType));
    } catch (\Throwable $e) {
        error_log('Could not detect DB server version: '.$e->getMessage());

        return null;
    }

    if (!is_string($version) || '' === trim($version)) {
        return null;
    }

    if (InstallerDatabase::POSTGRESQL === InstallerDatabase::normalizeType($databaseType)) {
        $version = InstallerDatabase::majorVersion($version);

        return '' === $version ? null : $version;
    }

    // The SQL Server and Oracle drivers do not pick their platform by version (the middlewares give it), and
    // DATABASE_SERVER_VERSION is the MySQL/MariaDB setting.
    if (\in_array(InstallerDatabase::normalizeType($databaseType), [InstallerDatabase::SQLSERVER, InstallerDatabase::ORACLE], true)) {
        return null;
    }

    return trim($version);
}

/**
 * This function prints class=active_step $current_step=$param.
 *
 * @param int $param A step in the installer process
 *
 * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
 */
function step_active($param)
{
    global $current_step;
    if ($param == $current_step) {
        echo 'install-steps__step--active';
    }
}

/**
 * This function displays the Step X of Y -.
 *
 * @return string String that says 'Step X of Y' with the right values
 */
function display_step_sequence()
{
    global $current_step;

    return get_lang('Step'.$current_step).' &ndash; ';
}

/**
 * Displays a drop down box for selection the preferred language.
 */
function display_language_selection_box($name = 'language_list', $default_language = 'en_US')
{
    // Displaying the box.
    return Display::select(
        'language_list',
        array_column(LanguageFixtures::getLanguages(), 'english_name', 'isocode'),
        $default_language,
        [],
        false
    );
}

/**
 * This function displays the requirements for installing Chamilo.
 *
 * @param string $updatePath         The updatePath given (if given)
 * @param array  $upgradeFromVersion The different subversions from version 1.9
 *
 * @author unknow
 * @author Patrick Cool <patrick.cool@UGent.be>, Ghent University
 */
function display_requirements(
    string $installType,
    bool $badUpdatePath,
    string $updatePath = '',
    array $upgradeFromVersion = []
): array {
    global $_setting, $originalMemoryLimit;

    $dir = api_get_path(SYS_ARCHIVE_PATH).'temp/';
    $fileToCreate = 'test';

    $perms_dir = [0777, 0755, 0775, 0770, 0750, 0700];
    $perms_fil = [0666, 0644, 0664, 0660, 0640, 0600];
    $course_test_was_created = false;
    $dir_perm_verified = 0777;

    foreach ($perms_dir as $perm) {
        $r = @mkdir($dir, $perm, true);
        if (true === $r) {
            $dir_perm_verified = $perm;
            $course_test_was_created = true;
            break;
        }
    }

    $fil_perm_verified = 0666;
    $file_course_test_was_created = false;
    if (is_dir($dir)) {
        foreach ($perms_fil as $perm) {
            if ($file_course_test_was_created) {
                break;
            }
            $r = @touch($dir.'/'.$fileToCreate, $perm);
            if (true === $r) {
                $fil_perm_verified = $perm;
                $file_course_test_was_created = true;
            }
        }
    }

    @unlink($dir.'/'.$fileToCreate);
    @rmdir($dir);

    //  SERVER REQUIREMENTS
    $timezone = checkPhpSettingExists('date.timezone');

    $phpVersion = phpversion();
    $isVersionPassed = version_compare($phpVersion, REQUIRED_PHP_VERSION, '>=');

    $extensions = [];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Session'),
        'url' => 'https://php.net/manual/en/book.session.php',
        'status' => checkExtension(
            'session',
            get_lang('Yes'),
            sprintf(get_lang('%s extension not available'), 'Sessions')
        ),
    ];
    // The database drivers have their own group: any one of them is enough, and the database step only offers
    // the systems whose driver is loaded. MySQL/MariaDB is the supported one, the others are beta.
    $databaseExtensions = [];
    foreach ([
        InstallerDatabase::MYSQL => ['MySQL / MariaDB', 'https://php.net/manual/en/ref.pdo-mysql.php'],
        InstallerDatabase::POSTGRESQL => ['PostgreSQL (beta)', 'https://php.net/manual/en/ref.pdo-pgsql.php'],
        InstallerDatabase::SQLSERVER => ['SQL Server (beta)', 'https://php.net/manual/en/ref.pdo-sqlsrv.php'],
        InstallerDatabase::ORACLE => ['Oracle (beta)', 'https://php.net/manual/en/book.oci8.php'],
        InstallerDatabase::SQLITE => ['SQLite (beta)', 'https://php.net/manual/en/ref.pdo-sqlite.php'],
    ] as $databaseType => [$databaseTitle, $databaseUrl]) {
        $databaseExtensions[] = [
            'type' => $databaseType,
            'title' => sprintf(get_lang('%s support'), $databaseTitle),
            'extension' => InstallerDatabase::requiredExtension($databaseType),
            'url' => $databaseUrl,
            // Never "danger" for a single system: it is the absence of all of them that blocks the installation.
            'status' => checkExtension(
                InstallerDatabase::requiredExtension($databaseType),
                get_lang('Yes'),
                get_lang('Not available'),
                true
            ),
        ];
    }
    $databaseSystemsAvailable = InstallerDatabase::availableTypes();

    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Zip'),
        'url' => 'https://php.net/manual/en/book.zip.php',
        'status' => checkExtension(
            'zip',
            get_lang('Yes'),
            sprintf(get_lang('%s extension not available'), 'Zip')
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Zlib'),
        'url' => 'https://php.net/manual/en/book.zlib.php',
        'status' => checkExtension(
            'zlib',
            get_lang('Yes'),
            sprintf(get_lang('%s extension not available'), 'Zlib')
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Perl-compatible regular expressions'),
        'url' => 'https://php.net/manual/en/book.pcre.php',
        'status' => checkExtension(
            'pcre',
            get_lang('Yes'),
            sprintf(get_lang('%s extension not available'), 'PCRE')
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'XML'),
        'url' => 'https://php.net/manual/en/book.xml.php',
        'status' => checkExtension(
            'xml',
            get_lang('Yes'),
            get_lang('No')
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Internationalisation'),
        'url' => 'https://php.net/manual/en/book.intl.php',
        'status' => checkExtension(
            'intl',
            get_lang('Yes'),
            get_lang('No')
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'JSON'),
        'url' => 'https://php.net/manual/en/book.json.php',
        'status' => checkExtension(
            'json',
            get_lang('Yes'),
            get_lang('No')
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'GD'),
        'url' => 'https://php.net/manual/en/book.image.php',
        'status' => checkExtension(
            'gd',
            get_lang('Yes'),
            sprintf(get_lang('%s extension not available'), 'GD')
        ),
    ];
    if (extension_loaded('gd')) {
        $gdFeatures = [
            'JPEG' => 'imagecreatefromjpeg',
            'WebP' => 'imagecreatefromwebp',
            'FreeType' => 'imagettftext',
        ];
        foreach ($gdFeatures as $feature => $functionName) {
            $extensions[] = [
                'title' => sprintf(get_lang('%s support'), "GD: $feature"),
                'url' => 'https://php.net/manual/en/image.installation.php',
                'status' => checkGdFeature($functionName),
            ];
        }
    }
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'cURL'),
        'url' => 'https://php.net/manual/en/book.curl.php',
        'status' => checkExtension(
            'curl',
            get_lang('Yes'),
            get_lang('No')
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Multibyte string'),
        'url' => 'https://php.net/manual/en/book.mbstring.php',
        'status' => checkExtension(
            'mbstring',
            get_lang('Yes'),
            sprintf(get_lang('%s extension not available'), 'MBString'),
            true
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Exif'),
        'url' => 'https://php.net/manual/en/book.exif.php',
        'status' => checkExtension(
            'exif',
            get_lang('Yes'),
            sprintf(get_lang('%s extension not available'), 'Exif'),
            true
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Zend OpCache'),
        'url' => 'https://php.net/opcache',
        'status' => checkExtension(
            'Zend OPcache',
            get_lang('Yes'),
            get_lang('No'),
            true,
            'opcache.enable'
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'APCu'),
        'url' => 'https://php.net/apcu',
        'status' => checkExtension(
            'apcu',
            get_lang('Yes'),
            get_lang('No'),
            true,
            'apc.enabled'
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Iconv'),
        'url' => 'https://php.net/manual/en/book.iconv.php',
        'status' => checkExtension(
            'iconv',
            get_lang('Yes'),
            get_lang('No'),
            true
        ),
    ];
    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'LDAP'),
        'url' => 'https://php.net/manual/en/book.ldap.php',
        'status' => checkExtension(
            'ldap',
            get_lang('Yes'),
            sprintf(get_lang('%s extension not available'), 'LDAP'),
            true
        ),
    ];

    $extensions[] = [
        'title' => sprintf(get_lang('%s support'), 'Xapian'),
        'url' => 'https://xapian.org/',
        'status' => checkExtension(
            'xapian',
            get_lang('Yes'),
            get_lang('No'),
            true
        ),
    ];

    // RECOMMENDED SETTINGS
    // Note: these are the settings for Joomla, does this also apply for Chamilo?
    // Note: also add upload_max_filesize here so that large uploads are possible
    $phpIni = [];
    $phpIni[] = [
        'title' => 'Display Errors',
        'url' => 'https://php.net/manual/ref.errorfunc.php#ini.display-errors',
        'recommended' => 'OFF',
        'current' => checkPhpSetting('display_errors', 'OFF'),
    ];
    $phpIni[] = [
        'title' => 'File Uploads',
        'url' => 'https://php.net/manual/ini.core.php#ini.file-uploads',
        'recommended' => 'ON',
        'current' => checkPhpSetting('file_uploads', 'ON'),
    ];
    $phpIni[] = [
        'title' => 'Session auto start',
        'url' => 'https://php.net/manual/ref.session.php#ini.session.auto-start',
        'recommended' => 'OFF',
        'current' => checkPhpSetting('session.auto_start', 'OFF'),
    ];
    $phpIni[] = [
        'title' => 'Short Open Tag',
        'url' => 'https://php.net/manual/ini.core.php#ini.short-open-tag',
        'recommended' => 'OFF',
        'current' => checkPhpSetting('short_open_tag', 'OFF'),
    ];
    $phpIni[] = [
        'title' => 'Cookie HTTP Only',
        'url' => 'https://www.php.net/manual/en/session.configuration.php#ini.session.cookie-httponly',
        'recommended' => 'ON',
        'current' => checkPhpSetting('session.cookie_httponly', 'ON'),
    ];
    $phpIni[] = [
        'title' => 'Maximum upload file size',
        'url' => 'https://php.net/manual/ini.core.php#ini.upload-max-filesize',
        'recommended' => '>= '.REQUIRED_MIN_UPLOAD_MAX_FILESIZE.'M',
        'current' => compare_setting_values(ini_get('upload_max_filesize'), REQUIRED_MIN_UPLOAD_MAX_FILESIZE),
    ];
    $phpIni[] = [
        'title' => 'Maximum post size',
        'url' => 'https://php.net/manual/ini.core.php#ini.post-max-size',
        'recommended' => '>= '.REQUIRED_MIN_POST_MAX_SIZE.'M',
        'current' => compare_setting_values(ini_get('post_max_size'), REQUIRED_MIN_POST_MAX_SIZE),
    ];
    $phpIni[] = [
        'title' => 'Memory Limit',
        'url' => 'https://www.php.net/manual/en/ini.core.php#ini.memory-limit',
        'recommended' => '>= '.REQUIRED_MIN_MEMORY_LIMIT.'M',
        'current' => compare_setting_values($originalMemoryLimit, REQUIRED_MIN_MEMORY_LIMIT),
    ];

    // DIRECTORY AND FILE PERMISSIONS
    $_SESSION['permissions_for_new_directories'] = $_setting['permissions_for_new_directories'] = $dir_perm_verified;
    $_SESSION['permissions_for_new_files'] = $_setting['permissions_for_new_files'] = $fil_perm_verified;

    $dirPerm = '0'.decoct($dir_perm_verified);
    $filePerm = '0'.decoct($fil_perm_verified);

    $pathPermissions = [];

    if (file_exists(api_get_path(SYS_CODE_PATH).'inc/conf/configuration.php')) {
        $pathPermissions[] = [
            'requirement' => api_get_path(SYS_CODE_PATH).'inc/conf',
            'status' => is_writable(api_get_path(SYS_CODE_PATH).'inc/conf'),
        ];
    }
    $basePath = api_get_path(SYMFONY_SYS_PATH);

    $pathPermissions[] = [
        'item' => $basePath.'var/',
        'status' => is_writable($basePath.'var'),
    ];
    $pathPermissions[] = [
        'item' => $basePath.'config/',
        'status' => is_writable($basePath.'config'),
    ];
    $pathPermissions[] = [
        'item' => $basePath.'.env',
        'status' => checkCanCreateFile($basePath.'.env'),
    ];
    $pathPermissions[] = [
        'item' => get_lang('Permissions for new directories'),
        'status' => $dirPerm,
    ];
    $pathPermissions[] = [
        'item' => get_lang('Permissions for new files'),
        'status' => $filePerm,
    ];

    $notWritable = [];
    $deprecatedToRemove = [];

    $error = false;

    // An upgrade is only for MySQL/MariaDB; a new installation needs the driver of at least one system.
    $databaseDriverMissing = InstallerDatabase::isDriverMissing($installType, $databaseSystemsAvailable);
    if ($databaseDriverMissing) {
        error_log('Installer: no PHP extension for any supported database system is loaded.');
        $error = true;
    }

    if ('update' !== $installType || !empty($updatePath) && !$badUpdatePath) {
        // First, attempt to set writing permissions if we don't have them yet
        //$perm = api_get_permissions_for_new_directories();
        $perm = octdec('0777');
        //$perm_file = api_get_permissions_for_new_files();
        $perm_file = octdec('0666');

        if (!$course_test_was_created) {
            error_log('Installer: Could not create test course - Make sure permissions are fine.');
            $error = true;
        }

        $checked_writable = api_get_path(CONFIGURATION_PATH).'configuration.php';
        if (file_exists($checked_writable) && !is_writable($checked_writable)) {
            $notWritable[] = $checked_writable;
            @chmod($checked_writable, $perm_file);
        }

        // Second, if this fails, report an error
        //--> The user would have to adjust the permissions manually
        if (count($notWritable) > 0) {
            error_log('Installer: At least one needed directory or file is not writeable');
            $error = true;
        }

        $deprecated = [
            api_get_path(SYS_CODE_PATH).'exercice/',
            api_get_path(SYS_CODE_PATH).'newscorm/',
            api_get_path(SYS_PLUGIN_PATH).'ticket/',
            api_get_path(SYS_PLUGIN_PATH).'skype/',
        ];

        foreach ($deprecated as $deprecatedDirectory) {
            if (!is_dir($deprecatedDirectory)) {
                continue;
            }
            $deprecatedToRemove[] = $deprecatedDirectory;
        }
    }

    return [
        'timezone' => $timezone,
        'isVersionPassed' => $isVersionPassed,
        'phpVersion' => $phpVersion,
        'extensions' => $extensions,
        'databaseExtensions' => $databaseExtensions,
        'databaseSystemsAvailable' => $databaseSystemsAvailable,
        'databaseDriverMissing' => $databaseDriverMissing,
        'phpIni' => $phpIni,
        'pathPermissions' => $pathPermissions,
        'step2_update_6' => isset($_POST['step2_update_6']),
        'notWritable' => $notWritable,
        'existsConfigurationFile' => false,
        'deprecatedToRemove' => $deprecatedToRemove,
        'installError' => $error,
    ];
}

/**
 * Displays the license (GNU GPL) as step 2, with
 * - an "I accept" button named step3 to proceed to step 3;
 * - a "Back" button named step1 to go back to the first step.
 */
function display_license_agreement(): array
{
    $license = api_htmlentities(@file_get_contents(api_get_path(SYMFONY_SYS_PATH).'public/documentation/license.txt'));

    $activtiesList = [
        ['Advertising/Marketing/PR'],
        ['Agriculture/Forestry'],
        ['Architecture'],
        ['Banking/Finance'],
        ['Biotech/Pharmaceuticals'],
        ['Business Equipment'],
        ['Business Services'],
        ['Construction'],
        ['Consulting/Research'],
        ['Education'],
        ['Engineering'],
        ['Environmental'],
        ['Government'],
        ['Health Care'],
        ['Hospitality/Lodging/Travel'],
        ['Insurance'],
        ['Legal'],
        ['Manufacturing'],
        ['Media/Entertainment'],
        ['Mortgage'],
        ['Non-Profit'],
        ['Real Estate'],
        ['Restaurant'],
        ['Retail'],
        ['Shipping/Transportation'],
        ['Technology'],
        ['Telecommunications'],
        ['Other'],
    ];

    $rolesList = [
        ['Administration'],
        ['CEO/President/ Owner'],
        ['CFO'],
        ['CIO/CTO'],
        ['Consultant'],
        ['Customer Service'],
        ['Engineer/Programmer'],
        ['Facilities/Operations'],
        ['Finance/ Accounting Manager'],
        ['Finance/ Accounting Staff'],
        ['General Manager'],
        ['Human Resources'],
        ['IS/IT Management'],
        ['IS/ IT Staff'],
        ['Marketing Manager'],
        ['Marketing Staff'],
        ['Partner/Principal'],
        ['Purchasing Manager'],
        ['Sales/ Business Dev. Manager'],
        ['Sales/ Business Dev.'],
        ['Vice President/Senior Manager'],
        ['Other'],
    ];

    $countriesList = array_map(
        fn ($country) => [$country],
        get_countries_list_from_array()
    );

    $languagesList = [
        ['bulgarian', 'Bulgarian'],
        ['indonesian', 'Bahasa Indonesia'],
        ['bosnian', 'Bosanski'],
        ['german', 'Deutsch'],
        ['english', 'English'],
        ['spanish', 'Spanish'],
        ['french', 'Français'],
        ['italian', 'Italian'],
        ['hungarian', 'Magyar'],
        ['dutch', 'Nederlands'],
        ['brazilian', 'Português do Brasil'],
        ['portuguese', 'Português europeu'],
        ['slovenian', 'Slovenčina'],
    ];

    return [
        'license' => $license,
        'activitiesList' => $activtiesList,
        'rolesList' => $rolesList,
        'countriesList' => $countriesList,
        'languagesList' => $languagesList,
    ];
}

function installerHtmlAttributeValue(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Displays a parameter in a table row.
 * Used by the display_database_settings_form function.
 *
 * @param   string  Type of install
 * @param   string  Name of parameter
 * @param   string  Field name (in the HTML form)
 * @param   string  Field value
 * @param   string  Extra notice (to show on the right side)
 * @param   bool Whether to display in update mode
 * @param   string  Additional attribute for the <tr> element
 */
function displayDatabaseParameter(
    $installType,
    $parameterName,
    $formFieldName,
    $parameterValue,
    $extra_notice,
    $displayWhenUpdate = true
) {
    $escapedParameterName = installerHtmlAttributeValue($parameterName);
    $escapedFormFieldName = installerHtmlAttributeValue($formFieldName);
    $escapedParameterValue = installerHtmlAttributeValue($parameterValue);

    echo '<dt class="col-sm-4">'.$escapedParameterName.'</dt>';
    echo '<dd class="col-sm-8">';

    if (INSTALL_TYPE_UPDATE == $installType && $displayWhenUpdate) {
        echo '<input
                type="hidden"
                name="'.$escapedFormFieldName.'"
                id="'.$escapedFormFieldName.'"
                value="'.$escapedParameterValue.'" />'.$escapedParameterValue;
        echo '</dd>';

        return;
    }

    $inputType = 'dbPassForm' === $formFieldName ? 'password' : 'text';

    $maxLength = MAX_FORM_FIELD_LENGTH;
    if ('dbPrefixForm' === $formFieldName) {
        $maxLength = 15;
    } elseif ('dbPassForm' === $formFieldName) {
        $maxLength = 255;
    }

    if (INSTALL_TYPE_UPDATE == $installType) {
        echo '<input
                type="hidden"
                name="'.$escapedFormFieldName.'"
                id="'.$escapedFormFieldName.'"
                value="'.$escapedParameterValue.'" />';
        echo $escapedParameterValue;
        echo '</dd>';

        return;
    }

    echo '<input
                type="'.$inputType.'"
                class="form-control"
                size="'.DATABASE_FORM_FIELD_DISPLAY_LENGTH.'"
                maxlength="'.$maxLength.'"
                name="'.$escapedFormFieldName.'"
                id="'.$escapedFormFieldName.'"
                value="'.$escapedParameterValue.'" />
            '.$extra_notice.'
          ';

    echo '</dd>';
}

/**
 * Displays step 3 - a form where the user can enter the installation settings
 * regarding the databases - login and password, names, prefixes, single
 * or multiple databases, tracking or not...
 */
function display_database_settings_form(
    string $installType,
    string $dbHostForm,
    string $dbUsernameForm,
    string $dbPassForm,
    string $dbNameForm,
    int $dbPortForm = 3306,
    string $dbDriverForm = InstallerDatabase::MYSQL,
    string $dbSqlitePathForm = '',
    bool $dbTrustServerCertificateForm = false
): array {
    if ('update' === $installType) {
        $dbHostForm = get_config_param('db_host');
        $dbUsernameForm = get_config_param('db_user');
        $dbPassForm = get_config_param('db_password');
        $dbNameForm = get_config_param('main_database');
        $dbPortForm = get_config_param('db_port');
        // Upgrades only exist for MySQL/MariaDB.
        $dbDriverForm = InstallerDatabase::MYSQL;
    }

    $dbDriverForm = InstallerDatabase::normalizeType($dbDriverForm);
    if ('' === trim($dbSqlitePathForm)) {
        $dbSqlitePathForm = InstallerDatabase::DEFAULT_SQLITE_PATH;
    }

    $databaseExists = false;
    $databaseConnectionError = '';
    $connectionParams = null;
    $manager = null;
    $resolvedSqlitePath = '';

    try {
        $extensionError = 'update' === $installType
            ? null
            : InstallerDatabase::missingExtensionMessage($dbDriverForm);

        if (null !== $extensionError) {
            throw new Exception($extensionError);
        }

        if (InstallerDatabase::SQLITE === $dbDriverForm) {
            $resolved = InstallerDatabase::resolveSqlitePath($dbSqlitePathForm, api_get_path(SYMFONY_SYS_PATH));
            $resolvedSqlitePath = $resolved['path'];
            $errors = $resolved['errors'];
            if ([] === $errors) {
                $errors = InstallerDatabase::validateSqliteFile($resolvedSqlitePath);
            }
            if ([] !== $errors) {
                throw new Exception(implode(' ', $errors));
            }

            connectToDatabase(null, null, null, null, 0, $dbDriverForm, $resolvedSqlitePath);
            $manager = Database::getManager();
            // Opens the file, so a database the PDO driver cannot use shows up here.
            $manager->getConnection()->executeQuery('SELECT 1');
            // The file is created by this check: whether it exists says nothing about its content.
        } elseif ('update' === $installType) {
            connectToDatabase(
                $dbHostForm,
                $dbUsernameForm,
                $dbPassForm,
                $dbNameForm,
                $dbPortForm
            );

            $manager = Database::getManager();
            $connection = $manager->getConnection();
            $schemaManager = $connection->createSchemaManager();

            $table = 'zXxTESTxX_'.mt_rand(0, 1000);
            $sql = "CREATE TABLE $table (id INT AUTO_INCREMENT NOT NULL, name varchar(255), PRIMARY KEY(id))";
            $connection->executeQuery($sql);

            if ($schemaManager->tablesExist($table)) {
                $sql = "ALTER TABLE $table ADD COLUMN name2 varchar(140) ";
                $connection->executeQuery($sql);
                $schemaManager->dropTable($table);
            }
        } elseif (InstallerDatabase::ORACLE === $dbDriverForm) {
            // Oracle has no database to list or create: the name is the service, the user owns the schema. Both
            // must already exist, so the connection to the service says it all.
            connectToDatabase(
                $dbHostForm,
                $dbUsernameForm,
                $dbPassForm,
                InstallerDatabase::sanitizeName($dbDriverForm, $dbNameForm),
                $dbPortForm,
                $dbDriverForm
            );

            $manager = Database::getManager();
            $manager->getConnection()->executeQuery('SELECT 1 FROM DUAL');
            $databaseExists = true;
        } else {
            connectToDatabase(
                $dbHostForm,
                $dbUsernameForm,
                $dbPassForm,
                null,
                $dbPortForm,
                $dbDriverForm,
                '',
                $dbTrustServerCertificateForm
            );

            $manager = Database::getManager();
            $schemaManager = $manager->getConnection()->createSchemaManager();
            $databases = $schemaManager->listDatabases();
            $databaseExists = in_array($dbNameForm, $databases);

            if (InstallerDatabase::POSTGRESQL === $dbDriverForm && !InstallerDatabase::isCitextAvailable($manager->getConnection())) {
                throw new Exception(InstallerDatabase::citextRequiredMessage());
            }
        }
    } catch (Exception $e) {
        $databaseConnectionError = $e->getMessage();
        $manager = null;
    }

    if ($manager && $manager->getConnection()->isConnected()) {
        $connectionParams = $manager->getConnection()->getParams();
    }

    return [
        'dbHostForm' => $dbHostForm,
        'dbPortForm' => $dbPortForm,
        'dbUsernameForm' => $dbUsernameForm,
        'dbPassForm' => $dbPassForm,
        'dbNameForm' => $dbNameForm,
        'dbDriverForm' => $dbDriverForm,
        'dbSqlitePathForm' => $dbSqlitePathForm,
        'dbTrustServerCertificateForm' => $dbTrustServerCertificateForm ? '1' : '',
        'availableDatabaseTypes' => InstallerDatabase::availableTypes(),
        'dbSqliteResolvedPath' => $resolvedSqlitePath,
        'examplePassword' => api_generate_password(8, false),
        'dbExists' => $databaseExists,
        'dbConnError' => $databaseConnectionError,
        'connParams' => $connectionParams,
    ];
}

/**
 * Displays a parameter in a table row.
 * Used by the display_configuration_settings_form function.
 *
 * @param string $installType
 * @param string $parameterName
 * @param string $formFieldName
 * @param string $parameterValue
 * @param string $displayWhenUpdate
 *
 * @return string
 */
function display_configuration_parameter(
    $installType,
    $parameterName,
    $formFieldName,
    $parameterValue,
    $displayWhenUpdate = 'true'
) {
    $html = '<div class="form-group row">';
    $html .= '<label class="col-sm-6 p-2 control-label">'.$parameterName.'</label>';
    if (INSTALL_TYPE_UPDATE == $installType && $displayWhenUpdate) {
        $html .= '<input
            type="hidden"
            name="'.$formFieldName.'"
            value="'.api_htmlentities($parameterValue, ENT_QUOTES).'" />'.$parameterValue;
    } else {
        $html .= '<div class="col-sm-6">
                    <input
                        class="form-control"
                        type="text"
                        size="'.FORM_FIELD_DISPLAY_LENGTH.'"
                        maxlength="'.MAX_FORM_FIELD_LENGTH.'"
                        name="'.$formFieldName.'"
                        value="'.api_htmlentities($parameterValue, ENT_QUOTES).'" />
                    '.'</div>';
    }
    $html .= '</div>';

    return $html;
}

/**
 * Displays step 4 of the installation - configuration settings about Chamilo itself.
 */
function display_configuration_settings_form(
    string $installType,
    string $urlForm,
    string $languageForm,
    string $emailForm,
    string $adminFirstName,
    string $adminLastName,
    string $adminPhoneForm,
    string $campusForm,
    string $institutionForm,
    string $institutionUrlForm,
    string $encryptPassForm,
    string $allowSelfReg,
    string $allowSelfRegProf,
    string $loginForm,
    string $passForm,
    string $timezoneForm = ''
): array {
    if ('update' !== $installType && empty($languageForm)) {
        $languageForm = $_SESSION['install_language'];
    }

    $stepData = [];

    if ('update' === $installType) {
        $stepData['rootWeb'] = get_config_param('root_web');
        $stepData['rootSys'] = get_config_param('root_sys');
        $stepData['systemVersion'] = get_config_param('system_version');
    }

    $stepData['loginForm'] = $loginForm;
    $stepData['passForm'] = $passForm;
    $stepData['adminFirstName'] = $adminFirstName;
    $stepData['adminLastName'] = $adminLastName;
    $stepData['emailForm'] = $emailForm;
    $stepData['adminPhoneForm'] = $adminPhoneForm;
    $stepData['languageForm'] = $languageForm;
    $stepData['urlForm'] = $urlForm;
    $stepData['campusForm'] = $campusForm;
    $stepData['institutionForm'] = $institutionForm;
    $stepData['institutionUrlForm'] = $institutionUrlForm;
    $stepData['encryptPassForm'] = $encryptPassForm;
    $stepData['allowSelfReg'] = $allowSelfReg;
    $stepData['allowSelfRegProf'] = $allowSelfRegProf;
    $stepData['timezoneForm'] = isValidInstallerTimezone($timezoneForm) ? $timezoneForm : getInstallerDefaultTimezone();
    $stepData['timezones'] = getInstallerTimezoneOptions();

    return $stepData;
}

/**
 * Tells whether the given string is a PHP timezone identifier (DateTimeZone::listIdentifiers()).
 */
function isValidInstallerTimezone(string $timezone): bool
{
    return '' !== $timezone && in_array($timezone, DateTimeZone::listIdentifiers(), true);
}

/**
 * Timezone preselected in the installer: the date.timezone PHP setting when it holds a valid
 * identifier, else the timezone PHP uses by default, else UTC.
 */
function getInstallerDefaultTimezone(): string
{
    $iniTimezone = trim((string) ini_get('date.timezone'));
    if (isValidInstallerTimezone($iniTimezone)) {
        return $iniTimezone;
    }

    $serverTimezone = date_default_timezone_get();

    return isValidInstallerTimezone($serverTimezone) ? $serverTimezone : 'UTC';
}

/**
 * Timezone options for the installer, labelled like the "Default timezone" list of the
 * platform settings page (Symfony's TimezoneType): "America / Argentina / Buenos Aires".
 *
 * @return array<int, array{value: string, label: string}>
 */
function getInstallerTimezoneOptions(): array
{
    $options = [];
    foreach (DateTimeZone::listIdentifiers() as $timezone) {
        $options[] = [
            'value' => $timezone,
            'label' => str_replace(['/', '_'], [' / ', ' '], $timezone),
        ];
    }

    return $options;
}

/**
 * This function return countries list from array (hardcoded).
 *
 * @param bool $combo (Optional) True for returning countries list with select html
 *
 * @return array|string countries list
 */
function get_countries_list_from_array($combo = false)
{
    $a_countries = [
        'Afghanistan', 'Albania', 'Algeria', 'Andorra', 'Angola', 'Antigua and Barbuda', 'Argentina', 'Armenia', 'Australia', 'Austria', 'Azerbaijan',
        'Bahamas', 'Bahrain', 'Bangladesh', 'Barbados', 'Belarus', 'Belgium', 'Belize', 'Benin', 'Bhutan', 'Bolivia', 'Bosnia and Herzegovina', 'Botswana', 'Brazil', 'Brunei', 'Bulgaria', 'Burkina Faso', 'Burundi',
        'Cambodia', 'Cameroon', 'Canada', 'Cape Verde', 'Central African Republic', 'Chad', 'Chile', 'China', 'Colombi', 'Comoros', 'Congo (Brazzaville)', 'Congo', 'Costa Rica', "Cote d'Ivoire", 'Croatia', 'Cuba', 'Cyprus', 'Czech Republic',
        'Denmark', 'Djibouti', 'Dominica', 'Dominican Republic',
        'East Timor (Timor Timur)', 'Ecuador', 'Egypt', 'El Salvador', 'Equatorial Guinea', 'Eritrea', 'Estonia', 'Ethiopia',
        'Fiji', 'Finland', 'France',
        'Gabon', 'Gambia, The', 'Georgia', 'Germany', 'Ghana', 'Greece', 'Grenada', 'Guatemala', 'Guinea', 'Guinea-Bissau', 'Guyana',
        'Haiti', 'Honduras', 'Hungary',
        'Iceland', 'India', 'Indonesia', 'Iran', 'Iraq', 'Ireland', 'Israel', 'Italy',
        'Jamaica', 'Japan', 'Jordan',
        'Kazakhstan', 'Kenya', 'Kiribati', 'Korea, North', 'Korea, South', 'Kuwait', 'Kyrgyzstan',
        'Laos', 'Latvia', 'Lebanon', 'Lesotho', 'Liberia', 'Libya', 'Liechtenstein', 'Lithuania', 'Luxembourg',
        'Macedonia', 'Madagascar', 'Malawi', 'Malaysia', 'Maldives', 'Mali', 'Malta', 'Marshall Islands', 'Mauritania', 'Mauritius', 'Mexico', 'Micronesia', 'Moldova', 'Monaco', 'Mongolia', 'Morocco', 'Mozambique', 'Myanmar',
        'Namibia', 'Nauru', 'Nepa', 'Netherlands', 'New Zealand', 'Nicaragua', 'Niger', 'Nigeria', 'Norway',
        'Oman',
        'Pakistan', 'Palau', 'Panama', 'Papua New Guinea', 'Paraguay', 'Peru', 'Philippines', 'Poland', 'Portugal',
        'Qatar',
        'Romania', 'Russia', 'Rwanda',
        'Saint Kitts and Nevis', 'Saint Lucia', 'Saint Vincent', 'Samoa', 'San Marino', 'Sao Tome and Principe', 'Saudi Arabia', 'Senegal', 'Serbia and Montenegro', 'Seychelles', 'Sierra Leone', 'Singapore', 'Slovakia', 'Slovenia', 'Solomon Islands', 'Somalia', 'South Africa', 'Spain', 'Sri Lanka', 'Sudan', 'Suriname', 'Swaziland', 'Sweden', 'Switzerland', 'Syria',
        'Taiwan', 'Tajikistan', 'Tanzania', 'Thailand', 'Togo', 'Tonga', 'Trinidad and Tobago', 'Tunisia', 'Turkey', 'Turkmenistan', 'Tuvalu',
        'Uganda', 'Ukraine', 'United Arab Emirates', 'United Kingdom', 'United States', 'Uruguay', 'Uzbekistan',
        'Vanuatu', 'Vatican City', 'Venezuela', 'Vietnam',
        'Yemen',
        'Zambia', 'Zimbabwe',
    ];
    $options = array_combine($a_countries, $a_countries);
    if ($combo) {
        return Display::select(
            'country',
            $options + ['' => get_lang('Select one')],
            '',
            ['id' => 'country'],
            false
        );
    }

    return $a_countries;
}

/**
 * Lock settings that can't be changed in other portals.
 */
function lockSettings()
{
    $settings = api_get_locked_settings();
    $table = Database::get_main_table(TABLE_MAIN_SETTINGS);
    foreach ($settings as $setting) {
        // The installer sets the entity manager (Database::query() went through it); the connection is its one.
        Database::getManager()->getConnection()->update($table, ['access_url_locked' => 1], ['variable' => $setting]);
    }
}

/**
 * Update dir values.
 */
function updateDirAndFilesPermissions()
{
    $table = Database::get_main_table(TABLE_MAIN_SETTINGS);
    $permissions_for_new_directories = isset($_SESSION['permissions_for_new_directories']) ? $_SESSION['permissions_for_new_directories'] : 0770;
    $permissions_for_new_files = isset($_SESSION['permissions_for_new_files']) ? $_SESSION['permissions_for_new_files'] : 0660;
    // use decoct() to store as string
    Database::update(
        $table,
        ['selected_value' => '0'.decoct($permissions_for_new_directories)],
        ['variable = ?' => 'permissions_for_new_directories']
    );

    Database::update(
        $table,
        ['selected_value' => '0'.decoct($permissions_for_new_files)],
        ['variable = ?' => 'permissions_for_new_files']
    );

    if (isset($_SESSION['permissions_for_new_directories'])) {
        unset($_SESSION['permissions_for_new_directories']);
    }

    if (isset($_SESSION['permissions_for_new_files'])) {
        unset($_SESSION['permissions_for_new_files']);
    }
}

function compare_setting_values(string $current_value, string $wanted_value): array
{
    $tail = substr($current_value, -1, 1);
    $current_value_string = $current_value;
    switch ($tail) {
        case 'T':
            $current_value = ((float) substr($current_value, 0, -1)) * 1024 * 1024;
            break;
        case 'G':
            $current_value = ((float) substr($current_value, 0, -1)) * 1024;
            break;
        case 'M':
        default:
            $current_value = (float) $current_value;
        break;
    }
    $wanted_value = (float) $wanted_value;

    return $current_value >= $wanted_value
        ? ['severity' => 'success', 'value' => $current_value_string]
        : ['severity' => 'danger', 'value' => $current_value_string];
}

/**
 * Save settings values.
 *
 * @param string $organizationName
 * @param string $organizationUrl
 * @param string $siteName
 * @param string $adminEmail
 * @param string $adminLastName
 * @param string $adminFirstName
 * @param string $language
 * @param string $allowRegistration
 * @param string $allowTeacherSelfRegistration
 * @param string $installationProfile          The name of an installation profile file in main/install/profiles/
 */
function installSettings(
    $organizationName,
    $organizationUrl,
    $siteName,
    $adminEmail,
    $adminLastName,
    $adminFirstName,
    $language,
    $allowRegistration,
    $allowTeacherSelfRegistration,
    $installationProfile = '',
    $mailerDsn = '',
    $mailerFromEmail = '',
    $mailerFromName = '',
    string $timezone = '',
) {
    error_log('installSettings');
    $allowTeacherSelfRegistration = $allowTeacherSelfRegistration ? 'true' : 'false';

    $settings = [
        'institution' => $organizationName,
        'institution_url' => $organizationUrl,
        'site_name' => $siteName,
        'administrator_email' => $adminEmail,
        'administrator_surname' => $adminLastName,
        'administrator_name' => $adminFirstName,
        'platform_language' => $language,
        'allow_registration' => $allowRegistration,
        'allow_registration_as_teacher' => $allowTeacherSelfRegistration,
        'mailer_dsn' => $mailerDsn,
        'mailer_from_email' => $mailerFromEmail,
        'mailer_from_name' => $mailerFromName,
    ];

    // platform.timezone, the "Default timezone" of the platform settings page.
    if (isValidInstallerTimezone($timezone)) {
        $settings['timezone'] = $timezone;
    }

    foreach ($settings as $variable => $value) {
        Database::getManager()->getConnection()->update('settings', ['selected_value' => (string) $value], ['variable' => $variable]);
    }
    installProfileSettings($installationProfile);
}

/**
 * @param string $distFile
 * @param string $envFile
 * @param array  $params
 */
function escapeInstallerEnvValue(mixed $value): string
{
    $value = (string) $value;

    if (str_contains($value, "\n") || str_contains($value, "\r")) {
        throw new \InvalidArgumentException('Installer .env values cannot contain line breaks.');
    }

    // .env.dist wraps values in single quotes, and Dotenv has no backslash
    // escape inside them. Emit the POSIX '\'' idiom so a quote cannot end the
    // value and let a trailing $(...) run as a shell command.
    // Example: x'$(id) -> x'\''$(id) -> KEY='x'\''$(id)' (literal, not executed).
    return str_replace("'", "'\\''", $value);
}

function updateEnvFile($distFile, $envFile, $params)
{
    $requirements = [
        'DATABASE_HOST',
        'DATABASE_PORT',
        'DATABASE_NAME',
        'DATABASE_USER',
        'DATABASE_PASSWORD',
        'APP_INSTALLED',
        'APP_ENCRYPT_METHOD',
        'APP_SECRET',
        'DB_MANAGER_ENABLED',
        'SOFTWARE_NAME',
        'SOFTWARE_URL',
        'DENY_DELETE_USERS',
        'HOSTING_TOTAL_SIZE_LIMIT',
        'THEME_FALLBACK',
        'PACKAGER',
        'DEFAULT_TEMPLATE',
        'ADMIN_CHAMILO_ANNOUNCEMENTS_DISABLE',
    ];

    foreach ($requirements as $requirement) {
        if (!isset($params['{{'.$requirement.'}}'])) {
            throw new \Exception("The parameter $requirement is needed in order to edit the .env file");
        }
    }

    $escapedParams = [];
    foreach ($params as $key => $value) {
        $escapedParams[$key] = escapeInstallerEnvValue($value);
    }

    $contents = file_get_contents($distFile);
    $contents = str_replace(array_keys($escapedParams), array_values($escapedParams), $contents);
    file_put_contents($envFile, $contents);
    error_log("File env saved here: $envFile");
}

/**
 * Pin the detected DB server version into an already-written .env, so Doctrine
 * never needs a live connection just to resolve its platform (see
 * config/packages/doctrine.yaml). Call this after updateEnvFile() and after a
 * real connection to the target database has been established.
 */
function setEnvDatabaseServerVersion(string $envFile, string $version): void
{
    $line = "DATABASE_SERVER_VERSION='".escapeInstallerEnvValue($version)."'";

    $contents = file_get_contents($envFile);
    if (false === $contents) {
        throw new \Exception("Could not read $envFile to pin DATABASE_SERVER_VERSION");
    }

    if (preg_match('/^DATABASE_SERVER_VERSION=.*$/m', $contents)) {
        $contents = preg_replace('/^DATABASE_SERVER_VERSION=.*$/m', $line, $contents);
    } else {
        $contents = preg_replace('/^(DATABASE_PASSWORD=.*)$/m', "$1\n".$line, $contents, 1);
    }

    file_put_contents($envFile, $contents);
    error_log("Pinned DATABASE_SERVER_VERSION=$version in $envFile");
}

/**
 * Write the DATABASE_URL of a SQLite or PostgreSQL installation into an already-written .env.
 * Doctrine reads it over the DATABASE_HOST, DATABASE_PORT, ... variables (see
 * config/packages/doctrine.yaml), which stay in the file for MySQL/MariaDB.
 */
function setEnvDatabaseUrl(string $envFile, string $url): void
{
    $line = "DATABASE_URL='".escapeInstallerEnvValue($url)."'";

    $contents = file_get_contents($envFile);
    if (false === $contents) {
        throw new \Exception("Could not read $envFile to set DATABASE_URL");
    }

    // The commented examples of .env.dist start with "# DATABASE_URL=": only a live line is replaced.
    if (preg_match('/^DATABASE_URL=.*$/m', $contents)) {
        $contents = preg_replace_callback('/^DATABASE_URL=.*$/m', static fn (): string => $line, $contents);
    } else {
        $contents = preg_replace_callback('/^(DATABASE_PASSWORD=.*)$/m', static fn (array $m): string => $m[1]."\n".$line, $contents, 1);
    }

    file_put_contents($envFile, $contents);
    error_log('DATABASE_URL set in '.$envFile);
}

function installTools($container, $manager, $upgrade = false)
{
    error_log('installTools');
    // Install course tools (table "tool")
    /** @var ToolChain $toolChain */
    $toolChain = $container->get(ToolChain::class);
    $toolChain->createTools();
}

/**
 * @param SymfonyContainer $container
 * @param bool             $upgrade
 */
function installSchemas($container, $upgrade = false)
{
    error_log('installSchemas');
    $settingsManager = $container->get(Chamilo\CoreBundle\Settings\SettingsManager::class);

    $urlRepo = $container->get(AccessUrlRepository::class);
    $accessUrl = $urlRepo->find(1);
    if (null === $accessUrl) {
        $em = Database::getManager();

        // Creating AccessUrl.
        $accessUrl = new AccessUrl();
        $accessUrl
            ->setUrl(AccessUrl::DEFAULT_ACCESS_URL)
            ->setDescription('')
            ->setActive(1)
            ->setCreatedBy(1)
        ;
        $em->persist($accessUrl);
        $em->flush();

        error_log('AccessUrl created');
    }

    if ($upgrade) {
        error_log('Upgrade settings');
        $settingsManager->updateSchemas($accessUrl);
    } else {
        error_log('Install settings');
        // Installing schemas (filling settings table)
        $settingsManager->installSchemas($accessUrl);
    }
}

/**
 * @param SymfonyContainer $container
 */
function upgradeWithContainer($container)
{
    Container::setContainer($container);
    Container::setLegacyServices($container);
    error_log('setLegacyServices');
    $manager = Database::getManager();

    // @todo check if adminId = 1
    installTools($container, $manager, true);
    installSchemas($container, true);
}

/**
 * After the schema was created (table creation), the function adds
 * admin/platform information.
 *
 * @param \Psr\Container\ContainerInterface $container
 * @param string                            $sysPath
 * @param string                            $encryptPassForm
 * @param string                            $passForm
 * @param string                            $adminLastName
 * @param string                            $adminFirstName
 * @param string                            $loginForm
 * @param string                            $emailForm
 * @param string                            $adminPhoneForm
 * @param string                            $languageForm
 * @param string                            $institutionForm
 * @param string                            $institutionUrlForm
 * @param string                            $siteName
 * @param string                            $allowSelfReg
 * @param string                            $allowSelfRegProf
 * @param string                            $installationProfile Installation profile, if any was provided
 */
function finishInstallationWithContainer(
    $container,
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
    $siteName,
    $allowSelfReg,
    $allowSelfRegProf,
    $installationProfile,
    $mailerDsn,
    $mailerFromEmail,
    $mailerFromName,
    \Chamilo\Kernel $kernel,
    string $urlForm = '',
    string $timezoneForm = ''
) {
    Container::setContainer($container);
    Container::setLegacyServices($container);

    $timezone = isValidInstallerTimezone($timezoneForm) ? $timezoneForm : api_get_timezone();

    $repo = Container::getUserRepository();
    /** @var User $admin */
    $admin = $repo->findOneBy(['username' => 'admin']);

    $em = Container::getEntityManager();
    $accessUrlRepo = $em->getRepository(AccessUrl::class);

    $accessUrl = $accessUrlRepo->findOneBy([]);

    if (!$accessUrl) {
        $accessUrl = Container::getAccessUrlUtil()->getCurrent();
        $em->persist($accessUrl);
        $em->flush();
    }

    // Links sent by e-mail take their host from the main URL, so keep the address confirmed here
    // instead of the placeholder written by the fixtures.
    $urlScheme = strtolower((string) parse_url($urlForm, PHP_URL_SCHEME));
    if (AccessUrl::DEFAULT_ACCESS_URL === $accessUrl->getUrl()
        && false !== filter_var($urlForm, FILTER_VALIDATE_URL)
        && in_array($urlScheme, ['http', 'https'], true)
    ) {
        $accessUrl->setUrl(rtrim($urlForm, '/').'/');
        $em->flush();
    }

    $admin
        ->setLastname($adminLastName)
        ->setFirstname($adminFirstName)
        ->setUsername($loginForm)
        ->setStatus(1)
        ->setPlainPassword($passForm)
        ->setEmail($emailForm)
        ->setOfficialCode('ADMIN')
        ->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $accessUrl)
        ->setPhone($adminPhoneForm)
        ->setLocale($languageForm)
        ->setTimezone($timezone)
    ;

    $existingRoles = method_exists($admin, 'getRoles') ? $admin->getRoles() : [];
    $normalized = array_map('api_normalize_role_code', $existingRoles);
    $mustHave = ['ROLE_ADMIN', 'ROLE_GLOBAL_ADMIN'];
    $roles = array_values(array_unique(array_merge($normalized, $mustHave)));

    $admin->setRoles($roles);
    $repo->updateUser($admin);

    /** @var User $anonUser */
    $anonUser = $repo->findOneBy(['username' => 'anon']);
    if ($anonUser) {
        $anonUser->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $accessUrl);
        $anonRoles = method_exists($anonUser, 'getRoles') ? (array) $anonUser->getRoles() : [];
        if (empty($anonRoles)) {
            $anonUser->setRoles(['ROLE_USER']);
        } else {
            $anonUser->setRoles(array_values(array_unique(array_map('api_normalize_role_code', $anonRoles))));
        }
        $repo->updateUser($anonUser);
    }

    /** @var User $fallbackUser */
    $fallbackUser = $repo->findOneBy(['username' => 'fallback_user']);
    if ($fallbackUser) {
        $fallbackUser->addAuthSourceByAuthentication(UserAuthSource::PLATFORM, $accessUrl);
        $fallbackRoles = method_exists($fallbackUser, 'getRoles') ? $fallbackUser->getRoles() : [];
        if (empty($fallbackRoles)) {
            $fallbackUser->setRoles(['ROLE_USER']);
        } else {
            $fallbackUser->setRoles(array_values(array_unique(array_map('api_normalize_role_code', $fallbackRoles))));
        }
        $repo->updateUser($fallbackUser);
    }

    // Set default language
    Database::update(
        Database::get_main_table(TABLE_MAIN_LANGUAGE),
        ['available' => 1],
        ['english_name = ?' => $languageForm]
    );

    // Install settings
    installSettings(
        $institutionForm,
        $institutionUrlForm,
        $siteName,
        $emailForm,
        $adminLastName,
        $adminFirstName,
        $languageForm,
        $allowSelfReg,
        $allowSelfRegProf,
        $installationProfile,
        $mailerDsn,
        $mailerFromEmail ?: $emailForm,
        $mailerFromName,
        $timezone,
    );
    lockSettings();
    updateDirAndFilesPermissions();
    executeLexikKeyPair($kernel);

    createExtraConfigFile();
}

/**
 * Update settings based on installation profile defined in a JSON file.
 *
 * @param string $installationProfile The name of the JSON file in main/install/profiles/ folder
 *
 * @return bool false on failure (no bad consequences anyway, just ignoring profile)
 */
function installProfileSettings($installationProfile = '')
{
    error_log('installProfileSettings');
    if (empty($installationProfile)) {
        return false;
    }
    $jsonPath = api_get_path(SYS_PATH).'main/install/profiles/'.$installationProfile.'.json';
    // Make sure the path to the profile is not hacked
    if (!Security::check_abs_path($jsonPath, api_get_path(SYS_PATH).'main/install/profiles/')) {
        return false;
    }
    if (!is_file($jsonPath)) {
        return false;
    }
    if (!is_readable($jsonPath)) {
        return false;
    }
    if (!function_exists('json_decode')) {
        // The php-json extension is not available. Ignore profile.
        return false;
    }
    $json = file_get_contents($jsonPath);
    $params = json_decode($json);
    if (false === $params or null === $params) {
        return false;
    }
    $settings = $params->params;
    if (!empty($params->parent)) {
        installProfileSettings($params->parent);
    }

    $tblSettings = Database::get_main_table(TABLE_MAIN_SETTINGS);

    foreach ($settings as $id => $param) {
        $conditions = ['variable = ? ' => $param->variable];

        if (!empty($param->subkey)) {
            $conditions['AND subkey = ? '] = $param->subkey;
        }

        Database::update(
            $tblSettings,
            ['selected_value' => $param->selected_value],
            $conditions
        );
    }

    return true;
}

/**
 * Quick function to remove a directory with its subdirectories.
 *
 * @param $dir
 */
function rrmdir($dir)
{
    if (is_dir($dir)) {
        $objects = scandir($dir);
        foreach ($objects as $object) {
            if ('.' != $object && '..' != $object) {
                if ('dir' == filetype($dir.'/'.$object)) {
                    @rrmdir($dir.'/'.$object);
                } else {
                    @unlink($dir.'/'.$object);
                }
            }
        }
        reset($objects);
        rmdir($dir);
    }
}

/**
 * @return string
 */
function generateRandomToken()
{
    return hash('sha1', uniqid(mt_rand(), true));
}

/**
 * This function checks if the given file can be created or overwritten.
 *
 * @param string $file Full path to a file
 */
function checkCanCreateFile(string $file): bool
{
    if (file_exists($file)) {
        return is_writable($file);
    }

    $write = @file_put_contents($file, '');

    if (false !== $write) {
        unlink($file);

        return true;
    }

    return false;
}

/**
 * Decides whether the unauthenticated installer endpoints must refuse the request.
 *
 * The installer carries no authentication of its own, so an already installed and
 * up-to-date platform must never expose it (see GHSA-mfgc-693v-xq5v). An installed
 * platform that still has pending Doctrine migrations is a legitimate upgrade and
 * stays open, which is what makes the 2.x -> 3.x web upgrade possible.
 *
 * Doctrine's own migration metadata is the source of truth. When that metadata is missing
 * the request
 * is refused, because nothing can then prove that an upgrade is pending.
 */
function isInstallerLocked(): bool
{
    return resolveInstallerState()->isLocked();
}

/**
 * Resolves the installer state from the environment file and the configured database.
 *
 * The result is computed once per request: both the gate and the wizard read it, and
 * each call otherwise opens a database connection.
 */
function resolveInstallerState(): InstallerState
{
    static $state = null;

    if ($state instanceof InstallerState) {
        return $state;
    }

    $envFile = api_get_path(SYMFONY_SYS_PATH).'.env';

    if (!file_exists($envFile)) {
        // No .env: a fresh install, or an upgrade from 1.11.x into a new code tree.
        return $state = InstallerState::FreshInstall;
    }

    try {
        (new Dotenv())->loadEnv($envFile);
    } catch (Throwable $e) {
        // Keep going: the checks below still gate the request.
    }

    $appInstalled = '1' === trim((string) (
        $_SERVER['APP_INSTALLED']
        ?? $_ENV['APP_INSTALLED']
        ?? getenv('APP_INSTALLED')
        ?? ''
    ), " \t\n\r\0\x0B'\"");

    $connection = null;

    if ($appInstalled) {
        try {
            connectToDatabase(
                (string) ($_SERVER['DATABASE_HOST'] ?? $_ENV['DATABASE_HOST'] ?? getenv('DATABASE_HOST') ?? 'localhost'),
                (string) ($_SERVER['DATABASE_USER'] ?? $_ENV['DATABASE_USER'] ?? getenv('DATABASE_USER') ?? ''),
                (string) ($_SERVER['DATABASE_PASSWORD'] ?? $_ENV['DATABASE_PASSWORD'] ?? getenv('DATABASE_PASSWORD') ?? ''),
                (string) ($_SERVER['DATABASE_NAME'] ?? $_ENV['DATABASE_NAME'] ?? getenv('DATABASE_NAME') ?? ''),
                (int) ($_SERVER['DATABASE_PORT'] ?? $_ENV['DATABASE_PORT'] ?? getenv('DATABASE_PORT') ?? 3306)
            );

            $connection = Database::getManager()->getConnection();
        } catch (Throwable $e) {
            // Unreachable database: nothing proves the platform is installed.
            $connection = null;
        }
    }

    return $state = InstallerGate::resolve(
        true,
        $appInstalled,
        $connection,
        getInstallerMigrations(),
        InstallerGate::isUpgradeAuthorised(api_get_path(SYMFONY_SYS_PATH))
    );
}

/**
 * Return the migration classes configured for the web installer.
 *
 * @return string[]
 */
function getInstallerMigrations(): array
{
    return InstallerGate::migrationsFromConfiguration(require __DIR__.'/migrations.php', __DIR__);
}

/**
 * Checks if the update option is available.
 *
 * An installed platform whose database still has pending migrations is an upgrade in
 * progress, which is what the 2.x to 3.x web upgrade needs.
 */
function isUpdateAvailable(): bool
{
    return resolveInstallerState()->isUpgrade();
}

/**
 * A Chamilo 2.x install created before the installer seeded the migration metadata holds
 * the final 2.x schema with an empty `version` table. Before upgrading it to 3.x, mark the
 * V200 namespace as the existing schema baseline so Doctrine only executes the migrations
 * introduced after it.
 *
 * The detection reads the schema. The resource_node table exists only once the
 * V200 namespace has run, so a 1.11.x database never matches. An interrupted 1.11.x
 * migration does not match either, because it already has migration metadata rows.
 */
function baselineV200MigrationsForModernUpgrade(
    DependencyFactory $dependency,
    Connection $connection
): int {
    if (!$connection->createSchemaManager()->tablesExist(['resource_node'])) {
        return 0;
    }

    $metadataStorage = $dependency->getMetadataStorage();
    $metadataStorage->ensureInitialized();
    $executedMigrations = $metadataStorage->getExecutedMigrations();

    // Any executed migration means this database is mid-upgrade, not a 2.x baseline.
    if (0 !== \count($executedMigrations->getItems())) {
        return 0;
    }

    $baselineCount = 0;
    $migrationPath = realpath(__DIR__.'/../../../src/CoreBundle/Migrations/Schema/V200');

    if (false === $migrationPath) {
        throw new \RuntimeException('Could not resolve the V200 migration directory for the 2.x upgrade baseline.');
    }

    foreach (glob($migrationPath.'/Version*.php') ?: [] as $migrationFile) {
        $className = pathinfo($migrationFile, PATHINFO_FILENAME);
        $version = new Version('Chamilo\\CoreBundle\\Migrations\\Schema\\V200\\'.$className);

        if ($executedMigrations->hasMigration($version)) {
            continue;
        }

        $result = new ExecutionResult($version, Direction::UP, new \DateTimeImmutable());
        $result->setTime(0.0);
        $metadataStorage->complete($result);
        ++$baselineCount;
    }

    if ($baselineCount > 0) {
        error_log("Installer: registered {$baselineCount} V200 migration(s) as the Chamilo 2.x schema baseline.");
    }

    return $baselineCount;
}

/**
 * Check the current migration status.
 *
 * @return array{progress_percentage:int, current_migration:string}
 */
function checkMigrationStatus(): array
{
    Database::setManager(initializeEntityManager());
    $connection = Database::getManager()->getConnection();
    $totalMigrations = count(getInstallerMigrations());
    $schema = $connection->createSchemaManager();

    if (!$schema->tablesExist(['version'])) {
        return [
            'progress_percentage' => 0,
            'current_migration' => '',
        ];
    }

    $executedMigrations = (int) $connection->fetchOne('SELECT COUNT(*) FROM version');
    $progressPercentage = 0;
    if ($totalMigrations > 0) {
        $progressPercentage = (int) ceil(($executedMigrations / $totalMigrations) * 100);
        $progressPercentage = min(100, max(0, $progressPercentage));
    }

    $currentMigration = $connection->createQueryBuilder()
        ->select('version')
        ->from('version')
        ->orderBy('executed_at', 'DESC')
        ->addOrderBy('version', 'DESC')
        ->setMaxResults(1)
        ->executeQuery()
        ->fetchOne();

    return [
        'progress_percentage' => $progressPercentage,
        'current_migration' => is_string($currentMigration) ? $currentMigration : '',
    ];
}

/**
 * Initializes the EntityManager by loading environment variables and connecting to the database.
 *
 * @return EntityManager The initialized EntityManager
 */
function initializeEntityManager(): EntityManager
{
    $dotenv = new Dotenv();
    $envFile = api_get_path(SYMFONY_SYS_PATH) . '.env';
    $dotenv->loadEnv($envFile);

    connectToDatabase(
        $_ENV['DATABASE_HOST'],
        $_ENV['DATABASE_USER'],
        $_ENV['DATABASE_PASSWORD'],
        $_ENV['DATABASE_NAME'],
        $_ENV['DATABASE_PORT']
    );

    $manager = Database::getManager();

    return $manager;
}

/**
 * Checks if the version table in the database is valid.
 *
 * @param Connection $connection The database connection
 *
 * @return bool True if the version table is valid, false otherwise
 */
function isVersionTableValid($connection): bool
{
    $schema = $connection->createSchemaManager();

    if (!$schema->tablesExist(['version'])) {
        return true;
    }

    $columns = $schema->listTableColumns('version');
    $requiredColumns = ['version', 'executed_at', 'execution_time'];

    foreach ($requiredColumns as $column) {
        if (!isset($columns[$column])) {
            return false;
        }
    }

    return true;
}

function getLegacyVersionBackupTableName(Connection $connection): string
{
    $schema = $connection->createSchemaManager();
    $backupTable = 'version_1_11';

    if (!$schema->tablesExist([$backupTable])) {
        return $backupTable;
    }

    $baseBackupTable = $backupTable.'_'.date('YmdHis');
    $backupTable = $baseBackupTable;
    $suffix = 1;

    while ($schema->tablesExist([$backupTable])) {
        $backupTable = $baseBackupTable.'_'.$suffix;
        $suffix++;
    }

    return $backupTable;
}

function moveLegacyVersionTable(Connection $connection): void
{
    $schema = $connection->createSchemaManager();

    if (!$schema->tablesExist(['version']) || isVersionTableValid($connection)) {
        return;
    }

    $backupTable = getLegacyVersionBackupTableName($connection);

    $connection->executeStatement(
        'RENAME TABLE '.$connection->quoteIdentifier('version').' TO '.$connection->quoteIdentifier($backupTable)
    );
}

/**
 * Retrieves the last executed migration version from the database.
 *
 * @param Connection $connection The database connection
 *
 * @return string The last executed migration version
 */
function getLastExecutedMigration(Connection $connection): string
{
    $schema = $connection->createSchemaManager();

    if (!$schema->tablesExist(['version'])) {
        return '';
    }

    $query = $connection->createQueryBuilder()
        ->select('version')
        ->from('version')
        ->orderBy('executed_at', 'DESC')
        ->setMaxResults(1);
    $result = $query->execute()->fetchAssociative();

    return $result['version'] ?? '';
}

/**
 * Executes the database migration and returns the status.
 *
 * @return array The result status of the migration
 */
function executeMigration(): array
{
    $resultStatus = [
        'status' => false,
        'message' => 'Error executing migration.',
        'progress_percentage' => 0,
        'current_migration' => '',
    ];

    Database::setManager(initializeEntityManager());
    $manager = Database::getManager();
    $connection = $manager->getConnection();

    try {
        // A 2.x upgrade keeps its .env, which may lack the server version: without it, the kernel booted
        // below assumes MySQL. This connection has detected the server itself. Upgrades are MySQL/MariaDB only.
        $serverVersion = getInstallerDatabaseServerVersion($connection, InstallerDatabase::MYSQL);
        if (null !== $serverVersion) {
            $envFile = api_get_path(SYMFONY_SYS_PATH).'.env';
            if (is_writable($envFile)) {
                setEnvDatabaseServerVersion($envFile, $serverVersion);
            }
            $_ENV['DATABASE_SERVER_VERSION'] = $_SERVER['DATABASE_SERVER_VERSION'] = $serverVersion;
        }

        $config = new PhpFile(api_get_path(SYS_CODE_PATH) . 'install/migrations.php');
        $dependency = DependencyFactory::fromConnection($config, new ExistingConnection($connection));

        moveLegacyVersionTable($connection);

        $dependency->getMetadataStorage()->ensureInitialized();
        baselineV200MigrationsForModernUpgrade($dependency, $connection);

        $env = $_SERVER['APP_ENV'] ?? 'dev';
        $kernel = new Chamilo\Kernel($env, false);
        $kernel->boot();

        $application = new Application($kernel);
        $application->setAutoExit(false);

        $input = new ArrayInput([
            'command' => 'doctrine:migrations:migrate',
            '--no-interaction' => true,
        ]);

        $output = new BufferedOutput();
        $migrationExitCode = $application->run($input, $output);
        $migrationOutput = trim($output->fetch());

        // Only expose the summary in the authorized upgrade response. The full
        // report stays outside the web root and contains diagnostic identifiers.
        $issueReporter = $kernel->getContainer()->get(MigrationIssueReporter::class);
        $resultStatus['migration_issue_summary'] = $issueReporter->getLastSummary();
        $resultStatus['migration_issue_summary_failed'] = $issueReporter->hasSummaryFailed();

        createExtraConfigFile();

        if (0 === $migrationExitCode) {
            $demoCoursesInput = new ArrayInput([
                'command' => 'chamilo:install-demo-courses-on-update',
            ]);
            $demoCoursesInput->setInteractive(false);
            $demoCoursesOutput = new BufferedOutput();
            $demoCoursesResult = $application->run($demoCoursesInput, $demoCoursesOutput);

            if (0 !== $demoCoursesResult) {
                $details = trim($demoCoursesOutput->fetch());
                $message = 'Database migration completed, but bundled demo courses could not be installed.';
                if ('' !== $details) {
                    $message .= ' '.$details;
                }

                throw new RuntimeException($message);
            }

            // Bundled themes change between releases, so push the new ones to the configured
            // themes filesystem. Files already there are kept, which leaves administrator
            // uploads and color themes untouched, and a failure never fails the update.
            $themesInput = new ArrayInput([
                'command' => 'chamilo:remote-storage:upload-themes',
            ]);
            $themesInput->setInteractive(false);
            $themesOutput = new BufferedOutput();

            if (0 !== $application->run($themesInput, $themesOutput)) {
                error_log('Could not upload the themes: '.trim($themesOutput->fetch()));
            }

            // Close the door behind the upgrade. A read-only project root keeps the file,
            // and then the administrator has to remove it by hand.
            $flagFile = InstallerGate::UPGRADE_FLAG_FILE;
            $projectDir = api_get_path(SYMFONY_SYS_PATH);
            $upgradeFlagWarning = InstallerGate::revokeUpgradeAuthorisation($projectDir)
                ? ''
                : 'Could not delete '.$flagFile.': remove it by hand from the project root,'
                    .' otherwise the installer stays open.';

            $resultStatus['status'] = true;
            $resultStatus['message'] = 'Migration and bundled demo course installation completed successfully.'
                .('' !== $upgradeFlagWarning ? ' '.$upgradeFlagWarning : '');
            $resultStatus['upgrade_flag_warning'] = $upgradeFlagWarning;
            $resultStatus['progress_percentage'] = 100;
        } else {
            $resultStatus['message'] = 'Migration completed with errors.';
            if ('' !== $migrationOutput) {
                $resultStatus['message'] .= ' '.$migrationOutput;
            }
            $resultStatus['progress_percentage'] = 0;
        }

        $resultStatus['current_migration'] = getLastExecutedMigration($connection);
    } catch (\Throwable $e) {
        $resultStatus['current_migration'] = getLastExecutedMigration($connection);
        $resultStatus['message'] = 'Migration failed: '.$e->getMessage();
    }

    return $resultStatus;
}

/**
 * @throws Exception
 */
function executeLexikKeyPair(\Chamilo\Kernel $kernel): void
{
    $application = new Application($kernel);
    $application->setAutoExit(false);

    $input = new ArrayInput([
        'command' => 'lexik:jwt:generate-keypair',
    ]);

    $output = new NullOutput();

    $application->run($input, $output);
}

function createExtraConfigFile(): void {
    $files = [
        'authentication',
        'settings_overrides',
        'plugin',
    ];

    $sysPath = api_get_path(SYMFONY_SYS_PATH);

    foreach ($files as $file) {
        $finalFilename = $sysPath."config/$file.yaml";

        if (!file_exists($finalFilename)) {
            $distFilename = $sysPath."config/$file.dist.yaml";

            $contents = file_get_contents($distFilename);

            file_put_contents($finalFilename, $contents);
        }
    }
}

function detectBrowserLanguage(Request $request): string
{
    static $language_index = [
        'ar' => 'arabic',
        'ast' => 'asturian',
        'bg' => 'bulgarian',
        'bs' => 'bosnian',
        'ca' => 'catalan',
        'zh' => 'simpl_chinese',
        'zh-tw' => 'trad_chinese',
        'cs' => 'czech',
        'da' => 'danish',
        'prs' => 'dari',
        'de' => 'german',
        'el' => 'greek',
        'en' => 'english',
        'es' => 'spanish',
        'eo' => 'esperanto',
        'eu' => 'basque',
        'fa' => 'persian',
        'fr' => 'french',
        'fur' => 'friulian',
        'gl' => 'galician',
        'ka' => 'georgian',
        'hr' => 'croatian',
        'he' => 'hebrew',
        'hi' => 'hindi',
        'id' => 'indonesian',
        'it' => 'italian',
        'ko' => 'korean',
        'lv' => 'latvian',
        'lt' => 'lithuanian',
        'mk' => 'macedonian',
        'hu' => 'hungarian',
        'ms' => 'malay',
        'nl' => 'dutch',
        'ja' => 'japanese',
        'no' => 'norwegian',
        'oc' => 'occitan',
        'ps' => 'pashto',
        'pl' => 'polish',
        'pt' => 'portuguese',
        'pt-br' => 'brazilian',
        'ro' => 'romanian',
        'qu' => 'quechua_cusco',
        'ru' => 'russian',
        'sk' => 'slovak',
        'sl' => 'slovenian',
        'sr' => 'serbian',
        'fi' => 'finnish',
        'sv' => 'swedish',
        'th' => 'thai',
        'tr' => 'turkish',
        'uk' => 'ukrainian',
        'vi' => 'vietnamese',
        'sw' => 'swahili',
        'yo' => 'yoruba',
    ];

    $systemAvailableLanguages = array_column(LanguageFixtures::getLanguages(), 'isocode', 'english_name');

    $preferredLanguages = $request->getPreferredLanguage();

    $clientLanguage = strtolower(str_replace('_', '-', $preferredLanguages ?? ''));

    foreach ($language_index as $code => $language) {
        if (str_starts_with($clientLanguage, $code)) {
            if (!empty($systemAvailableLanguages[$language])) {
                return $systemAvailableLanguages[$language];
            }
        }
    }

    return 'en_US';
}
