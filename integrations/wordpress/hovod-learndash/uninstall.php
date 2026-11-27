<?php
/**
 * Remove the plugin's options. Cached tokens are transients and expire on their own.
 */
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_option( 'hovod_ld_settings' );
delete_option( 'hovod_ld_cache_gen' );
