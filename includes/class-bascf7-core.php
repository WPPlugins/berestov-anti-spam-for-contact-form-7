<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BASCF7_Core {

	public static function is_cf7_enabled() {
		return '1' === (string) get_option( BASCF7_Admin::OPTION_ENABLED, '1' );
	}

	public static function is_comments_enabled() {
		return '1' === (string) get_option( BASCF7_Admin::OPTION_COMMENTS_ENABLED, '0' );
	}

	public static function is_any_front_protection_enabled() {
		return self::is_cf7_enabled() || self::is_comments_enabled();
	}

	public static function normalize_unit_tag( $unit_tag ) {
		return preg_replace( '/[^-_:a-zA-Z0-9]/', '', (string) $unit_tag );
	}

	public static function sanitize_token( $token ) {
		return preg_replace( '/[^a-zA-Z0-9]/', '', (string) $token );
	}

	public static function sanitize_hp_name( $hp_name ) {
		return preg_replace( '/[^_a-zA-Z0-9]/', '', (string) $hp_name );
	}

	public static function sanitize_behavior_mode( $value ) {
		$value = sanitize_key( (string) $value );
		return in_array( $value, array( 'mouse', 'touch', 'keyboard' ), true ) ? $value : '';
	}

	public static function max_age() {
		$age = (int) apply_filters( 'bascf7_max_age', 43200 );
		return $age < 60 ? 60 : $age;
	}

	public static function min_submit_age() {
		$age = (int) apply_filters( 'bascf7_min_submit_age', 1 );
		return $age < 0 ? 0 : $age;
	}

	public static function issue_challenge( $unit_tag ) {
		$unit_tag = self::normalize_unit_tag( $unit_tag );
		$token = wp_generate_password( 20, false, false );
		$data = array(
			'unit_tag' => $unit_tag,
			'created'  => time(),
		);
		set_transient( BASCF7_Antispam::TOKEN_PREFIX . $token, $data, self::max_age() );
		return array(
			'token'     => $token,
			'hp_name'   => self::honeypot_name( $unit_tag, $token ),
			'timestamp' => time(),
			'year'      => gmdate( 'Y' ),
		);
	}

	public static function get_token_data( $token ) {
		$token = self::sanitize_token( $token );
		if ( '' === $token ) {
			return false;
		}
		$data = get_transient( BASCF7_Antispam::TOKEN_PREFIX . $token );
		return is_array( $data ) ? $data : false;
	}

	public static function consume_token( $token ) {
		$token = self::sanitize_token( $token );
		if ( '' !== $token ) {
			delete_transient( BASCF7_Antispam::TOKEN_PREFIX . $token );
		}
	}

	public static function honeypot_name( $unit_tag, $token ) {
		$unit_tag = self::normalize_unit_tag( $unit_tag );
		if ( '' === $unit_tag ) {
			$unit_tag = 'form';
		}
		$token = self::sanitize_token( $token );
		if ( '' === $token ) {
			$token = 'token';
		}
		return '_bascf7_hp_' . substr( md5( home_url( '/' ) . '|' . $unit_tag . '|' . $token ), 0, 12 );
	}
}
