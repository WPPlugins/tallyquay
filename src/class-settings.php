<?php
/**
 * Plugin options and defaults.
 *
 * @package Tallyquay
 */

namespace Tallyquay;

use Tallyquay\Logic\Quantity;

defined( 'ABSPATH' ) || exit;

final class Settings {
	public const OPTION = 'tallyquay_settings';

	public static function get(): array {
		return wp_parse_args(
			(array) get_option( self::OPTION, array() ),
			array(
				'lead_days'        => 14,
				'buffer_days'      => 7,
				'low_threshold'    => '',
				'retention_months' => 0,
				'delete_data'      => false,
			)
		);
	}

	public static function low_threshold( array $settings ): float {
		return max(
			0.0,
			(float) ( '' === $settings['low_threshold'] ? get_option( 'woocommerce_notify_low_stock_amount', 2 ) : $settings['low_threshold'] )
		);
	}

	public static function parse( array $fields ): ?array {
		if ( self::errors( $fields ) ) {
			return null;
		}
		$months = 'custom' === $fields['retention_months'] ? $fields['custom_months'] : $fields['retention_months'];
		return array(
			'lead_days'        => (int) $fields['lead_days'],
			'buffer_days'      => (int) $fields['buffer_days'],
			'low_threshold'    => '' === $fields['low_threshold'] ? '' : Quantity::format( Quantity::parse( $fields['low_threshold'] ) ),
			'retention_months' => (int) $months,
			'delete_data'      => '1' === $fields['delete_data'],
		);
	}

	public static function errors( array $fields ): array {
		$errors = array();
		$custom = 'custom' === $fields['retention_months'];
		$retention_field = $custom ? 'custom_months' : 'retention_months';
		foreach ( array(
			'lead_days'        => 3650,
			'buffer_days'      => 3650,
			$retention_field   => 1200,
		) as $key => $limit ) {
			$value = $fields[ $key ] ?? '';
			if ( ! preg_match( '/^[0-9]{1,4}$/D', $value ) || (int) $value > $limit || ( 'custom_months' === $key && (int) $value < 1 ) ) {
				$errors[] = $key;
			}
		}

		if ( '' !== $fields['low_threshold'] ) {
			$threshold = Quantity::parse( $fields['low_threshold'] );
			if ( null === $threshold || $threshold < 0 ) {
				$errors[] = 'low_threshold';
			}
		}
		return $errors;
	}
}
