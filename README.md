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
| `includes/class-wdlc-admin.php` | Dashboard page and its actions |
| `uninstall.php` | Clean-up when the plugin is deleted |
| `readme.txt` | The text of the WordPress.org page |
| `.wordpress-org/` | Banner, icon and screenshots for the WordPress.org page |

## Branches and tags

- `main` holds the released code.
- Each release has a tag with its version number. Tag `1.0.0` is exactly what
  WordPress.org published.

Files listed in `.distignore` stay out of the WordPress.org release.
