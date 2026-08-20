<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BASCF7_Comments {

		const COMMENT_UNIT_TAG_FIELD = '_bascf7_comment_unit_tag';

	private $script_enqueued = false;
	private $request_data = null;
	private $challenge_cache = array();
	private $stats_counted = false;

	public function init() {
		add_action( 'comment_form_after_fields', array( $this, 'render_controls' ) );
		add_action( 'comment_form_logged_in_after', array( $this, 'render_controls' ) );
		add_filter( 'preprocess_comment', array( $this, 'preprocess_comment' ), 1 );
		add_action( 'comment_post', array( $this, 'comment_post' ), 10, 3 );
	}

	private function is_enabled() {
		return '1' === (string) get_option( BASCF7_Admin::OPTION_COMMENTS_ENABLED, '0' );
	}

	public function render_controls() {
		if ( ! $this->is_enabled() ) {
			return;
		}
		$unit_tag = $this->detect_comment_unit_tag();
		$challenge = $this->issue_challenge( $unit_tag );
		$this->enqueue_script();
		echo wp_kses( $this->controls_html( $unit_tag, $challenge ), $this->allowed_controls_html() );
	}

	private function enqueue_script() {
		if ( $this->script_enqueued ) {
			return;
		}
		$this->script_enqueued = true;
		wp_enqueue_script( 'bascf7-antispam' );
		wp_localize_script( 'bascf7-antispam', 'BASCF7', array(
			'ajaxUrl' => admin_url( 'admin-ajax.php' ),
			'publicUrl' => home_url( '/' ),
			'action' => BASCF7_Antispam::AJAX_ACTION,
			'frontAction' => BASCF7_Antispam::FRONT_ACTION,
			'refreshEvents' => array( 'wpcf7invalid','wpcf7spam','wpcf7mailsent','wpcf7mailfailed' ),
		) );
	}

	private function controls_html( $unit_tag, $challenge ) {
		$controls  = '<span class="bascf7-controls" data-bascf7-controls="1" data-bascf7-unit-tag="' . esc_attr( $unit_tag ) . '" data-bascf7-ready="1">';
		$controls .= '<span class="bascf7-hp-wrap" style="display:none !important; visibility:hidden !important; margin:0 !important; padding:0 !important; position:absolute !important; left:-9999px !important;" aria-hidden="true">';
		$controls .= '<label>' . esc_html__( 'Leave this field empty', 'berestov-anti-spam-for-contact-form-7' ) . ' <input type="text" class="bascf7-hp" name="' . esc_attr( $challenge['hp_name'] ) . '" value="" autocomplete="new-password" autocapitalize="off" spellcheck="false" inputmode="text" tabindex="-1" /></label>';
		$controls .= '</span>';
		$controls .= '<input type="hidden" class="bascf7-token" name="' . esc_attr( BASCF7_Antispam::TOKEN_FIELD ) . '" value="' . esc_attr( $challenge['token'] ) . '" />';
		$controls .= '<input type="hidden" class="bascf7-hp-name" name="' . esc_attr( BASCF7_Antispam::HP_NAME_FIELD ) . '" value="' . esc_attr( $challenge['hp_name'] ) . '" />';
		$controls .= '<input type="hidden" class="bascf7-q" name="' . esc_attr( BASCF7_Antispam::Q_FIELD ) . '" value="' . esc_attr( $challenge['year'] ) . '" />';
		$controls .= '<input type="hidden" class="bascf7-js" name="' . esc_attr( BASCF7_Antispam::JS_FIELD ) . '" value="1" />';
		$controls .= '<input type="hidden" class="bascf7-ts" name="' . esc_attr( BASCF7_Antispam::TS_FIELD ) . '" value="' . esc_attr( $challenge['timestamp'] ) . '" />';
		$controls .= '<input type="hidden" class="bascf7-y" name="' . esc_attr( BASCF7_Antispam::Y_FIELD ) . '" value="' . esc_attr( $challenge['year'] ) . '" />';
		$controls .= '<input type="hidden" class="bascf7-d" name="' . esc_attr( BASCF7_Antispam::D_FIELD ) . '" value="' . esc_attr( $challenge['year'] ) . '" />';
		$controls .= '<input type="hidden" class="bascf7-b" name="' . esc_attr( BASCF7_Antispam::B_FIELD ) . '" value="0" />';
		$controls .= '<input type="hidden" class="bascf7-bm" name="' . esc_attr( BASCF7_Antispam::BM_FIELD ) . '" value="" />';
		$controls .= '<input type="hidden" class="bascf7-comment-unit-tag" name="' . esc_attr( self::COMMENT_UNIT_TAG_FIELD ) . '" value="' . esc_attr( $unit_tag ) . '" />';
		$controls .= '</span>';
		return $controls;
	}
	private function allowed_controls_html() {
		return array(
			'span' => array(
				'class' => true,
				'style' => true,
				'aria-hidden' => true,
				'data-bascf7-controls' => true,
				'data-bascf7-unit-tag' => true,
				'data-bascf7-ready' => true,
			),
			'label' => array(),
			'input' => array(
				'type' => true,
				'class' => true,
				'name' => true,
				'value' => true,
				'autocomplete' => true,
				'autocapitalize' => true,
				'spellcheck' => true,
				'inputmode' => true,
				'tabindex' => true,
			),
		);
	}


	private function detect_comment_unit_tag() {
		$post_id = get_the_ID();
		if ( ! $post_id && isset( $GLOBALS['post']->ID ) ) {
			$post_id = absint( $GLOBALS['post']->ID );
		}
		if ( ! $post_id ) {
			$post_id = absint( $this->request_post( 'comment_post_ID' ) );
		}
		return 'comment-form-' . absint( $post_id );
	}

	private function issue_challenge( $unit_tag ) {
		$unit_tag = BASCF7_Core::normalize_unit_tag( $unit_tag );
		if ( isset( $this->challenge_cache[ $unit_tag ] ) ) {
			return $this->challenge_cache[ $unit_tag ];
		}
		$challenge = BASCF7_Core::issue_challenge( $unit_tag );
		$this->challenge_cache[ $unit_tag ] = $challenge;
		return $challenge;
	}

	private function request_post( $key ) {
		$data = $this->get_request_data();
		return isset( $data['post'][ $key ] ) ? $data['post'][ $key ] : '';
	}

	private function get_request_data() {
		if ( null !== $this->request_data ) {
			return $this->request_data;
		}

		$this->request_data = array( 'post' => array() );

		foreach ( $this->allowed_request_keys() as $bascf7_key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public comment anti-spam request, fixed allowlist key check only.
			if ( ! isset( $_POST[ $bascf7_key ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public comment anti-spam request, fixed allowlist key sanitized below.
			$bascf7_value = wp_unslash( $_POST[ $bascf7_key ] );
			$this->request_data['post'][ $bascf7_key ] = is_array( $bascf7_value ) ? '' : sanitize_text_field( $bascf7_value );
		}

		$bascf7_hp_name = isset( $this->request_data['post'][ BASCF7_Antispam::HP_NAME_FIELD ] ) ? $this->sanitize_hp_name( $this->request_data['post'][ BASCF7_Antispam::HP_NAME_FIELD ] ) : '';
		if ( '' !== $bascf7_hp_name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public comment anti-spam request, validated dynamic honeypot key check only.
			if ( isset( $_POST[ $bascf7_hp_name ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public comment anti-spam request, validated dynamic honeypot key sanitized below.
				$bascf7_value = wp_unslash( $_POST[ $bascf7_hp_name ] );
				$this->request_data['post'][ $bascf7_hp_name ] = is_array( $bascf7_value ) ? '' : sanitize_text_field( $bascf7_value );
			}
		}

		return $this->request_data;
	}

	private function allowed_request_keys() {
		return array(
			'comment_post_ID',
			'comment_parent',
			self::COMMENT_UNIT_TAG_FIELD,
			BASCF7_Antispam::TOKEN_FIELD,
			BASCF7_Antispam::HP_NAME_FIELD,
			BASCF7_Antispam::Q_FIELD,
			BASCF7_Antispam::JS_FIELD,
			BASCF7_Antispam::TS_FIELD,
			BASCF7_Antispam::Y_FIELD,
			BASCF7_Antispam::D_FIELD,
			BASCF7_Antispam::B_FIELD,
			BASCF7_Antispam::BM_FIELD,
		);
	}

	private function sanitize_request_value( $value ) {
		if ( is_array( $value ) ) {
			$sanitized = array();
			foreach ( $value as $item ) {
				$sanitized[] = $this->sanitize_request_value( $item );
			}

			return $sanitized;
		}

		return sanitize_text_field( (string) $value );
	}

	private function sanitize_token( $token ) {
		return BASCF7_Core::sanitize_token( $token );
	}
	private function sanitize_hp_name( $hp_name ) {
		return BASCF7_Core::sanitize_hp_name( $hp_name );
	}
	private function sanitize_behavior_mode( $value ) {
		return BASCF7_Core::sanitize_behavior_mode( $value );
	}
	private function honeypot_name( $unit_tag, $token ) {
		return BASCF7_Core::honeypot_name( $unit_tag, $token );
	}
	private function max_age() {
		return BASCF7_Core::max_age();
	}
	private function min_submit_age() {
		return BASCF7_Core::min_submit_age();
	}
	private function spam_result( $reason ) {
		return array( 'spam' => true, 'reason' => (string) $reason );
	}
	private function get_token_data( $token ) {
		return BASCF7_Core::get_token_data( $token );
	}
	private function consume_token( $token ) {
		BASCF7_Core::consume_token( $token );
	}
	private function consume_current_request_token() {
		$this->consume_token( $this->sanitize_token( $this->request_post( BASCF7_Antispam::TOKEN_FIELD ) ) );
	}

	private function check_request() {
		$unit_tag = preg_replace( '/[^-_:a-zA-Z0-9]/', '', (string) $this->request_post( self::COMMENT_UNIT_TAG_FIELD ) );
		$token = $this->sanitize_token( $this->request_post( BASCF7_Antispam::TOKEN_FIELD ) );
		$token_data = $this->get_token_data( $token );
		$hp_name = $this->sanitize_hp_name( $this->request_post( BASCF7_Antispam::HP_NAME_FIELD ) );
		$expected = $this->honeypot_name( $unit_tag, $token );
		$year = gmdate( 'Y' );
		if ( ! $token_data ) { return $this->spam_result( 'Missing or expired anti-spam token.' ); }
		if ( empty( $token_data['unit_tag'] ) || $unit_tag !== preg_replace( '/[^-_:a-zA-Z0-9]/', '', (string) $token_data['unit_tag'] ) ) { $this->consume_token( $token ); return $this->spam_result( 'Form marker does not match the issued token.' ); }
		$token_age = time() - (int) $token_data['created'];
		if ( $token_age < 0 || $token_age > $this->max_age() ) { $this->consume_token( $token ); return $this->spam_result( 'Issued token is outside the accepted age window.' ); }
		if ( '' === $hp_name || $expected !== $hp_name ) { $this->consume_token( $token ); return $this->spam_result( 'Honeypot marker does not match the issued token.' ); }
		if ( '' !== trim( (string) $this->request_post( $expected ) ) ) { $this->consume_token( $token ); return $this->spam_result( 'Dynamic honeypot field is filled.' ); }
		if ( '1' !== trim( (string) $this->request_post( BASCF7_Antispam::JS_FIELD ) ) ) { $this->consume_token( $token ); return $this->spam_result( 'JavaScript marker was not set.' ); }
		if ( $year !== trim( (string) $this->request_post( BASCF7_Antispam::Q_FIELD ) ) || $year !== trim( (string) $this->request_post( BASCF7_Antispam::Y_FIELD ) ) || $year !== trim( (string) $this->request_post( BASCF7_Antispam::D_FIELD ) ) ) { $this->consume_token( $token ); return $this->spam_result( 'JavaScript time markers do not match the current year.' ); }
		if ( '1' !== trim( (string) $this->request_post( BASCF7_Antispam::B_FIELD ) ) || '' === $this->sanitize_behavior_mode( $this->request_post( BASCF7_Antispam::BM_FIELD ) ) ) { $this->consume_token( $token ); return $this->spam_result( 'Behavior marker was not set.' ); }
		$ts = absint( $this->request_post( BASCF7_Antispam::TS_FIELD ) );
		if ( $ts <= 0 ) { $this->consume_token( $token ); return $this->spam_result( 'Submission timestamp is missing.' ); }
		$submit_age = time() - $ts;
		if ( $submit_age < $this->min_submit_age() || $submit_age > $this->max_age() ) { $this->consume_token( $token ); return $this->spam_result( 'Submission timestamp is outside the accepted age window.' ); }
		return array( 'spam' => false, 'reason' => '' );
	}

	public function preprocess_comment( $commentdata ) {
		if ( ! $this->is_enabled() || is_admin() ) {
			return $commentdata;
		}
		$result = $this->check_request();
		BASCF7_Stats::record( 'comments', ! empty( $result['spam'] ) );
		if ( empty( $result['spam'] ) ) {
			$this->log_debug( 'comment_check_pass', $this->build_log_context( $result ) );
			return $commentdata;
		}
		$this->log_debug( 'comment_check_spam', $this->build_log_context( $result ) );
		$this->consume_current_request_token();
		wp_die( esc_html( $this->comment_block_message( $result ) ), esc_html__( 'Comment blocked', 'berestov-anti-spam-for-contact-form-7' ), array( 'response' => 403 ) );
	}

	private function build_log_context( $result ) {
		$token = $this->sanitize_token( $this->request_post( BASCF7_Antispam::TOKEN_FIELD ) );
		$unit_tag = preg_replace( '/[^-_:a-zA-Z0-9]/', '', (string) $this->request_post( self::COMMENT_UNIT_TAG_FIELD ) );
		$hp_name = $this->sanitize_hp_name( $this->request_post( BASCF7_Antispam::HP_NAME_FIELD ) );
		$expected = $this->honeypot_name( $unit_tag, $token );
		$token_data = $this->get_token_data( $token );
		$post_keys = array_keys( isset( $this->get_request_data()['post'] ) && is_array( $this->get_request_data()['post'] ) ? $this->get_request_data()['post'] : array() );
		$ts = absint( $this->request_post( BASCF7_Antispam::TS_FIELD ) );
		$submit_age = $ts > 0 ? ( time() - $ts ) : -1;
		return array(
			'unit_tag' => $unit_tag,
			'token_present' => '' !== $token ? '1' : '0',
			'token_length' => strlen( $token ),
			'token_found' => $token_data ? '1' : '0',
			'hp_name' => $hp_name,
			'expected_hp_name' => $expected,
			'js' => trim( (string) $this->request_post( BASCF7_Antispam::JS_FIELD ) ),
			'q' => trim( (string) $this->request_post( BASCF7_Antispam::Q_FIELD ) ),
			'y' => trim( (string) $this->request_post( BASCF7_Antispam::Y_FIELD ) ),
			'd' => trim( (string) $this->request_post( BASCF7_Antispam::D_FIELD ) ),
			'behavior' => trim( (string) $this->request_post( BASCF7_Antispam::B_FIELD ) ),
			'behavior_mode' => trim( (string) $this->request_post( BASCF7_Antispam::BM_FIELD ) ),
			'ts' => $ts,
			'request_uri' => isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
			'method' => isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '',
			'is_admin' => is_admin() ? '1' : '0',
			'remote_addr' => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '',
			'user_agent' => isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '',
			'post_keys' => implode( ',', $post_keys ),
			'token_created' => $token_data && isset( $token_data['created'] ) ? absint( $token_data['created'] ) : 0,
			'token_age' => $token_data && isset( $token_data['created'] ) ? ( time() - absint( $token_data['created'] ) ) : -1,
			'honeypot_filled' => '' !== trim( (string) $this->request_post( $expected ) ) ? '1' : '0',
			'submit_age' => $submit_age,
			'reason' => isset( $result['reason'] ) ? (string) $result['reason'] : '',
		);
	}

	private function log_debug( $event, $data ) {
		if ( '1' !== (string) get_option( BASCF7_Admin::OPTION_DEBUG, '0' ) ) {
			return;
		}
		$payload = array(
			'event' => (string) $event,
			'time' => gmdate( 'c' ),
			'data' => is_array( $data ) ? $data : array(),
		);
		$line = 'BASCF7_DEBUG ' . wp_json_encode( $payload ) . "\n";
		$this->write_debug_log( $line );
	}

	private function write_debug_log( $line ) {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			return false;
		}
		global $wp_filesystem;
		if ( ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
			return false;
		}
		$dir = trailingslashit( BASCF7_DIR ) . 'logs';
		if ( ! $wp_filesystem->is_dir( $dir ) ) {
			$wp_filesystem->mkdir( $dir, FS_CHMOD_DIR );
		}
		if ( ! $wp_filesystem->is_dir( $dir ) ) {
			return false;
		}
		$index_file = trailingslashit( $dir ) . 'index.php';
		if ( ! $wp_filesystem->exists( $index_file ) ) {
			$wp_filesystem->put_contents( $index_file, "<?php\n", FS_CHMOD_FILE );
		}
		$htaccess_file = trailingslashit( $dir ) . '.htaccess';
		if ( ! $wp_filesystem->exists( $htaccess_file ) ) {
			$wp_filesystem->put_contents( $htaccess_file, "Deny from all\n", FS_CHMOD_FILE );
		}
		$log_file = trailingslashit( $dir ) . 'bascf7-debug.log';
		$existing = '';
		if ( $wp_filesystem->exists( $log_file ) ) {
			$existing = $wp_filesystem->get_contents( $log_file );
			if ( ! is_string( $existing ) ) {
				$existing = '';
			}
		}
		$max_bytes = 1048576;
		if ( strlen( $existing ) > $max_bytes ) {
			$existing = substr( $existing, -524288 );
		}
		return (bool) $wp_filesystem->put_contents( $log_file, $existing . $line, FS_CHMOD_FILE );
	}

	private function comment_block_message( $result ) {
		if ( ! empty( $result['reason'] ) ) {
			/* translators: %s: anti-spam block reason. */
			return sprintf( __( 'Anti-spam protection was triggered. %s', 'berestov-anti-spam-for-contact-form-7' ), (string) $result['reason'] );
		}
		return __( 'Anti-spam protection was triggered. Please reload the page and try again.', 'berestov-anti-spam-for-contact-form-7' );
	}

	public function comment_post( $comment_id, $approved, $commentdata ) {
		if ( ! $this->is_enabled() ) {
			return;
		}
		$this->consume_current_request_token();
	}
}
