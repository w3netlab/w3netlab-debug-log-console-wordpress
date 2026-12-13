# W3NetLab Debug Log Console

Source code for the WordPress plugin
[W3NetLab Debug Log Console](https://wordpress.org/plugins/w3netlab-debug-log-console/).

The plugin turns on WordPress debug logging for a limited time, keeps errors
hidden from visitors, and shows the log in the dashboard.

## Where things are

| Path | What it is |
| --- | --- |
| `w3netlab-debug-log-console.php` | Main plugin file: activation, automatic shutoff |
| `includes/class-wdlc-config-manager.php` | Reads and safely edits `wp-config.php` |
| `includes/class-wdlc-log-manager.php` | Log file storage, reading, clearing, rotating |
| `includes/class-wdlc-log-cleaner.php` | Optional daily deletion of old logs |
| `includes/class-wdlc-admin.php` | Dashboard page and its actions |
| `uninstall.php` | Clean-up when the plugin is deleted |
| `readme.txt` | The text of the WordPress.org page |
| `.wordpress-org/` | Banner, icon and screenshots for the WordPress.org page |

## Branches and tags

- `main` holds the released code.
- Each release has a tag with its version number. Tag `1.0.0` is exactly what
  WordPress.org published.

Files listed in `.distignore` stay out of the WordPress.org release.

## Working on the plugin

You need PHP, Composer, Node and Docker Desktop.

```powershell
composer install && npm install
```

```powershell
npm run env:start
```

The local site is at http://localhost:8896/wp-admin/ (user `admin`, password `password`).

| Command | What it does |
| --- | --- |
| `composer lint` | Checks the WordPress coding standards |
| `composer analyse` | Static analysis (PHPStan) |
| `npm test` | Runs the unit tests |
| `npm run test:e2e` | Enables, disables and uninstalls the plugin on the local site |
| `npm run build` | Puts the release files in `dist/` |
| `npm run plugin-check` | Builds the release files and runs WordPress.org's Plugin Check on them |
| `npm run env:stop` | Stops the local site |

GitHub runs these checks for every pull request, and the unit tests on every
PHP version from 7.4 to 8.4, each with a WordPress release of its time: from PHP
7.4 with WordPress 6.0 (the oldest the plugin supports) to PHP 8.4 with the
latest WordPress.

Report a security problem privately, see [SECURITY.md](SECURITY.md).

- [Improvement plan](docs/improvement-plan.md)
- [How to publish a release](docs/release.md)
