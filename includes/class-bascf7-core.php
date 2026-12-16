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

	public static function field_keys() {
		return array(
			'honeypot',
			BASCF7_Antispam::TOKEN_FIELD,
			BASCF7_Antispam::HP_NAME_FIELD,
			BASCF7_Antispam::Q_FIELD,
			BASCF7_Antispam::JS_FIELD,
			BASCF7_Antispam::TS_FIELD,
			BASCF7_Antispam::Y_FIELD,
			BASCF7_Antispam::D_FIELD,
			BASCF7_Antispam::B_FIELD,
			BASCF7_Antispam::BM_FIELD,
			'_bascf7_comment_unit_tag',
		);
	}

	public static function field_names( $token, $legacy_names = false ) {
		$names = array();
		foreach ( self::field_keys() as $key ) {
			$names[ $key ] = ( $legacy_names ? 'f' : '_f' ) . substr( hash_hmac( 'sha256', $key, $token . '|' . wp_salt( 'auth' ) ), 0, 20 );
		}
		return $names;
	}

	public static function challenge_items( $unit_tag, $token, $names, $timestamp ) {
		$year = gmdate( 'Y', $timestamp );
		$values = array( '', $token, $names['honeypot'], $year, '1', (string) $timestamp, $year, $year, '0', '', $unit_tag );
		$items = array();
		$keys = self::field_keys();
		foreach ( $keys as $index => $key ) {
			$items[] = array( $names[ $key ], $values[ $index ] );
		}
		return $items;
	}

	public static function field_order() {
		$order = range( 0, count( self::field_keys() ) - 1 );
		shuffle( $order );
		return $order;
	}

	public static function issue_challenge( $unit_tag, $legacy_names = false ) {
		$unit_tag = self::normalize_unit_tag( $unit_tag );
		$token = wp_generate_password( 20, false, false );
		$timestamp = time();
		$names = self::field_names( $token, $legacy_names );
		$data = array(
			'unit_tag' => $unit_tag,
			'created'  => $timestamp,
			'field_names' => $names,
		);
		set_transient( BASCF7_Antispam::TOKEN_PREFIX . $token, $data, self::max_age() );
		return array(
			'token'       => $token,
			'hp_name'     => $names['honeypot'],
			'timestamp'   => $timestamp,
			'year'        => gmdate( 'Y', $timestamp ),
			'field_names' => $names,
			'items'       => self::challenge_items( $unit_tag, $token, $names, $timestamp ),
			'order'       => self::field_order(),
		);
	}

	public static function public_challenge( $challenge ) {
		return array( 'items' => $challenge['items'], 'order' => $challenge['order'] );
	}

	public static function resolve_fields( $posted ) {
		$default = array();
		foreach ( self::field_keys() as $key ) {
			$default[ $key ] = $key;
		}
		if ( ! is_array( $posted ) ) {
			return $default;
		}
		$attempts = 0;
		foreach ( $posted as $key => $value ) {
			if ( ! is_string( $key ) || ! preg_match( '/^_?f[a-f0-9]{20}$/D', $key ) || ! is_string( $value ) ) {
				continue;
			}
			$token = wp_unslash( $value );
			if ( ! is_string( $token ) || ! preg_match( '/^[a-zA-Z0-9]{20}$/D', $token ) ) {
				continue;
			}
			if ( ++$attempts > 8 ) {
				break;
			}
			$data = self::get_token_data( $token );
			if ( $data && isset( $data['field_names'] ) && is_array( $data['field_names'] ) &&
				isset( $data['field_names'][ BASCF7_Antispam::TOKEN_FIELD ] ) &&
				$key === $data['field_names'][ BASCF7_Antispam::TOKEN_FIELD ] &&
				count( $data['field_names'] ) === count( self::field_keys() ) ) {
				return $data['field_names'];
			}
		}
		return $default;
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
