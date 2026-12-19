=== Sōsharumedia ===
Contributors: saguya
Tags: social media, auto post, bluesky, mastodon, threads
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 1.1.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Shares new posts automatically on Facebook, Instagram, Threads, Bluesky, Mastodon, Misskey, X, Discord, Telegram, TikTok, Pinterest, Reddit and Tumblr.

== Description ==

Sōsharumedia (ソーシャルメディア) shares your posts on social media through a queue. When a post is published with "Share on social media" ticked, one job per active platform is added to the queue. The jobs are sent one after another, with a short pause between two jobs of the same platform, and retried when a platform is not reachable.

It was built for video sites: when a post contains a YouTube video, the YouTube thumbnail is shared as the image. Otherwise the featured image is used.

= Platforms =

* Facebook pages, Instagram (business and creator accounts) and Threads, with Meta login and automatic token renewal
* Bluesky (link card with image), Mastodon and Misskey (with image), X, Tumblr
* TikTok (photo post) and Pinterest (pin)
* Reddit (link post), Discord (webhook) and Telegram (bot)

= Features =

* Queue with duplicate protection: a post is never sent twice to the same platform
* Three attempts per job (after 5, 10 and 20 minutes), error message per job, manual retry
* Own text per platform and post (optional), otherwise a long text (title, link, post text) or a short text (title, link), depending on the platform
* Scheduled posts are shared when they go live
* Simulation mode: everything runs, nothing is posted
* Quick test: send a test message to one platform
* Queue runner via WP-Cron (every 5 minutes) or WP-CLI from a system cron job
* Optional: short links from the Hydro Shortlinks plugin
* Dashboard with status, recommendations, queue, token check and instant-saving switches

= Security =

All credentials are stored encrypted (AES-256-GCM), bound to the salts in wp-config.php. Password fields are never sent back to the browser. Tokens, passwords and other secrets are removed from the queue log.

Optionally, credentials can be kept out of the database entirely: with `SOSHARU_SECRETS_FILE` in wp-config.php, app secrets, passwords, API keys, the Discord webhook and the Telegram bot token are read only from a JSON file outside the web root (see FAQ).

= WP-CLI =

* `wp sosharu run [--all] [--force]` – send due jobs (5 seconds pause between jobs, 60 seconds after Instagram)
* `wp sosharu status` – queue and channels
* `wp sosharu retry <id>` – try a failed job again
* `wp sosharu clear pending|finished` – delete jobs
* `wp sosharu check-tokens` – check and renew the Meta tokens
* `wp sosharu secrets-template [--with-current]` – template for the secrets file
* `wp sosharu secrets-check` – check the secrets file

== External services ==

This plugin sends your posts to the social networks you switch on. Nothing is sent before you enter credentials for a platform and switch it on. Each platform receives only what is needed for the post: the text (post title, link and, for some platforms, the post text or the text you entered for that platform), the link to the post and, where the platform shows images, the URL or the file of the image. No visitor data is sent to any service.

Requests are made when a queued job is sent (WP-Cron, WP-CLI or the "Run queue now" button), when you send a quick test, when you connect or check an account, and when a token is renewed.

= Meta: Facebook, Instagram, Threads =

* Facebook: `graph.facebook.com` and the login dialog on `www.facebook.com`. Sends the post text, the image URL or the link to your Facebook page; reads the pages of your account; exchanges and renews access tokens with your app ID and app secret.
* Instagram: `graph.facebook.com`. Sends the image URL and the caption to your Instagram business account.
* Threads: `graph.threads.net` and the login dialog on `threads.net`. Sends the text and the image URL; exchanges and renews access tokens.
* Meta Terms: https://www.facebook.com/terms.php – Meta Platform Terms: https://developers.facebook.com/terms/ – Privacy Policy: https://www.facebook.com/privacy/policy/
* Instagram Terms of Use: https://help.instagram.com/581066165581870 – Threads Terms of Use: https://help.instagram.com/769983657850450 – Threads Privacy Policy: https://help.instagram.com/515230437301944

= Bluesky =

`bsky.social`. Logs in with your handle and app password, uploads the image and creates the post with a link card.
Terms: https://bsky.social/about/support/tos – Privacy: https://bsky.social/about/support/privacy-policy

