<?php
/**
 * Remove Tallyquay settings and optionally the ledger.
 *
 * @package Tallyquay
 */

( defined( 'WP_UNINSTALL_PLUGIN' ) && defined( 'ABSPATH' ) ) || exit;

require_once __DIR__ . '/src/autoload.php';

Tallyquay\Lifecycle::uninstall();
