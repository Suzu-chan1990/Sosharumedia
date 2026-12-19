# Changelog

All notable changes to this project are documented in this file.

## [1.1.3]

### Changed
- Misskey uses the long text automatically (title, link, post text), like Facebook and Instagram. The per-post field in the editor stays empty and only replaces the text when you fill it in.

## [1.1.2]

### Added
- **Misskey** (any instance): note with the image (uploaded to the Drive of the account), short text like Mastodon, own text per post, `misskey_token` in the secrets file.

## [1.1.1]

### Added
- **Secrets file** (`SOSHARU_SECRETS_FILE` in wp-config.php): app secrets, passwords, API keys, Discord webhook and Telegram bot token are read only from a JSON file outside the web root and removed from the database. The admin fields are locked while the file is used.
- `encryption_key` in the file encrypts the Facebook, Instagram and Threads tokens (which stay in the database because they are renewed) instead of the wp-config.php salts.
- WP-CLI: `wp sosharu secrets-template [--with-current]` and `wp sosharu secrets-check`.
- Status of the secrets file in Settings and System, warnings on the dashboard (file not readable, invalid key, file inside WordPress, readable for every user, credentials left in the database).

### Changed
- Meta Graph API **v27.0** (the old default v18.0 expired on January 26, 2026). Filter `sosharu_graph_version` still works.
- **Fail closed**: credentials are never stored unencrypted. Without AES-256-GCM, or when encryption fails, saving is refused with an error and the Meta login stores nothing. Credentials left in plain text by 1.0.x (Discord webhook, Telegram bot token) are encrypted automatically; the dashboard warns while any credential is unencrypted.
- Minimum PHP version is 8.2.

## [1.1.0]

### Added
- **New admin screen**: dashboard with status, success rate, recommended actions, queue card, metrics, channel overview, Meta token check, recent activity and section tiles. Switches and forms save instantly.
- **Queue page** with status filter, paging, retry and delete per job.
- **WP-CLI**: `wp sosharu status`, `retry <id>`, `clear pending|finished`, `check-tokens`.
- **WP-Cron runner** every 5 minutes (switchable). On for new installs, off for sites updated from 1.0.x.
- **Reddit and Tumblr** are sent. Both were listed in 1.0.x but never posted.
- **Quick test** can use a post for link and image.
- **Remove credentials** per platform, Facebook page list with reload, redirect URI with copy button.
- **Discord headline** can be changed (sites updated from 1.0.x keep their text).
- YouTube video is taken from the post content when no theme function provides it.
- Filters `sosharu_post_types`, `sosharu_youtube_id`, `sosharu_post_link`, `sosharu_image_url`, `sosharu_texts`, `sosharu_graph_version`, action `sosharu_published`.
- German translation.

### Fixed
- Pinterest pins and TikTok photo posts used outdated request formats.
- Bluesky posts with more than 300 characters were rejected.
- Mastodon image upload used cURL directly; it now uses the WordPress HTTP API.
- The runner lock could be taken by two runners at the same moment.
- Backslashes in per-platform texts were removed when saving.

### Changed
- Queue table renamed from `{prefix}social_queue` to `{prefix}sosharu_queue` (automatic).
- Old settings table `{prefix}sosharu_settings` removed (automatic).
- Discord webhook and Telegram bot token are stored encrypted.
- One queue runner for WP-CLI, WP-Cron and the admin button.
- Inline scripts and styles moved to `css/` and `js/`; settings are saved through AJAX instead of options.php.
- Hydro Shortlinks and the theme are optional; no error notice when Hydro is missing.
- `uninstall.php` removes table, options, post meta and events.

## [1.0.2]

### Fixed
- Facebook and Threads tokens refreshed by the publisher were stored in the settings table instead of the options.
