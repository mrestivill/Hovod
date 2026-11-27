<?php
/**
 * Plugin Name:       Hovod for LearnDash
 * Description:       Embed Hovod videos, including private (signed) ones, in LearnDash courses. Only users with access to the course get a playback token.
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * License:           MIT
 * Text Domain:       hovod-learndash
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HOVOD_LD_VERSION', '0.1.0' );
define( 'HOVOD_LD_OPTION', 'hovod_ld_settings' );

/* ─── Settings ───────────────────────────────────────────── */

/**
 * Plugin settings, merged with defaults.
 *
 * The API key can also be set in wp-config.php with
 * `define( 'HOVOD_API_KEY', 'hvd_…' );` so it never lands in the database.
 * The constant wins over the stored option.
 */
function hovod_ld_settings() {
	$stored   = get_option( HOVOD_LD_OPTION, array() );
	$settings = wp_parse_args(
		is_array( $stored ) ? $stored : array(),
		array(
			'api_url'        => '',
			'api_key'        => '',
			'token_ttl'      => 4 * HOUR_IN_SECONDS,
			'denied_message' => '',
		)
	);
	if ( defined( 'HOVOD_API_KEY' ) && HOVOD_API_KEY ) {
		$settings['api_key'] = HOVOD_API_KEY;
	}
	$settings['api_url']   = untrailingslashit( $settings['api_url'] );
	$settings['token_ttl'] = max( 300, min( 7 * DAY_IN_SECONDS, (int) $settings['token_ttl'] ) );
	return $settings;
}

add_action( 'admin_menu', 'hovod_ld_admin_menu' );
function hovod_ld_admin_menu() {
	add_options_page(
		__( 'Hovod', 'hovod-learndash' ),
		__( 'Hovod', 'hovod-learndash' ),
		'manage_options',
		'hovod-learndash',
		'hovod_ld_render_settings_page'
	);
}

add_action( 'admin_init', 'hovod_ld_register_settings' );
function hovod_ld_register_settings() {
	register_setting(
		'hovod_ld',
		HOVOD_LD_OPTION,
		array(
			'type'              => 'array',
			'sanitize_callback' => 'hovod_ld_sanitize_settings',
			'default'           => array(),
		)
	);
}

function hovod_ld_sanitize_settings( $input ) {
	$input    = is_array( $input ) ? $input : array();
	$previous = get_option( HOVOD_LD_OPTION, array() );
	$output   = array(
		'api_url'        => esc_url_raw( trim( (string) ( $input['api_url'] ?? '' ) ), array( 'https', 'http' ) ),
		'token_ttl'      => max( 300, min( 7 * DAY_IN_SECONDS, (int) ( $input['token_ttl'] ?? 4 * HOUR_IN_SECONDS ) ) ),
		'denied_message' => sanitize_textarea_field( (string) ( $input['denied_message'] ?? '' ) ),
	);
	// An empty password field means "keep the current key".
	$key                 = trim( (string) ( $input['api_key'] ?? '' ) );
	$output['api_key']   = '' !== $key ? sanitize_text_field( $key ) : (string) ( $previous['api_key'] ?? '' );
	hovod_ld_flush_token_cache();
	return $output;
}

