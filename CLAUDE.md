# W3NetLab Debug Log Console

A live WordPress.org plugin with real users. Updates must not break existing sites.

## Rules

- WordPress.org SVN publishes straight to real sites. Never commit to it; prepare
  the release and give the owner the commands.
- The owner merges pull requests and publishes releases.
- Support WordPress 6.0+ and PHP 7.4+. Do not use newer PHP syntax.
- No telemetry, external services, remote assets or paid parts.
- Keep the prefix `wdlc_` / `WDLC_` and the text domain `w3netlab-debug-log-console`.
- Escape on output, sanitize on input, and check the nonce and capability in every action.

## Things that are easy to break

- `wp-config.php` edits: a mistake takes the whole site down. Only the text
  between the BEGIN/END markers and the "PRESERVED" comments may be changed.
- Blocks written by older versions stay in users' `wp-config.php`. New code must
  still recognise, control and remove them.
- Debugging is on only while the marker file `.wdlc-debug-enabled` exists in the
  uploads storage folder. The marker also holds the start and end time, and the block
  in `wp-config.php` reads the end time without the plugin.
- The version number is in three places: the plugin header, `WDLC_VERSION`, and
  `Stable tag` in `readme.txt`.

## Checks before a pull request

`composer lint`, `composer analyse`, `npm test`, `npm run test:e2e` and `npm run plugin-check` (after `npm run env:start`, port 8896).
Never uninstall the plugin on the local site without `--skip-delete`: its folder there is
this repository, so a normal uninstall deletes the source files.

Plans and open decisions: `docs/improvement-plan.md`. Release steps: `docs/release.md`.