= Mastodon =

The instance you enter (for example `mastodon.social`). Uploads the image and creates the post with your access token. The terms and the privacy policy of that instance apply; you find them on the instance's "About" page.

= Misskey =

The instance you enter (for example `misskey.io`). Uploads the image to the Drive of your account and creates the note (title, link and post text) with your access token. The terms and the privacy policy of that instance apply; you find them on the instance's "About" page.

= X (Twitter) =

`api.twitter.com`. Creates the post (max. 280 characters) with your OAuth 1.0a keys.
Terms: https://x.com/en/tos – Privacy: https://x.com/en/privacy – Developer Agreement: https://developer.x.com/en/developer-terms/agreement-and-policy

= Tumblr =

`api.tumblr.com`. Creates a post with the text and a link block with your OAuth 2 token.
Terms: https://www.tumblr.com/policy/en/terms-of-service – Privacy: https://www.tumblr.com/privacy/en

= TikTok =

`open.tiktokapis.com`. Creates a photo post from the image URL with your access token. TikTok downloads the image itself and only accepts images from a domain you verified.
Terms: https://www.tiktok.com/legal/page/global/terms-of-service/en – Developer Terms: https://www.tiktok.com/legal/page/global/tik-tok-developer-terms-of-service/en – Privacy: https://www.tiktok.com/legal/page/global/privacy-policy/en

= Pinterest =

`api.pinterest.com`. Creates a pin with the image URL, the text and the link on the board you enter.
Terms: https://policy.pinterest.com/en/terms-of-service – Developer Guidelines: https://policy.pinterest.com/en/developer-guidelines – Privacy: https://policy.pinterest.com/en/privacy-policy

= Reddit =

`www.reddit.com` (login of your script app with your username and password) and `oauth.reddit.com` (link post with title and link in the subreddit or profile you enter).
User Agreement: https://redditinc.com/policies/user-agreement – Data API Terms: https://redditinc.com/policies/data-api-terms – Privacy: https://www.reddit.com/policies/privacy-policy

= Discord =

The webhook URL you enter (`discord.com`). Sends a message with an embed (title, text, link).
Terms: https://discord.com/terms – Privacy: https://discord.com/privacy

= Telegram =

`api.telegram.org`. Sends the text to the chat you enter with your bot token.
Terms: https://telegram.org/tos – Bot Developer Terms: https://telegram.org/tos/bot-developers – Privacy: https://telegram.org/privacy

= YouTube thumbnails =

For posts with a YouTube video, the plugin checks whether the large thumbnail exists on `i.ytimg.com` and downloads it for Bluesky and Mastodon. Only the video ID is part of the request.
YouTube Terms: https://www.youtube.com/t/terms – Google Privacy Policy: https://policies.google.com/privacy

== Installation ==

1. Upload the plugin and activate it.
2. Open **Sōsharumedia > Channels**, enter the credentials of a platform, save and switch it on.
3. For Facebook, Instagram and Threads: enter the redirect URI shown on the Meta tab in your Meta app, save the app ID and secret, then click "Connect".
4. Publish a post with "Share on social media" ticked.

New installs process the queue with WP-Cron every 5 minutes. On busy sites, switch that off under **Settings** and run `wp sosharu run` from a system cron job instead.

== Frequently Asked Questions ==

= Why was my post not shared? =

Open **Queue**. Every job shows its status and the last message of the platform. A job is tried three times; after that it is marked as failed and can be retried by hand.

= A post was shared on some platforms only. =

Each platform has its own job. Instagram, TikTok and Pinterest need an image: the YouTube thumbnail or the featured image.

= Will editing a published post share it again? =

No. A post is never queued twice for the same platform while its job exists. Only when you delete finished jobs can a post be shared again.

= Where does the video come from? =

From the first YouTube link in the post content. Themes and plugins can provide the video ID with the `sosharu_youtube_id` filter.

= Which post types are shared? =

Posts. Use the `sosharu_post_types` filter to add custom post types.

= Can I change the texts? =

In the editor, per platform and post. The default texts can be changed with the `sosharu_texts` filter, the shared link with `sosharu_post_link` and the image with `sosharu_image_url`.

