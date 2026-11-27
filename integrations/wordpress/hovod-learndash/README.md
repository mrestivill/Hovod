# Hovod for LearnDash

A WordPress plugin that embeds Hovod videos in LearnDash courses, including **private (signed) videos**. Only users who have access to the course get a playback token; everyone else sees a "enroll to watch" message.

## How it works

1. A lesson contains `[hovod_video id="ASSET_ID"]`.
2. When the page renders, the plugin checks the current user's access to the lesson's course (`sfwd_lms_has_access`). Admins and editors of the post always pass, so they can preview it.
3. If access is granted, WordPress calls `POST /v1/assets/:id/playback-tokens` on your Hovod instance with a **read-scoped API key** and gets back a token-bearing `embedUrl`.
4. The page renders the Hovod player in an `<iframe>` pointing at that URL. The player passes the token on to the playlist requests itself.

The API key never reaches the browser. Tokens are not tied to a user, so the plugin caches one per video and reuses it while more than half of its lifetime is left. Every viewer gets at least `token_ttl / 2` of playback, and Hovod is called at most twice per token lifetime per video.

LearnDash already hides the content of drip-fed or locked lessons, so the shortcode never renders there.

## Setup

**On Hovod**

1. Switch each video to private: open the video, then *Playback access*, then **Signed**. You can also use `PATCH /v1/assets/:id { "playbackPolicy": "signed" }`.
2. Create an API key with only the **read** scope under *API keys*.
3. Allow your WordPress site to iframe the player. In Hovod's `.env`:
   ```
   EMBED_FRAME_ANCESTORS="'self' https://learn.example.com"
   ```
   The default `*` also works, but restricting it is better.

**On WordPress**

1. Copy `hovod-learndash/` to `wp-content/plugins/` (or zip it and upload it), then activate it.
2. Open *Settings → Hovod* and fill in:
   - **Hovod URL**: e.g. `https://video.example.com`
   - **API key**: the read-scoped key. To keep it out of the database, put `define( 'HOVOD_API_KEY', 'hvd_…' );` in `wp-config.php` instead.
   - **Token lifetime**: default 4 h. Pick something longer than your longest lesson.
3. Paste an asset id into *Test the connection* to confirm that a token is minted and the video plays.

## Shortcode

| Attribute | Default | Description |
|-----------|---------|-------------|
| `id` | *(required)* | Hovod **asset id**, the 12-character id in the dashboard URL, not the playback id |
| `course_id` | course of the current post | Required on pages outside a course (e.g. a landing page reserved for students) |
| `title` | `Video` | iframe title, used for accessibility |
| `aspect` | `16/9` | e.g. `4/3`, `9/16` |

```
[hovod_video id="aB3dE5fG7hJ9"]
[hovod_video id="aB3dE5fG7hJ9" course_id="42" title="Welcome" aspect="9/16"]
```

## Customising access

```php
// Example: also let members of a given LearnDash group watch it.
add_filter( 'hovod_ld_can_view', function ( $allowed, $asset_id, $post_id, $user_id, $course_id ) {
    if ( ! $allowed && $user_id && function_exists( 'learndash_is_user_in_group' ) ) {
        return learndash_is_user_in_group( $user_id, 123 );
    }
    return $allowed;
}, 10, 5 );
```

## Notes and limits

- **Page caching**: a page that shows a video contains a bearer token, so the plugin sets `DONOTCACHEPAGE`. WP Super Cache, W3 Total Cache, WP Rocket and LiteSpeed respect it. If you use a CDN or proxy cache (Cloudflare APO, Varnish), exclude logged-in users, which is usually the default.
- **Sharing**: anyone who copies the iframe URL can play that video until the token expires. Keep the lifetime short. Rotating `PLAYBACK_TOKEN_SECRET` on Hovod invalidates every token at once.
- **LearnDash Video Progression** (auto-complete a lesson when the video ends) is not supported yet. It needs the Hovod player to emit `postMessage` events.
- Public videos work too: the token is simply ignored.
