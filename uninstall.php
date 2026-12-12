<?php
/**
 * Remove Tallyquay settings and optionally the ledger.
 *
 * @package Tallyquay
 */

( defined( 'WP_UNINSTALL_PLUGIN' ) && defined( 'ABSPATH' ) ) || exit;

require_once __DIR__ . '/src/autoload.php';

Tallyquay\Lifecycle::uninstall();

// User metadata is installation-wide, including on multisite.
global $wpdb;
delete_metadata( 'user', 0, 'tallyquay_support', '', true );
if ( $wpdb->last_error ) {
	wp_die( esc_html__( 'Tallyquay could not delete support preferences. Check the database permissions and retry uninstalling.', 'tallyquay' ), '', array( 'response' => 500 ) );
}