= Is the queue processed when nobody visits the site? =

WP-Cron needs visits. For reliable timing use a system cron job: `wp sosharu run --all`.

= Can I keep the credentials out of the database? =

Yes. Create the file with `wp sosharu secrets-template --with-current > /path/outside/webroot/sosharumedia-secrets.json` (it contains the stored credentials and a new encryption key), make it readable only for the web server user and add to wp-config.php:

`define( 'SOSHARU_SECRETS_FILE', '/path/outside/webroot/sosharumedia-secrets.json' );`

From then on, all fixed credentials are read only from the file, the copies in the database are removed and the fields in the admin screen are locked. The plugin never writes the file. The access tokens of Facebook, Instagram and Threads are renewed by the plugin and stay in the database; with `encryption_key` in the file they are encrypted with that key instead of the wp-config.php salts. Changing or removing the key makes these tokens unreadable: connect the three accounts again. `wp sosharu secrets-check` shows missing values and warns when the file lies inside the WordPress directory or can be read by every user.

= What happens to my credentials when I uninstall the plugin? =

Uninstalling (deleting) the plugin removes the queue table, all settings and credentials, and the share settings of your posts.

== Changelog ==

= 1.1.3 =
* Changed: Misskey gets the long text automatically (title, link and post text, like Facebook and Instagram). The editor field stays empty and is only used when you enter your own text.

= 1.1.2 =
* New: Misskey (any instance): note with image, own text per post, works with the secrets file.

= 1.1.1 =
* New: optional secrets file outside the database (`SOSHARU_SECRETS_FILE`): fixed credentials are read only from the file and removed from the database; the Meta tokens are encrypted with the key from the file.
* New: WP-CLI `secrets-template` and `secrets-check`; status and warnings in the admin screen.
* Changed: Meta Graph API v27.0 (v18.0 expired on January 26, 2026).
* Changed: credentials are never stored unencrypted: without AES-256-GCM, or if encryption fails, saving is refused (fail closed). Credentials left in plain text by 1.0.x (Discord webhook, Telegram bot token) are encrypted automatically.
* Changed: minimum PHP version is 8.2.

= 1.1.0 =
* New: admin screen rebuilt as a dashboard with status, recommendations, metrics, channel overview, token check, recent activity and section tiles; all settings save instantly.
* New: queue page with status filter, paging, retry and delete per job.
* New: WP-Cron runner every 5 minutes (switchable; on for new installs, off for existing sites).
* New: Reddit and Tumblr are actually sent (they were listed before, but never posted).
* New: quick test can use a post for link and image; "Remove credentials" per platform; Facebook page list with reload.
* New: WP-CLI `status`, `retry`, `clear`, `check-tokens`.
* New: filters `sosharu_post_types`, `sosharu_youtube_id`, `sosharu_post_link`, `sosharu_image_url`, `sosharu_texts`, action `sosharu_published`.
* New: own Discord headline; YouTube video found in the post content when no theme function provides it.
* Fixed: Pinterest pins and TikTok photo posts used outdated request formats.
* Fixed: Mastodon image upload no longer needs the cURL extension (WordPress HTTP API).
* Fixed: Bluesky posts longer than 300 characters were rejected.
* Fixed: a runner lock could be taken twice at the same moment.
* Fixed: backslashes in per-platform texts were removed when saving.
* Changed: all texts are translatable (English, German included).
* Changed: the queue table is now `{prefix}sosharu_queue` (renamed automatically), the old settings table is removed.
* Changed: Discord webhook and Telegram bot token are stored encrypted like all other credentials.
* Changed: inline scripts and styles moved into files; settings are no longer saved through options.php.

= 1.0.2 =
* Fixed: Facebook/Threads tokens refreshed by the publisher were stored in the wrong place.

== Upgrade Notice ==

= 1.1.3 =
Misskey posts the full text automatically.

= 1.1.2 =
New channel: Misskey.

= 1.1.1 =
Optional secrets file outside the database. Nothing changes until SOSHARU_SECRETS_FILE is defined.

= 1.1.0 =
New admin screen. Existing settings, credentials and the queue are kept; the queue table is renamed automatically.
