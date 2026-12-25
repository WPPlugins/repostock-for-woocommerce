<?php
/**
 * Removes the plugin's own data. Stock is never touched.
 *
 * @package Repostock
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

delete_metadata( 'user', 0, 'repostock_per_page', '', true );
delete_transient( 'repostock_dashboard' );
