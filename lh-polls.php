<?php
/**
 * Plugin Name: LH Polls
 * Plugin URI:  https://shawfactor.com/plugins/lh-polls
 * Description: Simple polls for LocalHero. Options and votes in custom tables, optional comments via wp_comments.
 * Version:     1.0.5
 * Author:      Peter Shaw
 * Author URI:  https://shawfactor.com
 * License:     GPL-2.0+
 * Text Domain: lh-polls
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LH_POLLS_VERSION', '1.0.5' );
define( 'LH_POLLS_FILE',    __FILE__ );
define( 'LH_POLLS_DIR',     plugin_dir_path( __FILE__ ) );
define( 'LH_POLLS_URL',     plugin_dir_url( __FILE__ ) );

require_once LH_POLLS_DIR . 'includes/class-lh-polls-db.php';
require_once LH_POLLS_DIR . 'includes/class-lh-polls-post-types.php';
require_once LH_POLLS_DIR . 'includes/class-lh-polls-comments.php';
require_once LH_POLLS_DIR . 'includes/class-lh-polls-block.php';

function lh_polls() {
	LH_Polls_DB::instance();
	LH_Polls_Post_Types::instance();
	LH_Polls_Comments::instance();
	LH_Polls_Block::instance();
}
add_action( 'plugins_loaded', 'lh_polls' );

// On network activation, create tables for all existing sites.
register_activation_hook( __FILE__, 'lh_polls_network_activate' );

function lh_polls_network_activate( $network_wide ) {
	if ( ! $network_wide || ! is_multisite() ) {
		LH_Polls_DB::install();
		return;
	}
	$sites = get_sites( array( 'fields' => 'ids', 'number' => 0 ) );
	foreach ( $sites as $site_id ) {
		switch_to_blog( $site_id );
		LH_Polls_DB::install();
		restore_current_blog();
	}
}
