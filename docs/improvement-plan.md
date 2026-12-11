# Improvement plan

Review of version 1.0.0, done on 11 December 2026.

## Short result

The plugin is in good shape. No serious security problem was found:

- Only administrators (network administrators on multisite) can open the page or use its actions.
- Every action checks a nonce and the user's permission.
- Log text is escaped before it is shown.
- Log file paths are checked, and symbolic links are refused.
- Large logs are read in a limited way, so they do not fill the memory.
- Nothing is sent to other servers.

The problems found were in unusual `wp-config.php` files, in showing the log, and in an
out-of-date "Tested up to" value.

The support forum and the reviews were empty, so there are no user reports yet.

Size: **S** = less than half a day, **M** = about a day, **L** = several days.
Risk means the risk for sites that already use the plugin.

## Version 1.1.0 (merged, not published)

Item 14 and the new screenshots came just after the merge, so they are in pull request 2.
Publishing 1.2.0 directly gives users everything below.

Ordered by importance. Items 1, 2, 4, 5, 6, 7 and 14 were seen on a real WordPress with version
1.0.0 before they were fixed.

| # | Problem in 1.0.0 | Fix | Size | Risk |
| --- | --- | --- | --- | --- |
| 1 | If `WP_DEBUG` was already set with `const` or in an included file, the plugin added a second definition. PHP then gave a warning on every page, and visitors could see it on hosts that show errors. It stayed even after the plugin said logging was off. | The plugin's block sets a value only when it is free. `const` is recognized and reported. | S | Low |
| 2 | If `wp-config.php` had commented-out code such as `require_once ABSPATH . 'wp-settings.php';`, the block could be placed inside the comment. The whole site then failed with error 500. Rare, but severe. | Comments are ignored, and the new file is checked for PHP syntax errors before it is written. | S | Low |
| 3 | "Tested up to" was 7.0, but WordPress is at 7.2. Plugin Check warns that such a plugin does not show up in searches. | Tested with 7.2 and updated. | S | None |
| 4 | Log lines were split at some letters (for example the Russian "х"), and lines with invalid characters were shown empty. | Lines are split only at real line breaks, and invalid characters are replaced on screen. The file is not changed. | S | Low |
| 5 | A log ending in one line longer than 512 KB was shown as "The log is empty". | The end of that line is shown. | S | Low |
| 6 | A normal new site showed "Frontend display: Visible — unsafe" although errors were hidden. | The card shows the setting PHP really uses. | S | Low |
| 7 | `define( 'WP_DEBUG', false ); // comment` was refused, so logging could not be enabled. | A comment on the same line is accepted and restored exactly. | S | Low |
| 8 | Entries could get the wrong severity because of words inside the message. | The label written by PHP is used. | S | Low |
| 9 | Deleting the plugin could leave older log files behind, without the files that protect them. | All logs with the plugin's filename pattern are deleted. Protection files stay if a log cannot be deleted. | S | Low |
| 10 | Every visit caused a database query, even with logging off. | The query runs only when needed. | S | Low |
| 11 | If WordPress uses no `wp-config.php` of its own, the plugin could pick the file of another WordPress in the folder above. | The same rule as WordPress itself is used. | S | Low |
| 12 | Missing screen reader labels, weak contrast of line numbers, and plural forms that do not work in every language. | Fixed. | S | None |
| 13 | The readme did not say that Nginx ignores the protection files, or that the plugin should be deactivated before removing it by FTP. | Two new questions in the FAQ. | S | None |
| 14 | When the hosting provider had installed the generated block, logging could not be switched on. The plugin tried to edit `wp-config.php` instead. | The plugin now uses the provider's block. | S | Low |

Sites that already have the 1.0.0 block in `wp-config.php` keep it. Version 1.1.0 can still
switch it on and off and remove it.

## Version 1.2.0 (in pull request 2)

You agreed to these suggestions on 11 December 2026.

| # | Change | Why | Size | Risk |
| --- | --- | --- | --- | --- |
| 1 | The block in `wp-config.php` checks the end time itself. | Before, logging never stopped if the plugin folder was removed by FTP or the plugin failed. | M | Medium: the block changes. A site set up by an older version gets the new block the next time logging is enabled. If that is not possible, the old block keeps working as before. |
| 2 | New sites with the normal `define( 'WP_DEBUG', false );` can enable logging with one click. | The yellow warning and the tick box were not needed there. Any other value still needs approval. | S | Low |
| 3 | `DISALLOW_FILE_MODS` is respected for first-time setup. | The site owner asked for no file changes. Sites already set up keep working, and deactivating still cleans up. | S | Low |
| 4 | Old logs can be deleted automatically after 7, 14, 30 or 90 days. Off by default. | Logs can contain personal data. | M | Low |
| 5 | The log opens at the newest entries. | That is what people look for. | S | None |
| 6 | A reminder after 24 hours when logging has no end time. It is shown only on the dashboard home and the plugin page. | It is easy to forget. | S | None |
| 7 | Green messages stay until they are closed. | Slow readers and screen reader users could miss them. | S | None |

The public screenshots are replaced in the same pull request.

**Still to do by you:** on the test site from the old screenshots, deactivate and delete the plugin
(this removes the log whose name was public), or click "Clear log" there.

## Ideas for a later version

| # | Idea | Why | Size | Risk |
| --- | --- | --- | --- | --- |
| 1 | Check whether the log can be opened from the web, and show a warning with the Nginx rule. The site would only ask itself. | On Nginx only the random filename protects the log. | M | Low |
| 2 | Limit the log size while logging is on. | The log can fill the disk. Today there is only a notice after 10 MB, when somebody opens the page. | M | Low |
| 3 | Say which setting blocked logging. | The current message only says that the settings "did not match". | S | None |
| 4 | Accept `defined( 'WP_DEBUG' ) \|\| define( ... )` and simple values such as `1` and `0`. | More sites can use the plugin. | S | Low |

## Later, or only if users ask

- Hide email addresses and keys in a download (M). It can never find everything, so it must not be presented as complete.
- WP-CLI commands to switch logging on and off (M).
- Better layout for right-to-left languages (S).
- A clear message when the PHP `tokenizer` extension is missing (S). The page cannot open without it.
- Sites where another plugin changes the uploads folder only for some requests (S). The marker file may then not be found.

## What was checked

- All PHP, JavaScript and CSS, the readme, the WordPress.org page, the forum and the reviews.
- PHPCS with the WordPress standards and PHP 7.4+ compatibility: 90 style findings in 1.0.0, none now.
- Plugin Check 2.2.0 on the release files: "Tested up to" was the only real finding in 1.0.0, none now.
- Unit tests and a full test over the web: WordPress 7.2 with PHP 8.3, and WordPress 6.0 with PHP 7.4.
- Unit tests as multisite on WordPress 7.2.

Not checked: a real Nginx, IIS or LiteSpeed server, a real hosting account, the network admin
page in a browser, and a real screen reader.
