<p align="center"><img src="./assets/banner-1544x500.png" width="772" alt="Sōsharumedia"></p>

# Sōsharumedia (ソーシャルメディア)

WordPress plugin that shares new posts on social media through a queue: Facebook, Instagram, Threads, Bluesky, Mastodon, Misskey, X, Tumblr, TikTok, Pinterest, Reddit, Discord and Telegram.

When a post is published with **Share on social media** ticked, one job per active platform goes into the queue. The jobs are sent one after another and retried when a platform fails. Posts with a YouTube video share the YouTube thumbnail as image, other posts their featured image.

## Contents

- [Requirements](#requirements)
- [Installation and updates](#installation-and-updates)
- [Admin screen](#admin-screen)
- [Platforms](#platforms)
- [The queue](#the-queue)
- [Texts](#texts)
- [WP-CLI](#wp-cli)
- [Filters and actions](#filters-and-actions)
- [Secrets file](#secrets-file)
- [Data storage](#data-storage)
- [Updating from 1.0.x](#updating-from-10x)
- [Uninstall](#uninstall)
- [License](#license)

## Requirements

- WordPress 7.2 or newer
- PHP 8.2 or newer with the OpenSSL extension
- Optional: the Hydro Shortlinks plugin for short links

## Installation and updates

1. Download `sosharumedia.zip` from the latest [release](https://github.com/Suzu-chan1990/Sosharumedia/releases).
2. Upload it under **Plugins > Add New > Upload Plugin** and activate it.
3. Open **Sōsharumedia** in the admin menu.

Updates come from the GitHub releases of this repository and appear on the normal WordPress update screen. The check runs in the admin, during WP-Cron and in WP-CLI, never on frontend requests. A release must have a ZIP file attached whose top-level folder is `sosharumedia`.

## Admin screen

The dashboard shows a status (live, simulation, needs attention) with the success rate, up to three recommended actions, the queue with its next due job and last run, the active channels, the state of the Meta tokens and the latest jobs. Tiles lead to the sections:

| Section | Tabs |
| --- | --- |
| Channels | Overview (all switches), Meta, Microblogging, Visual, Community |
| Queue | All jobs with status filter, retry, delete |
| Settings | Editor default, WP-Cron runner, simulation mode, WP-CLI reference |
| Tools | Quick test, system information |

Switches and forms save instantly (AJAX). Stored credentials are never sent back to the browser: a password field shows "Stored" and keeps the value when it is left empty.

The menu entry keeps its slug (`admin.php?page=sosharu`), icon and position from 1.0.

## Platforms

| Platform | Needs | Sends |
| --- | --- | --- |
| Facebook | Meta app (ID, secret), login or user token | Photo post with text, or link post without image |
| Instagram | Business/creator account linked to a Facebook page | Image with caption |
| Threads | Threads app (ID, secret), login or token | Image or text post |
| Bluesky | Handle, app password | Text with link card and thumbnail |
| Mastodon | Instance URL, access token | Text with image |
| Misskey | Instance URL, access token (notes and Drive permission) | Note with image |
| X | OAuth 1.0a keys and tokens | Text (280 characters) |
| Tumblr | Blog name, OAuth 2 token | Text and link block |
| TikTok | Content Posting API token | Photo post (image from a verified domain) |
| Pinterest | Access token, board ID | Pin with image, text and link |
| Reddit | Script app, username, password, subreddit or profile | Link post |
| Discord | Webhook URL | Message with embed |
| Telegram | Bot token, chat ID | Message with link preview |

### Meta login

Enter the redirect URI shown on the Meta tab (`https://example.com/wp-admin/admin.php?page=sosharu`) as valid OAuth redirect URI in the Meta app, save app ID and secret, then click **Connect with …**. The Facebook token is renewed when it has less than 7 days left, the Threads token is refreshed the same way. A Threads token entered by hand is exchanged for a 60-day token right away.

**Check and renew** on the dashboard (or `wp sosharu check-tokens`) checks all three tokens and renews them.

## The queue

- One row per post and platform. A post is never queued twice for a platform while its row exists.
- Jobs of the same platform are spaced (0–30 seconds, depending on the platform).
- Three attempts per job: after 5, 10 and 20 minutes. Then the job is **failed** and can be retried by hand.
- A runner lock prevents two runners from sending at the same time. Jobs left in "sending" by a crashed runner are reset after 20 minutes.
- After 14 days the texts and log of finished jobs are emptied; the row stays as duplicate protection.
- **Simulation mode** marks jobs as simulated and sends nothing.

The queue is processed by one of:

- **WP-Cron runner** (Settings): every 5 minutes, up to 10 jobs. On for new installs, off for sites updated from 1.0.x.
- **WP-CLI** from a system cron job: `wp sosharu run --all`. Waits 5 seconds between jobs and 60 seconds after Instagram.
- **Run queue now** on the dashboard: one background run of up to 10 jobs.

## Texts

Each platform uses one of two default texts:

- **Long** (Facebook, Instagram, Discord, Telegram, TikTok, Pinterest, Tumblr): `Title - link`, blank line, post text (max. 2,100 characters). The first line of the post is dropped when it repeats the title.
- **Short** (Threads, Bluesky, Mastodon, Misskey, X, Reddit): title, blank line, link.

In the editor, the Sōsharumedia box has an optional text per active platform. The link is the Hydro short link when Hydro Shortlinks is active, otherwise the permalink. Jobs queued before the short link existed get it at send time.

## WP-CLI

```
wp sosharu run [--all] [--force]   # send due jobs (5 by default)
wp sosharu status                  # jobs per status, channels, mode
wp sosharu retry <id>              # queue a failed job again
wp sosharu clear pending|finished  # delete jobs
wp sosharu check-tokens            # check and renew the Meta tokens
wp sosharu secrets-template [--with-current]  # template for the secrets file
wp sosharu secrets-check           # check the secrets file
```

`--force` also sends jobs that are not due yet and ignores a held lock.

## Filters and actions

| Hook | Purpose |
| --- | --- |
| `sosharu_post_types` | Post types with the share box (default `post`) |
| `sosharu_youtube_id` | YouTube video ID of a post |
| `sosharu_post_link` | Link that is shared |
| `sosharu_image_url` | Image that is shared |
| `sosharu_texts` | The long and short default texts |
| `sosharu_graph_version` | Graph API version (default `v27.0`) |
| `sosharu_published` (action) | After a job was sent or failed: `( $result, $job )` |

The video ID comes from the theme function `jpop_get_turbo_video()` when it exists, otherwise from the first YouTube link in the post content. NicoNico posts (`_niconico_video_id`) get a Hydro short link of the NicoNico video.

## Secrets file

Without further setup, credentials are stored encrypted in the options table. To keep them out of the database entirely:

1. Create the file outside the web root, readable only by the web server user:
   ```
   wp sosharu secrets-template --with-current > /path/outside/webroot/sosharumedia-secrets.json
   chmod 600 /path/outside/webroot/sosharumedia-secrets.json
   ```
   `--with-current` fills in the credentials stored in the database. Without it, all values are empty.
2. Add to `wp-config.php`:
   ```php
   define( 'SOSHARU_SECRETS_FILE', '/path/outside/webroot/sosharumedia-secrets.json' );
   ```
3. Check it: `wp sosharu secrets-check`

The file is plain JSON:

```json
{
    "encryption_key": "base64 of 32 random bytes",
    "fb_app_secret": "",
    "ig_app_secret": "",
    "threads_app_secret": "",
    "bluesky_password": "",
    "mastodon_token": "",
    "misskey_token": "",
    "discord_webhook": "",
    "telegram_bot_token": "",
    "twitter_api_key": "",
    "twitter_api_secret": "",
    "twitter_access_token": "",
    "twitter_access_secret": "",
    "tiktok_access_token": "",
    "pinterest_access_token": "",
    "reddit_secret": "",
    "reddit_pass": "",
    "tumblr_token": ""
}
```

While the constant is defined:

- These credentials are read only from the file. The fields in the admin screen are locked. Values the file provides are deleted from the database on the next admin, cron or WP-CLI request. Values missing in the file are not used, and the admin screen lists them.
- The Facebook, Instagram and Threads access tokens stay in the database, because the plugin renews them. With `encryption_key` they are encrypted with that key (`sosharu:enc:v2:`) instead of the `wp-config.php` salts, so a database dump plus `wp-config.php` is not enough to read them.
- Changing or removing `encryption_key` makes these tokens unreadable. Connect the three accounts again afterwards.
- The plugin never writes the file. The admin screen warns when it lies inside the WordPress directory or is readable for every user.

Non-secret settings (app IDs, handles, URLs, chat ID, board ID, usernames) stay in the database.

## Data storage

- Table `{prefix}sosharu_queue` (the jobs)
- Options `sosharu_*`: switches, settings and credentials. Credentials are encrypted with AES-256-GCM; the key is derived from the salts in `wp-config.php`. Changing the salts makes stored credentials unreadable: enter them again.
- Post meta `_sosharu_share_active` and `_sosharu_override_{platform}`
- WP-Cron events `sosharu_cron_tick` and `sosharu_run_queue_event`

## Updating from 1.0.x

Everything is migrated on the first request after the update:

- `{prefix}social_queue` is renamed to `{prefix}sosharu_queue`; all jobs and the duplicate protection are kept.
- The old settings table `{prefix}sosharu_settings` is removed (its tokens were moved to the options in 1.0.1).
- Credentials keep their encryption and stay readable.
- The WP-Cron runner stays off and the Discord headline stays as it was, so nothing changes for sites that run `wp sosharu run` from a system cron job.

## Uninstall

Deleting the plugin removes the queue table, all `sosharu_*` options and transients, the post meta of the share box and the scheduled events. The Hydro short link cache (`_cached_hydro_url`) is left alone.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
