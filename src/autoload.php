<?php
/**
 * Local namespace autoloader.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = __NAMESPACE__ . '\\';
		if ( 0 !== strpos( $class_name, $prefix ) ) {
			return;
		}

		$name = substr( $class_name, strlen( $prefix ) );
		if ( ! preg_match( '/^(?:[A-Za-z][A-Za-z0-9_]*\\\\)*[A-Za-z][A-Za-z0-9_]*$/D', $name ) ) {
			return;
		}

		$parts = explode( '\\', strtolower( str_replace( '_', '-', $name ) ) );
		$base  = array_pop( $parts );
		$path  = $parts ? implode( '/', $parts ) . '/' : '';
		$file  = __DIR__ . '/' . $path . 'class-' . $base . '.php';

		if ( is_file( $file ) ) {
			require $file;
		}
	}
);