function hovod_ld_render_settings_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	$s          = hovod_ld_settings();
	$key_in_cfg = defined( 'HOVOD_API_KEY' ) && HOVOD_API_KEY;
	$test       = null;

	if ( isset( $_POST['hovod_ld_test'] ) && check_admin_referer( 'hovod_ld_test' ) ) {
		$asset_id = sanitize_text_field( wp_unslash( $_POST['hovod_ld_test_asset'] ?? '' ) );
		$test     = hovod_ld_fetch_token( $asset_id, false );
	}
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'Hovod for LearnDash', 'hovod-learndash' ); ?></h1>
		<form method="post" action="options.php">
			<?php settings_fields( 'hovod_ld' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="hovod_ld_api_url"><?php esc_html_e( 'Hovod URL', 'hovod-learndash' ); ?></label></th>
					<td>
						<input type="url" class="regular-text" id="hovod_ld_api_url" name="<?php echo esc_attr( HOVOD_LD_OPTION ); ?>[api_url]" value="<?php echo esc_attr( $s['api_url'] ); ?>" placeholder="https://video.example.com" required>
						<p class="description"><?php esc_html_e( 'Base URL of your Hovod instance (the dashboard / API address).', 'hovod-learndash' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hovod_ld_api_key"><?php esc_html_e( 'API key', 'hovod-learndash' ); ?></label></th>
					<td>
						<?php if ( $key_in_cfg ) : ?>
							<p><?php esc_html_e( 'Set in wp-config.php (HOVOD_API_KEY).', 'hovod-learndash' ); ?></p>
						<?php else : ?>
							<input type="password" class="regular-text" id="hovod_ld_api_key" name="<?php echo esc_attr( HOVOD_LD_OPTION ); ?>[api_key]" value="" autocomplete="new-password" placeholder="<?php echo $s['api_key'] ? esc_attr__( '•••••••• (saved — leave empty to keep)', 'hovod-learndash' ) : 'hvd_…'; ?>">
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Create a key with the "read" scope only in Hovod → API keys. It can mint viewer tokens and nothing else.', 'hovod-learndash' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hovod_ld_token_ttl"><?php esc_html_e( 'Token lifetime (seconds)', 'hovod-learndash' ); ?></label></th>
					<td>
						<input type="number" min="300" max="604800" step="60" id="hovod_ld_token_ttl" name="<?php echo esc_attr( HOVOD_LD_OPTION ); ?>[token_ttl]" value="<?php echo esc_attr( (string) $s['token_ttl'] ); ?>">
						<p class="description"><?php esc_html_e( 'How long a page load can keep playing. Long enough for your longest lesson; short enough that a copied link soon stops working. Default 14400 (4 h).', 'hovod-learndash' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hovod_ld_denied_message"><?php esc_html_e( 'Message for users without access', 'hovod-learndash' ); ?></label></th>
					<td>
						<textarea class="large-text" rows="2" id="hovod_ld_denied_message" name="<?php echo esc_attr( HOVOD_LD_OPTION ); ?>[denied_message]"><?php echo esc_textarea( $s['denied_message'] ); ?></textarea>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>

		<h2><?php esc_html_e( 'Test the connection', 'hovod-learndash' ); ?></h2>
		<form method="post">
			<?php wp_nonce_field( 'hovod_ld_test' ); ?>
			<input type="text" class="regular-text" name="hovod_ld_test_asset" placeholder="<?php esc_attr_e( 'Asset id (12 characters)', 'hovod-learndash' ); ?>" required>
			<?php submit_button( __( 'Mint a test token', 'hovod-learndash' ), 'secondary', 'hovod_ld_test', false ); ?>
		</form>
		<?php if ( is_wp_error( $test ) ) : ?>
			<div class="notice notice-error inline"><p><?php echo esc_html( $test->get_error_message() ); ?></p></div>
		<?php elseif ( is_array( $test ) ) : ?>
			<div class="notice notice-success inline">
				<p><?php esc_html_e( 'Token minted. Preview:', 'hovod-learndash' ); ?></p>
				<?php echo hovod_ld_iframe( $test['embedUrl'], __( 'Test video', 'hovod-learndash' ), '16/9' ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
			</div>
		<?php endif; ?>

		<h2><?php esc_html_e( 'Usage', 'hovod-learndash' ); ?></h2>
		<p><code>[hovod_video id="ASSET_ID"]</code> — <?php esc_html_e( 'in a course, lesson, topic or quiz.', 'hovod-learndash' ); ?></p>
		<p><code>[hovod_video id="ASSET_ID" course_id="123" title="Intro" aspect="4/3"]</code> — <?php esc_html_e( 'course_id is required on pages that do not belong to a course.', 'hovod-learndash' ); ?></p>
	</div>
	<?php
}

/* ─── Access control ─────────────────────────────────────── */

/**
 * Whether $user_id may watch $asset_id on $post_id.
 *
 * - editors of the post and site admins always can (previewing a lesson);
 * - otherwise the user must be logged in and have access to the course the
 *   post belongs to (or to `course_id` when the shortcode names one).
 *
 * LearnDash already hides the content of drip-fed / not-yet-unlocked lessons, so
 * the shortcode never renders there. Override with the `hovod_ld_can_view` filter.
 */
function hovod_ld_user_can_view( $asset_id, $post_id, $user_id, $course_id = 0 ) {
	$allowed = false;

	if ( $user_id && ( user_can( $user_id, 'manage_options' ) || ( $post_id && user_can( $user_id, 'edit_post', $post_id ) ) ) ) {
		$allowed = true;
	} elseif ( $user_id && function_exists( 'sfwd_lms_has_access' ) ) {
		if ( ! $course_id && $post_id && function_exists( 'learndash_get_course_id' ) ) {
			$course_id = (int) learndash_get_course_id( $post_id );
		}
		if ( $course_id ) {
			$allowed = (bool) sfwd_lms_has_access( $course_id, $user_id );
		}
	}

	/**
	 * Filter the access decision.
	 *
	 * @param bool   $allowed   Decision so far.
	 * @param string $asset_id  Hovod asset id.
	 * @param int    $post_id   Post the shortcode is rendered in (0 outside the loop).
	 * @param int    $user_id   Current user (0 when logged out).
	 * @param int    $course_id Course checked (0 when none could be found).
	 */
	return (bool) apply_filters( 'hovod_ld_can_view', $allowed, $asset_id, $post_id, $user_id, (int) $course_id );
}

/* ─── Token client ───────────────────────────────────────── */

function hovod_ld_valid_asset_id( $asset_id ) {
	return is_string( $asset_id ) && 1 === preg_match( '/^[A-Za-z0-9_-]{6,64}$/', $asset_id );
}

function hovod_ld_cache_key( $asset_id ) {
	$s = hovod_ld_settings();
	return 'hovod_ld_tok_' . md5( $s['api_url'] . '|' . $asset_id . '|' . get_option( 'hovod_ld_cache_gen', 0 ) );
}

/** Invalidate every cached token (settings changed). */
function hovod_ld_flush_token_cache() {
	update_option( 'hovod_ld_cache_gen', time(), false );
}

/**
 * Mint (or reuse) a playback token for $asset_id through
 * `POST /v1/assets/:id/playback-tokens`.
 *
 * Tokens are not tied to a user, so one is cached per asset and reused while
 * more than half of its lifetime is left — every viewer keeps at least
 * token_ttl / 2 of playback time, and Hovod is called at most twice per
 * lifetime per video instead of on every page view.
 *
 * @return array{embedUrl:string,expiresAt:int}|WP_Error
 */
function hovod_ld_fetch_token( $asset_id, $use_cache = true ) {
	$s = hovod_ld_settings();
	if ( ! $s['api_url'] || ! $s['api_key'] ) {
		return new WP_Error( 'hovod_not_configured', __( 'Hovod is not configured: set the URL and API key under Settings → Hovod.', 'hovod-learndash' ) );
	}
	if ( ! hovod_ld_valid_asset_id( $asset_id ) ) {
		return new WP_Error( 'hovod_bad_id', __( 'Invalid Hovod asset id.', 'hovod-learndash' ) );
	}

	$cache_key = hovod_ld_cache_key( $asset_id );
	if ( $use_cache ) {
		$cached = get_transient( $cache_key );
		if ( is_array( $cached ) && ( $cached['expiresAt'] - time() ) > $s['token_ttl'] / 2 ) {
			return $cached;
		}
	}

	$response = wp_remote_post(
		$s['api_url'] . '/v1/assets/' . rawurlencode( $asset_id ) . '/playback-tokens',
		array(
			'timeout' => 8,
			'headers' => array(
				'X-API-Key'    => $s['api_key'],
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => wp_json_encode( array( 'expiresIn' => $s['token_ttl'] ) ),
		)
	);
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'hovod_unreachable', sprintf( /* translators: %s: error */ __( 'Hovod is unreachable: %s', 'hovod-learndash' ), $response->get_error_message() ) );
	}

	$status = (int) wp_remote_retrieve_response_code( $response );
	$body   = json_decode( wp_remote_retrieve_body( $response ), true );
	if ( 201 !== $status || empty( $body['data']['embedUrl'] ) ) {
		$reason = is_array( $body ) && ! empty( $body['error'] ) ? $body['error'] : 'HTTP ' . $status;
		return new WP_Error( 'hovod_api_error', sprintf( /* translators: 1: HTTP status, 2: reason */ __( 'Hovod refused the token request (%1$d): %2$s', 'hovod-learndash' ), $status, $reason ) );
	}

	$expires = strtotime( (string) ( $body['data']['expiresAt'] ?? '' ) );
	$result  = array(
		'embedUrl'  => (string) $body['data']['embedUrl'],
		'expiresAt' => $expires ? $expires : time() + $s['token_ttl'],
	);
	set_transient( $cache_key, $result, max( 60, (int) ( $s['token_ttl'] / 2 ) ) );
	return $result;
}

/* ─── Shortcode ──────────────────────────────────────────── */

function hovod_ld_iframe( $embed_url, $title, $aspect ) {
	return sprintf(
		'<div class="hovod-video" style="position:relative;width:100%%;aspect-ratio:%1$s;background:#000;border-radius:8px;overflow:hidden">'
		. '<iframe src="%2$s" title="%3$s" style="position:absolute;inset:0;width:100%%;height:100%%;border:0" '
		. 'allow="autoplay; fullscreen; picture-in-picture" allowfullscreen loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe></div>',
		esc_attr( $aspect ),
		esc_url( $embed_url ),
		esc_attr( $title )
	);
}

function hovod_ld_notice( $message ) {
	return '<div class="hovod-video-locked" style="padding:24px;border:1px solid #e5e7eb;border-radius:8px;text-align:center">' . esc_html( $message ) . '</div>';
}

add_shortcode( 'hovod_video', 'hovod_ld_shortcode' );
function hovod_ld_shortcode( $atts ) {
	$atts = shortcode_atts(
		array(
			'id'        => '',
			'course_id' => 0,
			'title'     => __( 'Video', 'hovod-learndash' ),
			'aspect'    => '16/9',
		),
		$atts,
		'hovod_video'
	);

	$asset_id = trim( (string) $atts['id'] );
	$aspect   = preg_match( '#^\d{1,2}/\d{1,2}$#', (string) $atts['aspect'] ) ? $atts['aspect'] : '16/9';
	$post_id  = (int) get_the_ID();
	$user_id  = get_current_user_id();
	$editor   = $post_id ? current_user_can( 'edit_post', $post_id ) : current_user_can( 'manage_options' );

	if ( ! hovod_ld_user_can_view( $asset_id, $post_id, $user_id, (int) $atts['course_id'] ) ) {
		$s = hovod_ld_settings();
		if ( $s['denied_message'] ) {
			return hovod_ld_notice( $s['denied_message'] );
		}
		return hovod_ld_notice(
			$user_id
				? __( 'Enroll in this course to watch this video.', 'hovod-learndash' )
				: __( 'Log in and enroll in this course to watch this video.', 'hovod-learndash' )
		);
	}

	$token = hovod_ld_fetch_token( $asset_id );
	if ( is_wp_error( $token ) ) {
		// Students get a generic message; editors see why.
		return hovod_ld_notice( $editor ? $token->get_error_message() : __( 'This video is unavailable right now.', 'hovod-learndash' ) );
	}

	// The HTML now carries a bearer token: keep it out of full-page caches
	// (respected by WP Super Cache, W3 Total Cache, WP Rocket, LiteSpeed…).
	if ( ! defined( 'DONOTCACHEPAGE' ) ) {
		define( 'DONOTCACHEPAGE', true );
	}

	return hovod_ld_iframe( $token['embedUrl'], (string) $atts['title'], $aspect );
}
