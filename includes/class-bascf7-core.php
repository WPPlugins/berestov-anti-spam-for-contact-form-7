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

	public static function validate_control_value( $key, $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}

		switch ( $key ) {
			case BASCF7_Antispam::TOKEN_FIELD:
				return preg_match( '/^[a-zA-Z0-9]{20}$/D', $value ) ? $value : '';
			case BASCF7_Antispam::HP_NAME_FIELD:
				return preg_match( '/^(?:_?f[a-f0-9]{20}|_bascf7_hp_[a-f0-9]{12})$/D', $value ) ? $value : '';
			case BASCF7_Antispam::Q_FIELD:
			case BASCF7_Antispam::Y_FIELD:
			case BASCF7_Antispam::D_FIELD:
				return preg_match( '/^(?:[0-9]{4}|[a-f0-9]{24})$/D', $value ) ? $value : '';
			case BASCF7_Antispam::JS_FIELD:
				return preg_match( '/^(?:1|[a-f0-9]{24})$/D', $value ) ? $value : '';
			case BASCF7_Antispam::TS_FIELD:
				return preg_match( '/^[1-9][0-9]{0,9}$/D', $value ) ? $value : '';
			case BASCF7_Antispam::B_FIELD:
				return in_array( $value, array( '0', '1' ), true ) ? $value : '';
			case BASCF7_Antispam::BM_FIELD:
				return in_array( $value, array( 'mouse', 'touch', 'keyboard' ), true ) ? $value : '';
			case '_bascf7_comment_unit_tag':
				return preg_match( '/^comment-form-[1-9][0-9]{0,19}$/D', $value ) ? $value : '';
		}
		return '';
	}

	public static function max_age() {
		$age = (int) apply_filters( 'bascf7_max_age', 43200 );
		return $age < 60 ? 60 : $age;
	}

	public static function min_submit_age() {
		$age = apply_filters( 'bascf7_min_submit_age', 1.5 );
		if ( false === $age ) {
			return 0;
		}
		return is_numeric( $age ) && is_finite( (float) $age ) ? max( 0, (float) $age ) : 1.5;
	}

	public static function token_age( $data ) {
		if ( ! isset( $data['created'] ) || ! is_numeric( $data['created'] ) || $data['created'] <= 0 ) {
			return -1;
		}
		$issued = isset( $data['issued_at'] ) ? $data['issued_at'] : $data['created'];
		if ( ! is_numeric( $issued ) || ! is_finite( (float) $issued ) || (int) $issued !== (int) $data['created'] ) {
			return -1;
		}
		return microtime( true ) - (float) $issued;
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

	public static function control_values( $unit_tag, $token ) {
		$values = array();
		foreach ( array( BASCF7_Antispam::Q_FIELD, BASCF7_Antispam::JS_FIELD, BASCF7_Antispam::Y_FIELD, BASCF7_Antispam::D_FIELD ) as $key ) {
			$values[ $key ] = substr( hash_hmac( 'sha256', $key . '|' . $unit_tag, $token . '|' . wp_salt( 'auth' ) ), 0, 24 );
		}
		return $values;
	}

	public static function challenge_items( $unit_tag, $token, $names, $timestamp, $control_values = array() ) {
		$year = gmdate( 'Y', $timestamp );
		$values = array(
			'',
			$token,
			$names['honeypot'],
			isset( $control_values[ BASCF7_Antispam::Q_FIELD ] ) ? $control_values[ BASCF7_Antispam::Q_FIELD ] : $year,
			isset( $control_values[ BASCF7_Antispam::JS_FIELD ] ) ? $control_values[ BASCF7_Antispam::JS_FIELD ] : '1',
			(string) $timestamp,
			isset( $control_values[ BASCF7_Antispam::Y_FIELD ] ) ? $control_values[ BASCF7_Antispam::Y_FIELD ] : $year,
			isset( $control_values[ BASCF7_Antispam::D_FIELD ] ) ? $control_values[ BASCF7_Antispam::D_FIELD ] : $year,
			'0',
			'',
			$unit_tag,
		);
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

	public static function issue_challenge( $unit_tag, $legacy_names = false, $protocol = 2 ) {
		$unit_tag = self::normalize_unit_tag( $unit_tag );
		$token = wp_generate_password( 20, false, false );
		$issued = microtime( true );
		$timestamp = (int) $issued;
		$names = self::field_names( $token, $legacy_names );
		$control_values = $protocol >= 3 ? self::control_values( $unit_tag, $token ) : array();
		$data = array(
			'unit_tag' => $unit_tag,
			'created'  => $timestamp,
			'issued_at' => $issued,
			'field_names' => $names,
		);
		if ( $protocol >= 3 ) {
			$data['protocol'] = $protocol;
			$data['control_values'] = $control_values;
		}
		if ( ! set_transient( BASCF7_Antispam::TOKEN_PREFIX . $token, $data, self::max_age() ) ) {
			return false;
		}
		return array(
			'token'       => $token,
			'hp_name'     => $names['honeypot'],
			'timestamp'   => $timestamp,
			'year'        => gmdate( 'Y', $timestamp ),
			'field_names' => $names,
			'items'       => self::challenge_items( $unit_tag, $token, $names, $timestamp, $control_values ),
			'protocol'    => $protocol,
			'order'       => self::field_order(),
		);
	}

	public static function placeholder_items() {
		$names = self::field_names( wp_generate_password( 20, false, false ) );
		return self::challenge_items( '', '', $names, 0 );
	}

	public static function public_challenge( $challenge ) {
		if ( ! $challenge ) {
			return false;
		}
		if ( isset( $challenge['protocol'] ) && 4 === $challenge['protocol'] ) {
			$items = $challenge['items'];
			$extra = array_pop( $items );
			$active = array( $items[0][0], $items[8][0], $items[9][0] );
			shuffle( $items );
			return array(
				'protocol' => 4,
				'items'    => $items,
				'active'   => $active,
				'extra'    => $extra,
				'minAge'   => self::min_submit_age(),
				'maxAge'   => self::max_age(),
			);
		}

		if ( ! isset( $challenge['protocol'] ) || 3 !== $challenge['protocol'] ) {
			return array( 'items' => $challenge['items'], 'order' => $challenge['order'] );
		}

		$permutation = self::field_order();
		$items = array();
		$positions = array();
		foreach ( $permutation as $position => $index ) {
			$items[] = $challenge['items'][ $index ];
			$positions[ $index ] = $position;
		}
		ksort( $positions );

		return array(
			'protocol' => 3,
			'items'    => $items,
			'map'      => array_values( $positions ),
			'order'    => $challenge['order'],
		);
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

	public static function claim_token( $token ) {
		$token = self::sanitize_token( $token );
		if ( '' === $token ) {
			return false;
		}

		global $wpdb;
		$lock = null;
		$lock_name = 'bascf7_' . substr( hash( 'sha256', $token ), 0, 49 );
		if ( ! wp_using_ext_object_cache() && ( ! defined( 'DB_ENGINE' ) || 'sqlite' !== DB_ENGINE )
			&& is_callable( array( $wpdb, 'prepare' ) ) && is_callable( array( $wpdb, 'get_var' ) ) ) {
			$lock = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock_name ) );
			if ( '0' === (string) $lock ) {
				return false;
			}
		}

		try {
			$data = self::get_token_data( $token );
			$age = self::token_age( $data );
			if ( ! $data || $age < self::min_submit_age() || $age > self::max_age() ) {
				return false;
			}
			if ( wp_using_ext_object_cache() && ! wp_cache_add( $lock_name, 1, 'transient', self::max_age() ) ) {
				return false;
			}
			if ( delete_transient( BASCF7_Antispam::TOKEN_PREFIX . $token ) ) {
				return true;
			}
			return self::get_token_data( $token ) ? null : false;
		} finally {
			if ( '1' === (string) $lock ) {
				$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name ) );
			}
		}
	}

	public static function acquire_lock( $key, $wait = 2, $shared = false ) {
		$wait = max( 0, min( 2, (int) $wait ) );
		global $wpdb;
		$table = $shared ? $wpdb->base_prefix . 'options' : $wpdb->options;
		$scope = $shared ? trailingslashit( wp_normalize_path( BASCF7_DIR ) ) : $table;
		$name = 'bascf7_lock_' . substr( hash( 'sha256', $scope . '|' . $key ), 0, 40 );
		if ( ! defined( 'DB_ENGINE' ) || 'sqlite' !== DB_ENGINE ) {
			$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, $wait ) );
			if ( '1' === (string) $locked ) {
				return array( $name, '' );
			}
			if ( '0' === (string) $locked ) {
				return false;
			}
		}

		$owner = time() . '-' . wp_generate_password( 16, false, false );
		$deadline = microtime( true ) + $wait;
		$existing = null;
		do {
			$inserted = $wpdb->query( $wpdb->prepare(
				"INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				$name, $owner
			) );
			if ( 1 === (int) $inserted ) {
				return $shared ? array( $name, $owner, $table ) : array( $name, $owner );
			}
			if ( false === $inserted ) {
				return false;
			}
			if ( null === $existing ) {
				$existing = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s", $name ) );
				if ( $existing && (int) $existing < time() - ( $shared ? 900 : 30 ) ) {
					if ( $wpdb->delete( $table, array( 'option_name' => $name, 'option_value' => $existing ) ) ) {
						$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$table} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $name, $owner ) );
						if ( 1 === (int) $inserted ) {
							return $shared ? array( $name, $owner, $table ) : array( $name, $owner );
						}
					}
				}
			}
			if ( ! $wait ) {
				break;
			}
			usleep( wp_rand( 5000, 15000 ) );
		} while ( microtime( true ) < $deadline );
		return false;
	}

	public static function release_lock( $lock ) {
		global $wpdb;
		if ( '' === $lock[1] ) {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock[0] ) );
		} else {
			$table = isset( $lock[2] ) ? $lock[2] : $wpdb->options;
			$wpdb->delete( $table, array( 'option_name' => $lock[0], 'option_value' => $lock[1] ) );
		}
	}

	public static function is_debug_enabled() {
		return in_array( get_option( BASCF7_Admin::OPTION_DEBUG, '0' ), array( '1', 1, true ), true );
	}

	public static function log_debug( $event, $context ) {
		if ( ! self::is_debug_enabled() ) {
			return;
		}

		$keys = array(
			'count', 'token_present', 'token_length', 'token_found', 'token_age', 'submit_age',
			'honeypot_filled', 'is_admin', 'is_ajax', 'doing_ajax', 'already_spam', 'reason',
		);
		if ( isset( $context['result']['reason'] ) ) {
			$context['reason'] = $context['result']['reason'];
		}
		$data = array();
		foreach ( $keys as $key ) {
			if ( isset( $context[ $key ] ) && is_scalar( $context[ $key ] ) ) {
				$data[ $key ] = is_string( $context[ $key ] ) ? substr( sanitize_text_field( $context[ $key ] ), 0, 256 ) : $context[ $key ];
			}
		}
		$entry = wp_json_encode( array( 'event' => sanitize_key( $event ), 'time' => gmdate( 'c' ), 'data' => $data ) );
		if ( ! $entry ) {
			return;
		}
		self::update_debug_log( 'BASCF7_DEBUG ' . $entry . "\n" );
	}

	public static function migrate_debug_log() {
		return self::update_debug_log( '' );
	}

	private static function update_debug_log( $line ) {
		try {
			if ( ! function_exists( 'WP_Filesystem' ) ) {
				require_once ABSPATH . 'wp-admin/includes/file.php';
			}
			global $wp_filesystem;
			if ( ! function_exists( 'WP_Filesystem' ) || ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
				return 'failed';
			}
			$base = BASCF7_DIR;
			if ( isset( $wp_filesystem->method ) && 'direct' !== $wp_filesystem->method ) {
				$base = $wp_filesystem->find_folder( BASCF7_DIR );
				if ( ! is_string( $base ) || '' === $base ) {
					return 'failed';
				}
			}
			$lock = self::acquire_lock( 'debug', 2, true );
			if ( ! $lock ) {
				return 'failed';
			}
			try {
				return self::write_debug_log( $wp_filesystem, $line, trailingslashit( $base ) . 'logs/' );
			} finally {
				self::release_lock( $lock );
			}
		} catch ( \Throwable $e ) {
			return 'failed';
		}
	}

	private static function log_memory_available( $bytes ) {
		$limit = trim( (string) ini_get( 'memory_limit' ) );
		if ( '-1' === $limit ) {
			return true;
		}
		if ( ! preg_match( '/^(?:0|[1-9][0-9]*)[kmg]?$/iD', $limit ) ) {
			return false;
		}
		return wp_convert_hr_to_bytes( $limit ) - memory_get_usage( true ) >= $bytes + 2097152;
	}

	private static function read_log_file( $fs, $path ) {
		if ( ! $fs->exists( $path ) ) {
			return null;
		}
		if ( ! $fs->is_file( $path ) ) {
			return false;
		}
		clearstatcache();
		$size = $fs->size( $path );
		if ( ! is_numeric( $size ) || $size < 0 || ! self::log_memory_available( 4 * (float) $size ) ) {
			return false;
		}
		$data = $fs->get_contents( $path );
		return is_string( $data ) && strlen( $data ) == $size ? $data : false;
	}

	private static function log_prefix( $data, $value ) {
		return is_string( $data ) && strlen( $data ) <= strlen( $value ) && ( '' === $data || 0 === strncmp( $data, $value, strlen( $data ) ) );
	}

	private static function secure_log_file( $fs, $path ) {
		$modes = array( '600', '0600' );
		clearstatcache();
		if ( in_array( (string) $fs->getchmod( $path ), $modes, true ) ) {
			return true;
		}
		$fs->chmod( $path, 0600 );
		clearstatcache();
		return in_array( (string) $fs->getchmod( $path ), $modes, true );
	}

	private static function write_log_file( $fs, $path, $data ) {
		if ( ! self::log_memory_available( 4 * (float) strlen( $data ) ) ) {
			return false;
		}
		if ( ! $fs->exists( $path ) ) {
			$header = substr( $data, 0, strpos( $data, "\n" ) + 1 );
			if ( ! $fs->put_contents( $path, $header, 0600 ) || $header !== self::read_log_file( $fs, $path ) ) {
				return false;
			}
		}
		if ( ! self::secure_log_file( $fs, $path ) || ! $fs->put_contents( $path, $data, 0600 ) ) {
			return false;
		}
		return self::secure_log_file( $fs, $path ) && $data === self::read_log_file( $fs, $path );
	}

	private static function log_fingerprint( $data ) {
		$hash = hash_init( 'sha256' );
		hash_update( $hash, null === $data ? '0' : '1' );
		if ( null !== $data ) {
			hash_update( $hash, $data );
		}
		return hash_final( $hash );
	}

	private static function pending_data( $stored, $prefix, $header ) {
		if ( ! is_string( $stored ) || 0 !== strpos( $stored, $prefix ) ) {
			return false;
		}
		$data = substr( $stored, strlen( $prefix ), 129 );
		if ( ! preg_match( '/^[a-f0-9]{128}\n$/D', $data ) ) {
			return false;
		}
		$payload = substr( $stored, strlen( $prefix ) + 129 );
		if ( ! hash_equals( substr( $data, 64, 64 ), hash( 'sha256', $payload ) ) ) {
			return false;
		}
		$parts = json_decode( $payload, true );
		unset( $payload );
		if ( ! is_array( $parts ) || array( 0, 1 ) !== array_keys( $parts ) ||
			( null !== $parts[0] && ! is_string( $parts[0] ) ) || ! is_string( $parts[1] ) ) {
			return false;
		}
		$before = null === $parts[0] ? null : base64_decode( $parts[0], true );
		unset( $parts[0] );
		$after = base64_decode( $parts[1], true );
		unset( $parts );
		if ( false === $before || false === $after || ! hash_equals( substr( $data, 0, 64 ), self::log_fingerprint( $before ) ) || 0 !== strpos( $after, $header ) ||
			( null !== $before && 0 !== strpos( $before, $header ) && ! self::log_prefix( $before, $header ) ) ) {
			return false;
		}
		return array( $before, $after );
	}

	private static function finish_log_write( $fs, $file, $pending, $stored, $record ) {
		list( $before, $after ) = $record;
		if ( $stored !== $before && null !== $stored && ! self::log_prefix( $stored, $after ) ) {
			return false;
		}
		if ( $stored !== $after ) {
			if ( ! self::write_log_file( $fs, $file, $after ) ) {
				return false;
			}
		} elseif ( ! self::secure_log_file( $fs, $file ) || $after !== self::read_log_file( $fs, $file ) ) {
			return false;
		}
		self::remove_pending_log( $fs, $pending );
		return true;
	}

	private static function remove_pending_log( $fs, $pending ) {
		try {
			$fs->delete( $pending, false, 'f' );
			return ! $fs->exists( $pending );
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	private static function replace_log( $fs, $file, $pending, $prefix, $before, $after ) {
		if ( $before === $after ) {
			return self::secure_log_file( $fs, $file ) && $after === self::read_log_file( $fs, $file );
		}
		if ( ! self::log_memory_available( 6 * ( (float) strlen( (string) $before ) + strlen( $after ) ) ) ) {
			return false;
		}
		$payload = '[' . ( null === $before ? 'null' : '"' . base64_encode( $before ) . '"' ) . ',"' . base64_encode( $after ) . '"]';
		$record = $prefix . self::log_fingerprint( $before ) . hash( 'sha256', $payload ) . "\n" . $payload;
		unset( $payload );
		if ( ! self::write_log_file( $fs, $pending, $record ) ) {
			return false;
		}
		unset( $record );
		if ( $before !== self::read_log_file( $fs, $file ) ) {
			return false;
		}
		return self::finish_log_write( $fs, $file, $pending, $before, array( $before, $after ) );
	}

	private static function write_debug_log( $fs, $line, $dir = null ) {
		$dir = null === $dir ? trailingslashit( BASCF7_DIR ) . 'logs/' : $dir;
		$file = $dir . 'bascf7-debug.php';
		$legacy = $dir . 'bascf7-debug.log';
		$pending = $dir . 'bascf7-debug-pending.php';
		$header = "<?php http_response_code(404); exit; __halt_compiler();\n";
		$prefix = $header . 'BASCF7_PENDING ';
		if ( '' === $line && ! $fs->exists( $legacy ) && ! $fs->exists( $pending ) && ! $fs->exists( $file ) ) {
			return 'none';
		}
		if ( ! $fs->is_dir( $dir ) && ! $fs->mkdir( $dir, FS_CHMOD_DIR ) ) {
			return 'failed';
		}
		$stored = self::read_log_file( $fs, $file );
		$work = self::read_log_file( $fs, $pending );
		if ( false === $stored || false === $work ||
			( null !== $stored && ! self::log_prefix( $stored, $header ) && 0 !== strpos( $stored, $header ) ) ) {
			return 'failed';
		}
		if ( null !== $work && ! self::log_prefix( $work, $prefix ) && 0 !== strpos( $work, $prefix ) ) {
			return 'failed';
		}
		$guards = array(
			'.htaccess' => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
			'index.php' => "<?php\n",
		);
		foreach ( $guards as $name => $content ) {
			$path = $dir . $name;
			if ( $fs->exists( $path ) ) {
				if ( ! $fs->is_file( $path ) ) {
					return 'failed';
				}
			} elseif ( ! $fs->put_contents( $path, $content, FS_CHMOD_FILE ) || $content !== self::read_log_file( $fs, $path ) ) {
				return 'failed';
			}
		}

		$status = 'none';
		if ( null !== $work ) {
			if ( ! self::log_memory_available( 5 * (float) strlen( $work ) ) ) {
				return 'failed';
			}
			$record = self::pending_data( $work, $prefix, $header );
			if ( $record ) {
				unset( $work );
				if ( ! self::secure_log_file( $fs, $pending ) || ! self::finish_log_write( $fs, $file, $pending, $stored, $record ) ) {
					return 'failed';
				}
				$stored = $record[1];
				$status = 'recovered';
			} else {
				$fingerprint = (string) substr( $work, strlen( $prefix ), 64 );
				if ( strlen( $fingerprint ) === 64 && ! hash_equals( $fingerprint, self::log_fingerprint( $stored ) ) ) {
					return 'failed';
				}
				if ( ! self::remove_pending_log( $fs, $pending ) && '' === $line && ! $fs->exists( $legacy ) ) {
					return 'failed';
				}
			}
			unset( $record, $work );
		}

		$previous = self::read_log_file( $fs, $legacy );
		if ( false === $previous ) {
			return 'failed';
		}
		if ( null === $previous && '' === $line && ( null === $stored || 0 === strpos( $stored, $header ) ) ) {
			if ( null !== $stored && ( ! self::secure_log_file( $fs, $file ) || $stored !== self::read_log_file( $fs, $file ) ) ) {
				return 'failed';
			}
			return $status;
		}
		if ( ! self::log_memory_available( 3 * ( (float) strlen( (string) $stored ) + strlen( (string) $previous ) + strlen( $line ) + strlen( $header ) ) ) ) {
			return 'failed';
		}
		$current = is_string( $stored ) && 0 === strpos( $stored, $header ) ? (string) substr( $stored, strlen( $header ) ) : '';
		if ( null !== $previous ) {
			$position = '' !== $previous ? strpos( $current, $previous ) : false;
			if ( false !== $position ) {
				$current = substr( $current, 0, $position ) . substr( $current, $position + strlen( $previous ) );
			}
		}

		if ( '' !== $line && strlen( $current ) > 1048576 ) {
			$current = substr( $current, -524288 );
		}
		$next = $header . ( null === $previous ? '' : $previous ) . $current . $line;
		unset( $current );
		if ( ! self::replace_log( $fs, $file, $pending, $prefix, $stored, $next ) ) {
			return 'failed';
		}
		if ( null !== $previous ) {
			if ( $previous !== self::read_log_file( $fs, $legacy ) || ! $fs->delete( $legacy, false, 'f' ) || $fs->exists( $legacy ) ) {
				return 'failed';
			}
			return 'migrated';
		}
		return 'none' === $status && '' === $line ? 'recovered' : $status;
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
