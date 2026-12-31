# Chamilo 3

[![Playwright tests 🎭](https://github.com/chamilo/chamilo-lms/actions/workflows/playwright.yml/badge.svg)](https://github.com/chamilo/chamilo-lms/actions/workflows/playwright.yml)
[![PHPUnit 🐛](https://github.com/chamilo/chamilo-lms/actions/workflows/phpunit.yml/badge.svg)](https://github.com/chamilo/chamilo-lms/actions/workflows/phpunit.yml)
[![Scrutinizer Code Quality](https://scrutinizer-ci.com/g/chamilo/chamilo-lms/badges/quality-score.png?b=master)](https://scrutinizer-ci.com/g/chamilo/chamilo-lms/?branch=master)
[![CII Best Practices](https://bestpractices.coreinfrastructure.org/projects/166/badge)](https://bestpractices.coreinfrastructure.org/projects/166)
[![Codacy Badge](https://app.codacy.com/project/badge/Grade/1b8196d2631748898d2f3b83f030fe53)](https://app.codacy.com/gh/chamilo/chamilo-lms/dashboard)
[![type-coverage](https://shepherd.dev/github/chamilo/chamilo-lms/coverage.svg)](https://shepherd.dev/github/chamilo/chamilo-lms/coverage.svg)
[![psalm level](https://shepherd.dev/github/chamilo/chamilo-lms/level.svg)](https://shepherd.dev/github/chamilo/chamilo-lms/level.svg)
[![DPG Badge](https://img.shields.io/badge/Verified-DPG%20(Since%20%202024)-3333AB?logo=data:image/svg%2bxml;base64,PHN2ZyB3aWR0aD0iMzEiIGhlaWdodD0iMzMiIHZpZXdCb3g9IjAgMCAzMSAzMyIgZmlsbD0ibm9uZSIgeG1sbnM9Imh0dHA6Ly93d3cudzMub3JnLzIwMDAvc3ZnIj4KPHBhdGggZD0iTTE0LjIwMDggMjEuMzY3OEwxMC4xNzM2IDE4LjAxMjRMMTEuNTIxOSAxNi40MDAzTDEzLjk5MjggMTguNDU5TDE5LjYyNjkgMTIuMjExMUwyMS4xOTA5IDEzLjYxNkwxNC4yMDA4IDIxLjM2NzhaTTI0LjYyNDEgOS4zNTEyN0wyNC44MDcxIDMuMDcyOTdMMTguODgxIDUuMTg2NjJMMTUuMzMxNCAtMi4zMzA4MmUtMDVMMTEuNzgyMSA1LjE4NjYyTDUuODU2MDEgMy4wNzI5N0w2LjAzOTA2IDkuMzUxMjdMMCAxMS4xMTc3TDMuODQ1MjEgMTYuMDg5NUwwIDIxLjA2MTJMNi4wMzkwNiAyMi44Mjc3TDUuODU2MDEgMjkuMTA2TDExLjc4MjEgMjYuOTkyM0wxNS4zMzE0IDMyLjE3OUwxOC44ODEgMjYuOTkyM0wyNC44MDcxIDI5LjEwNkwyNC42MjQxIDIyLjgyNzdMMzAuNjYzMSAyMS4wNjEyTDI2LjgxNzYgMTYuMDg5NUwzMC42NjMxIDExLjExNzdMMjQuNjI0MSA5LjM1MTI3WiIgZmlsbD0id2hpdGUiLz4KPC9zdmc+Cg==)](https://digitalpublicgoods.net/r/chamilo)

Chamilo is an e-learning platform (also called "LMS" for Learning Management
System) published under the GNU/GPLv3+ license. It has been used by more than
40M people worldwide since its start in 2010.

Chamilo offers a wide range of features, including:
- Announcements
- API for integration with other systems (HR, SIS, ERP, e-commerce, ...)
- Assignments (create, hand in, grade, co-grade with AI, integration with plagiarism check, ...)
- Attendance tracking (take attendance, Qualiopi reporting, multilevel attendance, signing, ...)
- Calendar events (with reminders and subscriptions)
- Content Management System capabilities (CMS: manage pages, menus)
- Course administration (create, edit, delete, publish, export, import from Moodle, ...)
- Course catalogue (e-commerce module, course search, catalogue filtering by user groups)
- Documents (including integration with OnlyOffice for documents viewing and collaboration)
- E-learning multimedia modules support (video, 360° video, audio, images, ...)
- File sharing (upload, download, share, ...)
- Forum (create, post, reply, peer review, ...)
- Learning paths (create, manage, ...)
- Live chat (at course level or global, including AI chatbot)
- GDPR compliance (GDPR-ready, export of personal data, ...)
- Gradebook (including generation of badges and certificates with QR codes and expiry dates)
- Learning analytics (progress, course completion, participation, average time spent, average score, auditing, ...)
- Groups/Classes (at course or global level)
- MCP (AI agents connector) for content creation and users tracking
- Multilingual support (60+ languages fully translated, including RTL support)
- Plugins for advanced features
- Quizzes (20+ question types, random selection with categories, adaptative tests, time limits, co-creation with AI, proctoring tools integration, ...)
- Roles and permissions management (beta)
- Rooms and branches for in-person courses
- SCORM 1.2, QTI, LTI, xAPI CMI 5, Aiken, and other standards compliant formats (partial SCORM 2004 support)
- Security features (password policy and rotation, 2FA/MFA authentication, HSTS, regular updates, IDS, ...)
- Sessions management (re-use courses multiple times, add structure to long-term courses management chaos)
- Skills management (create, edit, delete, assign to users, scale/levels of acquisition, ...)
- Student profiles (edit personal data, change password, subscribe to push notifications, ...)
- Style customization (easy color changes, custom CSS, custom logo, ...)
- Surveys (create, take, analyse)
- Hierarchical Multi-Tenant ("Multi-URLs")
- Upgrades from previous versions and import of existing courses from other LMS
- Videoconference through integrations / Realtime collaboration
- ...

Note: AI features (with support for OpenAI, Grok, Gemini, Claude and DeepSeek - and compatible - models) and other integrations may require active subscriptions to, or availability of, external services/applications.

## Try it out

You can try out Chamilo at https://campus.chamilo.net/ (use the "Teach courses" option to give yourself creation rights).

## Quick install

The full list of requirements is in the
[Administration Guide](https://docs.chamilo.org/administration-guide/admin-guide/installation/server-requirements).

### Minimum hardware requirements

#### Server

You will need:
- 2 vCPUs
- 4GB RAM
- 4GB free disk space

Chamilo 3.0 has been tested on a 2 vCPUs, 2GB RAM virtual machine under Ubuntu 24.04 and has been shown to work, but to
build the development environment, you will need at least 4GB RAM.
At this stage, we haven't made any load testing to evaluate the number of users that could use the system simultaneously.

#### Client

Any recent computer with a recent (no older than 5y) browser should do.

### Minimal software stack requirements

You should have:

- A web server with a virtualhost in a domain or subdomain (not in a subfolder inside a domain with another application).
- A working PHP configuration with PHP 8.3, 8.4 or 8.5
- MariaDB 10.11 or higher (alternatively, MySQL 8.4 or higher can also be used)

### Software stack installation (Ubuntu)

You can install Chamilo using 3rd party installers like Softaculous,
Installatron, DigitalOcean marketplace, etc. and skip the following steps.

These are instructions for a fictitious `my.chamilo.net` domain, with a
`chamilo` database, DB user and password, on your own self-managed server.
Please adapt the commands below accordingly.

These instructions are meant for a standalone public server, with no
additional component needed. These do not include setting up SSL certificates.
We leave the latter to you.

If using VMs, spawn an Ubuntu Server (24.04 LTS or later) VM.
Login through SSH with admin permissions through `sudo`. Otherwise, just use
the `sudo` command as needed on your own server.
Install the software stack and Chamilo using the commands below.

~~~~
sudo apt update && sudo apt -y upgrade
sudo apt install -y apache2 libapache2-mod-php mariadb-client mariadb-server php-{apcu,bcmath,cli,curl,dev,gd,intl,ldap,mbstring,mysql,redis,soap,xml,zip} unzip curl
sudo mysql -e "CREATE USER chamilo@localhost IDENTIFIED BY 'chamilo';"
sudo mysql -e "GRANT ALL PRIVILEGES ON chamilo.* TO chamilo@localhost;"
cd /var/www
sudo wget https://github.com/chamilo/chamilo-lms/releases/download/v3.0.2/chamilo-3.0.2.zip
sudo unzip -q chamilo-3.0.2.zip -d chamilo
cd chamilo
sudo cp public/main/install/apache.dist.conf /etc/apache2/sites-available/my.chamilo.net.conf
# Edit /etc/apache2/sites-available/my.chamilo.net.conf to match your domain name
sudo a2ensite my.chamilo.net
sudo a2enmod rewrite ssl headers expires
sudo touch .env
sudo chown -R www-data: .env config/ var/
sudo systemctl restart apache2
# Open http://my.chamilo.net in your browser to go through the installation wizard
# Complete the installation information using DB credentials chamilo/chamilo/chamilo and the default host and port
# Done
~~~~

Note: PHP's LDAP extension is only required if you need to connect to LDAP or a
compatible system, or if you want to install Chamilo from sources (see
CONTRIBUTING.md), but in principle it should not add any overhead to the
system if you don't use it.

#### Installing from sources

See [CONTRIBUTING.md](CONTRIBUTING.md) for details.

### Web installer

Once the above is ready, use your browser to load the URL you have defined for your host, e.g. https://my.chamilo.net
(this should redirect you to `main/install/index.php`) and follow the UI instructions (database, admin user settings, etc).

After the web install process, change the permissions back to a reasonably safe state:
~~~~
chown -R root: .env config/
~~~~

Your Chamilo is ready to use!

## Configuration

Most configuration changes are made through the administration page inside Chamilo's web interface, but the database connection
and other settings critical to the Symfony layer are located in the `.env` file at the root of Chamilo.

Other core, Symfony-related, settings for advanced administration are located in the `config/packages/` folder (`*.yaml` files),
but remember that these files are updated with each new version of Chamilo. Instead of modifying those directly, it is
highly recommended to copy them into the `config/packages/prod/` folder and modifying them there (for your production 
environment). This will improve maintainability through different Chamilo upgrades in the future.

## Documentation

The guides are at https://docs.chamilo.org/:
- [Teacher Guide](https://docs.chamilo.org/teacher-guide/): create courses, add content, assess learners
- [Student Guide](https://docs.chamilo.org/student-guide/): follow courses, take tests, track your progress
- [Administration Guide](https://docs.chamilo.org/administration-guide/): install, configure and maintain Chamilo
- [Developer Guide](https://docs.chamilo.org/developer-guide/): architecture, plugins, API

To correct or improve them, see [chamilo/docs](https://github.com/chamilo/docs).

The installation guide, changelog and other technical documents of each version are in
[public/documentation/](public/documentation/), and under `/documentation/` on your own Chamilo site.

## JWT Authentication

This version of Chamilo allows you to use a JWT (token) to use the Chamilo API
more securely. In order to use it, you will have to generate a JWT token as
follows.

* Run
  ```shell
  php bin/console lexik:jwt:generate-keypair
  ```
* In Apache setup Bearer with:
  ```apacheconf
  SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1
  ```
* Get the token:
  ```shell
  curl -k -X POST https://example.com/api/authentication_token \
      -H "Content-Type: application/json" \
      -d '{"username":"admin","password":"admin"}'
  ```
  The response should return something like:
  ```json
  {"token":"MyTokenABC"}
  ```
* Go to https://example.com/api
* Click in "Authorize" button and write the value
`Bearer MyTokenABC`

Then you can make queries using the JWT token.

## Contributing

If you want to submit new features or patches to Chamilo, please follow the
Github contribution guide https://guides.github.com/activities/contributing-to-open-source/
and our [CONTRIBUTING.md](CONTRIBUTING.md) file.

In short, we ask you to send us Pull Requests based on a branch that you create
with this purpose into your own repository, forked from the original Chamilo repository (`master` branch).
