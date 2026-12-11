=== W3NetLab Debug Log Console ===
Contributors: w3netlab
Tags: debug, error log, logging, developer tools, troubleshooting
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Run time-limited debug sessions, keep errors hidden from visitors, and inspect complete log entries safely.

== Description ==

W3NetLab Debug Log Console helps administrators troubleshoot WordPress without exposing PHP errors on the public website.

It goes beyond a basic log viewer by combining controlled debug activation, automatic shutoff, runtime verification, protected storage, and memory-safe inspection in one dashboard tool.

= Standout features =

* Enable or disable debug logging from Tools > Debug Log Console.
* Keep frontend error display disabled while logging is active.
* Automatically stop logging after 10 minutes, 30 minutes, 1 hour, 6 hours, or 24 hours.
* The chosen end time also works if the plugin itself can no longer run.
* See the local shutoff time and a live `hh:mm:ss` countdown.
* Search and filter complete multi-line entries without losing stack traces.
* Read only the newest 512 KB and display up to 1,500 lines to avoid large-log memory exhaustion.
* Optionally delete old logs automatically after 7, 14, 30, or 90 days.
* Download, clear, or rotate the active log through protected administrator actions.
* Verify that the loaded debug constants match the requested state and fail safely when they do not.
* Detect existing debug definitions and resolve only supported cases after explicit administrator approval.
* Store logs locally with no telemetry, tracking, remote assets, or external log service.

= Protected log storage =

Logs are stored in a `w3netlab-debug-log-console` folder under the runtime uploads directory resolved by WordPress. The active log uses a randomized filename.

The plugin creates Apache/OpenLiteSpeed and IIS access-control files plus an index file. Nginx does not read those files; see the FAQ for the rule to add. The plugin validates paths, rejects symbolic links, and never creates temporary PHP files beside `wp-config.php`.

= Configuration safety =

Automatic setup is available only when WordPress has safe direct access to a regular, writable `wp-config.php` file. Updates are limited to recognized debug definitions and the plugin-owned block, checked for PHP syntax errors before writing, then read back and verified. If verification fails, the plugin attempts to restore the original content.

Normal enable, disable, and automatic-shutoff operations use a protected marker. If the requested configuration does not take effect, the marker is removed and logging is not reported as enabled.

== Installation ==

1. Install and activate W3NetLab Debug Log Console.
2. Open Tools > Debug Log Console.
3. Choose a shutoff duration and click Enable debug logging.

On multisite, use Network Admin > Settings > Debug Log Console.

== Frequently Asked Questions ==

= Are errors displayed to website visitors? =

No. The managed configuration keeps `WP_DEBUG_DISPLAY` disabled.

= How are large logs handled? =

The viewer reads only the final 512 KB and displays no more than 1,500 lines. Downloads are streamed in small chunks. Logs larger than 10 MB can be moved into one protected previous-log archive.

= My site runs on Nginx. Is the log protected? =

Nginx ignores the `.htaccess` and `web.config` files. The log still has a long random filename that is shown only to administrators, but it is safer to block the folder completely. Ask your host to add this rule to the server configuration, adjusting the path if your uploads folder is elsewhere:

`location ^~ /wp-content/uploads/w3netlab-debug-log-console/ { deny all; }`

= Should I deactivate the plugin before removing its files by FTP? =

Yes. Disable logging or deactivate the plugin first, so that `wp-config.php` is cleaned up. Logging with an end time stops on time even without the plugin. Logging "until manually disabled" does not stop on its own.

= Why might the enable button be unavailable? =

Safe direct configuration access or protected uploads storage may be unavailable, or unsupported debug definitions may already control WordPress. The plugin remains disabled and shows the detected condition. For host-managed configuration, contact the hosting provider.

= Does the plugin work when DISALLOW_FILE_MODS is set? =

The plugin respects that setting and does not set up `wp-config.php` itself. It shows a block that you or your host can add by hand. Sites where the plugin is already set up can still switch logging on and off.

= Are old logs deleted? =

Not unless you choose it. Below the log you can select when old logs are deleted automatically.

= What happens when the plugin is deactivated? =

The enable marker is removed first. The plugin then removes its managed configuration block and restores any supported definitions it previously preserved. Existing log data remains available if the plugin is activated again.

= What happens when the plugin is deleted? =

Uninstall removes plugin options, protected log storage, the standard managed configuration block, and any supported definitions the plugin previously preserved.

= Does the plugin send data anywhere? =

No. Logs and settings stay on the WordPress installation.

== Screenshots ==

1. The dashboard page with logging switched off.
2. A running debug session with the shutoff time, the countdown and log entries.
3. Search and severity filter, showing one complete error with its stack trace.

== Changelog ==

= 1.2.0 =

* New: logging stops at the chosen end time even if the plugin can no longer run. Existing setups are updated the next time you enable logging.
* New: optional automatic deletion of old logs. It is off by default.
* New: a reminder when logging without an end time has been on for more than 24 hours.
* Changed: sites with the normal `WP_DEBUG` line can enable logging with one click.
* Changed: `DISALLOW_FILE_MODS` is respected when setting up `wp-config.php`.
* Changed: the log opens at the newest entries, and messages stay until you close them.

= 1.1.0 =

* Fixed: PHP warnings that could appear on the website when `WP_DEBUG` was already set with `const` or in an included file.
* Fixed: changes to `wp-config.php` are checked for PHP syntax errors before they are written, and commented-out code is no longer mistaken for real code.
* Fixed: logging could not be switched on when the hosting provider had installed the generated configuration block.
* Fixed: log lines with some non-English letters or invalid characters were split or shown empty.
* Fixed: a log with one very long last line was reported as empty.
* Fixed: the "Frontend display" card showed "Visible" on sites where errors were hidden.
* Fixed: entries were sometimes given the wrong severity because of words inside the message.
* Fixed: deleting the plugin now also removes older log files left in its storage folder.
* Improved: debug settings with a comment on the same line can now be preserved and restored.
* Improved: no extra database query on visitors' requests while logging is off.
* Improved: screen reader labels, number contrast, and plural forms in translations.
* New screenshots.
* Tested with WordPress 7.2.

= 1.0.0 - 2026-07-31 =

* Initial release.

== Upgrade Notice ==

= 1.2.0 =

Safer wp-config.php changes, correct display of non-English log text, and logging that stops on time even without the plugin.

= 1.1.0 =

Safer wp-config.php changes, correct display of non-English log text, and WordPress 7.2 compatibility.
