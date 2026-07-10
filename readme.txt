=== LH GitHub Publisher ===
Contributors: petershaw
Tags: github, deployment, mcp, developer tools
Requires at least: 6.9
Tested up to: 7.0
Requires PHP: 8.4
Stable tag: 1.02
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publishes Peter's own LocalHero plugins to GitHub, and triages/contributes fixes to third-party repos via fork, propose, apply, and pull request.

== Description ==

LH GitHub Publisher covers two directions of GitHub interaction:

* **Own repos (disk canonical):** publish/update Peter's own LocalHero plugins to their GitHub repos, from the admin UI or via MCP.
* **Third-party repos (GitHub canonical):** triage issues, fork a repo, propose a change with a reviewable diff, commit it to the fork branch, and open a pull request upstream.

Full documentation, including the MCP ability reference, admin interface, hooks, and database footprint, is in `readme.md` in the plugin root.

Requires WordPress 6.9+ for the Abilities API (`wp_register_ability()`).

== Installation ==

1. Deactivate and delete the old `lh-github` plugin if present.
2. Upload and network-activate this plugin.
3. Go to Network Admin -> Settings -> LH GitHub Publisher and enter a GitHub Personal Access Token (repo scope) and your default org/user.

== Changelog ==

= 1.02 - 2026-07-10 =
* Fixed unescaped output in the admin notice renderer (now uses `printf()` with `esc_attr()`/`wp_kses_post()`).
* Switched all `wp_redirect()` calls to `wp_safe_redirect()`.
* Added a justified `phpcs:ignore` for the read-only `$_GET['saved']` display flag (the actual save is nonce-verified separately).
* Added this readme.txt for WP.org-standard plugin metadata (Plugin Check requires it independently of readme.md).
* Fixed a widespread bug present since v1.00: em dashes and arrows were stored as literal escape text instead of real Unicode characters across 10 files.
* Corrected "Requires at least" from 6.6 to 6.9 — the plugin depends on the WP Abilities API (`wp_register_ability()`), which needs 6.9+.

= 1.01 - 2026-07-10 =
* Fixed `LH_GHP_Github_Api::request()` encoding an empty PHP array body as JSON `[]` instead of `{}`, which broke `fork-repo` against GitHub's API.

= 1.00 - 2026-07-10 =
* Initial release, superseding `lh-github` v2.0.
