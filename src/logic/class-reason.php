<?php
/**
 * Stock movement classification.
 *
 * @package Tallyquay
 */

namespace Tallyquay\Logic;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Reason {
	public const ORDER_PLACED    = 'order_placed';
	public const ORDER_CANCELLED = 'order_cancelled';
	public const ORDER_REFUNDED  = 'order_refunded';
	public const MANUAL          = 'manual';
	public const CORRECTION      = 'correction';
	public const UNDO            = 'undo';
	public const PRODUCT_EDIT    = 'product_edit';
	public const IMPORT          = 'import';
	public const REST_API        = 'rest_api';
	public const OTHER           = 'other';

	public const ALL = array(
		self::ORDER_PLACED,
		self::ORDER_CANCELLED,
		self::ORDER_REFUNDED,
		self::MANUAL,
		self::CORRECTION,
		self::UNDO,
		self::PRODUCT_EDIT,
		self::IMPORT,
		self::REST_API,
		self::OTHER,
	);

	public const ADJUSTMENT = array( self::MANUAL, self::PRODUCT_EDIT, self::IMPORT, self::REST_API, self::OTHER );

	public static function classify( string $operation, string $source, ?string $adjustment = null ): string {
		if ( null !== $adjustment && in_array( $adjustment, self::ADJUSTMENT, true ) ) {
			return $adjustment;
		}

		if ( in_array( $operation, array( self::ORDER_PLACED, self::ORDER_CANCELLED, self::ORDER_REFUNDED, self::IMPORT ), true ) ) {
			return $operation;
		}

		if ( 'rest' === $source ) {
			return self::REST_API;
		}

		return 'admin' === $source && self::PRODUCT_EDIT === $operation ? self::PRODUCT_EDIT : self::OTHER;
	}
}
