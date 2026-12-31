Building the release ZIP
========================

Maintainers build the official release ZIP before attaching it to the GitHub release.
Use this script to build the ZIP:

```bash
php tests/scripts/packaging/build-release-zip.php HEAD /path/to/output-directory
```

Arguments are optional: the first is a committed Git revision (default: `HEAD`), and the second is an existing
output directory (default: the parent of the repository). The output is named `chamilo-<version>.zip`, using
`version.php` from that revision. The script refuses to overwrite an existing ZIP.

Requirements on Linux: Git, tar, Composer, PHP with the zip extension, and Node.js.
The script exports the selected revision into a temporary directory, without local configuration or uncommitted
changes. It installs PHP dependencies from `composer.lock` with
`composer install --no-dev --optimize-autoloader`, installs the locked JavaScript dependencies, builds the
frontend, and checks that the production console starts. It then creates a ZIP with the files at its root,
as in previous official releases. It does not publish anything.

The ZIP contains no Composer development dependencies. It also leaves out tests, repository and editor tooling
(see `.gitattributes`), `node_modules/`, generated `.env` files, caches and logs.
Development checkouts should continue to use `composer install` to get the development tools.

Git log script to pre-generate changelog
========================================

This directory only hosts a script to pre-generate the changelog for Chamilo.
To work properly, it requires you to download Yannick Warnier's version of
the php-git wrapper by the witty Sebastian Bergmann (author of PHP Unit, along
other things): `git clone https://github.com/ywarnier/git php-git`.

This should give you all you need to then launch 
`php gitlog.php > /tmp/changelog` 
and then copy-paste it to the Chamilo changelog (it still requires a careful
manual review, but it already saves *a lot* of time).

Usage:
 - `php gitlog.php -t` indicates the script has to return datestamps
 - `php gitlog.php -max20170625` stops when reaching a date previous to this date
 - `php gitlog.php [commit-hash]` stops when finding the given commit hash in the commits history
