<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BASCF7_Antispam {

	const AJAX_ACTION = 'bascf7_challenge';
	const FRONT_ACTION = 'bascf7_front_challenge';
	const TOKEN_PREFIX = 'bascf7_t_';
	const TOKEN_FIELD = '_bascf7_t';
	const HP_NAME_FIELD = '_bascf7_hp_name';
	const Q_FIELD = '_bascf7_q';
	const JS_FIELD = '_bascf7_js';
	const TS_FIELD = '_bascf7_ts';
	const Y_FIELD = '_bascf7_y';
	const D_FIELD = '_bascf7_d';
	const B_FIELD = '_bascf7_b';
	const BM_FIELD = '_bascf7_bm';

	private $script_enqueued = false;
	private $has_form = false;
	private $legacy_spam = null;
	private $request_data = null;
	private $request_fields = null;
	private $challenge_cache = array();
	private $stats_counted = false;
	private $pending_pass_stats = false;

	public function init() {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ) );
		add_filter( 'wpcf7_form_hidden_fields', array( $this, 'filter_hidden_fields' ), 20, 1 );
		add_filter( 'wpcf7_form_elements', array( $this, 'filter_form_elements' ), 20, 1 );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, array( $this, 'ajax_challenge' ) );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, array( $this, 'ajax_challenge' ) );
		add_action( 'init', array( $this, 'maybe_handle_front_challenge' ), 8 );
		add_filter( 'wpcf7_spam', array( $this, 'filter_spam' ), 10, 2 );
		add_action( 'init', array( $this, 'maybe_block_legacy_submit_early' ), 9 );
		add_action( 'wpcf7_before_send_mail', array( $this, 'before_send_mail' ), 1, 3 );
	}

	public function register_assets() {
		wp_register_script(
			'bascf7-antispam',
			BASCF7_URL . 'assets/js/bascf7-antispam.js',
			array(),
			BASCF7_VERSION,
			true
		);
	}


	public function filter_hidden_fields( $hidden_fields ) {
		if ( ! $this->is_front_enabled() ) {
			return $hidden_fields;
		}

		$unit_tag = $this->detect_current_unit_tag();
		if ( '' === $unit_tag ) {
			return $hidden_fields;
		}

		$this->has_form = true;
		$this->enqueue_script();
		$challenge = $this->issue_challenge( $unit_tag );

		if ( ! $challenge ) {
			return $hidden_fields;
		}
		$items = $challenge['items'];
		foreach ( array_slice( $items, 1, 9 ) as $item ) {
			$hidden_fields[ $item[0] ] = $item[1];
		}

		return $hidden_fields;
	}

	public function filter_form_elements( $content ) {
		if ( ! $this->is_front_enabled() ) {
			return $content;
		}

		if ( false !== strpos( $content, 'data-bascf7-controls="1"' ) ) {
			return $content;
		}

		$unit_tag = $this->detect_unit_tag( $content );
		if ( '' === $unit_tag ) {
			$unit_tag = $this->detect_current_unit_tag();
		}

		if ( '' === $unit_tag ) {
			return $content;
		}

		$this->has_form = true;
		$this->enqueue_script();
		$challenge = $this->issue_challenge( $unit_tag );

		$items = $challenge ? $challenge['items'] : BASCF7_Core::placeholder_items();
		$controls  = '<span class="bascf7-controls" data-bascf7-controls="1" data-bascf7-unit-tag="' . esc_attr( $unit_tag ) . '" data-bascf7-ready="' . ( $challenge ? '1' : '0' ) . '">';
		$controls .= '<span style="display:none !important; visibility:hidden !important; margin:0 !important; padding:0 !important; position:absolute !important; left:-9999px !important;" aria-hidden="true">';
		$controls .= '<input type="text" class="wpcf7-form-control" data-bascf7-field="1" name="' . esc_attr( $items[0][0] ) . '" value="" autocomplete="new-password" autocapitalize="off" spellcheck="false" inputmode="text" tabindex="-1" />';
		$controls .= '</span>';
		foreach ( array_slice( $items, 1, 9 ) as $item ) {
			$controls .= '<input type="hidden" class="wpcf7-form-control wpcf7-hidden" data-bascf7-field="1" name="' . esc_attr( $item[0] ) . '" value="' . esc_attr( $item[1] ) . '" />';
		}
		$controls .= '</span>';

		return $controls . $content;
	}

	private function enqueue_script() {
		if ( $this->script_enqueued ) {
			return;
		}

		$this->script_enqueued = true;

		wp_enqueue_script( 'bascf7-antispam' );
		wp_localize_script(
			'bascf7-antispam',
			'BASCF7',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'publicUrl' => home_url( '/' ),
				'action' => self::AJAX_ACTION,
				'frontAction' => self::FRONT_ACTION,
				'nonce' => wp_create_nonce( self::AJAX_ACTION ),
				'refreshError' => __( 'Could not refresh form protection. Please try again.', 'berestov-anti-spam-for-contact-form-7' ),
				'changedError' => __( 'The form has changed. Please submit it again.', 'berestov-anti-spam-for-contact-form-7' ),
				'maxAge' => BASCF7_Core::max_age(),
				'minAge' => BASCF7_Core::min_submit_age(),
				'refreshEvents' => array(
					'wpcf7invalid',
					'wpcf7spam',
					'wpcf7mailsent',
					'wpcf7mailfailed',
					'wpcf7aborted',
				),
			)
		);
	}

	public function ajax_challenge() {
		$this->send_challenges( false );
	}

	public function maybe_handle_front_challenge() {
		if ( wp_doing_ajax() || ! $this->is_any_front_enabled() || self::FRONT_ACTION !== $this->request_post( 'bascf7_action' ) ) {
			return;
		}
		$this->send_challenges( true );
	}

	private function send_challenges( $front ) {
		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		}
		if ( 'POST' !== $this->server_value( 'REQUEST_METHOD' ) || ! $this->is_any_front_enabled()
			|| ( is_user_logged_in() && ! current_user_can( 'exist' ) ) ) {
			wp_send_json_error( array( 'code' => 'invalid_request' ), 403 );
		}

		$unit_tags = $this->get_requested_unit_tags();
		$protocol = $this->request_post( 'bascf7_protocol' );
		$check = $this->request_post( 'bascf7_check' );
		if ( ! $unit_tags || ! in_array( $protocol, array( '', '1', '2', '3', '4' ), true )
			|| ( '' !== $check && ( '1' !== $check || '4' !== $protocol || 1 !== count( $unit_tags ) ) ) ) {
			wp_send_json_error( array( 'code' => 'invalid_request' ), 400 );
		}

		$nonce = $this->request_post( 'bascf7_nonce' );
		$legacy = $front && ! array_key_exists( 'bascf7_nonce', $this->request_data['post'] );
		if ( $legacy ) {
			$nonce = $this->request_get( 'bascf7_nonce' );
		}
		if ( ! wp_verify_nonce( $nonce, self::AJAX_ACTION ) ) {
			$origin = get_http_origin();
			if ( ( $origin && 0 !== strpos( home_url( '/' ), $origin . '/' ) && ! is_allowed_http_origin( $origin ) )
				|| 'cross-site' === $this->server_value( 'HTTP_SEC_FETCH_SITE' ) ) {
				wp_send_json_error( array( 'code' => 'invalid_request' ), 403 );
			}
			$fresh = wp_create_nonce( self::AJAX_ACTION );
			if ( $legacy && '' === $nonce && ( $origin || 'same-origin' === $this->server_value( 'HTTP_SEC_FETCH_SITE' ) ) ) {
				$url = add_query_arg( 'bascf7_nonce', $fresh, home_url( '/' ) );
				if ( wp_safe_redirect( $url, 307 ) ) {
					exit;
				}
			}
			wp_send_json_error( array( 'code' => 'invalid_nonce', 'nonce' => $fresh ), 403 );
		}

		if ( '1' === $check ) {
			$data = $this->get_token_data( $this->request_post( self::TOKEN_FIELD ) );
			$age = BASCF7_Core::token_age( $data );
			if ( isset( $data['unit_tag'], $data['field_names'], $data['protocol'] )
				&& 4 === $data['protocol'] && $unit_tags[0] === $data['unit_tag'] && $this->request_fields === $data['field_names']
				&& $age >= 0 && $age < $this->max_age() - 2 && $this->current_controls_match( $data ) ) {
				wp_send_json_success( array( 'current' => true ) );
			}
		}

		$payload = array();
		foreach ( $unit_tags as $unit_tag ) {
			$challenge = $this->issue_challenge( $unit_tag, $this->is_legacy_challenge_client(), $this->challenge_protocol() );
			if ( ! $challenge ) {
				$this->log_debug( 'challenge_storage_failed', array( 'unit_tag' => $unit_tag ) );
				wp_send_json_error( array( 'code' => 'storage_error' ), 503 );
			}
			$payload[ $unit_tag ] = BASCF7_Core::public_challenge( $challenge );
		}

		$this->log_debug( $front ? 'front_challenge_success' : 'ajax_challenge_success', array( 'count' => count( $payload ) ) );
		wp_send_json_success( $payload );
	}

	private function current_controls_match( $data ) {
		if ( ! isset( $data['field_names']['honeypot'], $data['created'], $data['control_values'] )
			|| ! is_string( $data['field_names']['honeypot'] ) || ! is_array( $data['control_values'] )
			|| $data['field_names']['honeypot'] !== $this->request_post( self::HP_NAME_FIELD )
			|| (string) $data['created'] !== $this->request_post( self::TS_FIELD ) ) {
			return false;
		}

		foreach ( array( self::Q_FIELD, self::JS_FIELD, self::Y_FIELD, self::D_FIELD ) as $key ) {
			if ( ! isset( $data['control_values'][ $key ] ) || ! is_string( $data['control_values'][ $key ] )
				|| ! hash_equals( $data['control_values'][ $key ], $this->request_post( $key ) ) ) {
				return false;
			}
		}

		return ! preg_match( '/^comment-form-[1-9][0-9]*$/D', $data['unit_tag'] )
			|| $data['unit_tag'] === $this->request_post( BASCF7_Comments::COMMENT_UNIT_TAG_FIELD );
	}

	public function filter_spam( $spam, $submission ) {
		if ( $spam || ! $this->is_submission_enabled() ) {
			return $spam;
		}

		$contact_form = $this->submission_contact_form( $submission );
		$result = $this->check_request( $contact_form );
		$this->legacy_spam = $result;

		$this->log_debug(
			'filter_spam',
			array(
				'already_spam' => $spam ? '1' : '0',
				'result'       => $result,
			)
		);

		if ( empty( $result['spam'] ) ) {
			if ( ! $this->pending_pass_stats ) {
				$this->pending_pass_stats = true;
				add_action( 'shutdown', array( $this, 'finalize_pending_stats' ), 999 );
			}
		} else {
			$this->maybe_record_stats( ! empty( $result['spam'] ) );
		}

		if ( ! $result['spam'] ) {
			return false;
		}

		if ( is_object( $submission ) && method_exists( $submission, 'add_spam_log' ) ) {
			$submission->add_spam_log(
				array(
					'agent' => 'bascf7',
					'reason' => $result['reason'],
				)
			);
		}

		return true;
	}


	public function maybe_block_legacy_submit_early() {
		if ( ! $this->is_submission_enabled() || ! $this->is_legacy_submit_request() ) {
			return;
		}

		if ( is_admin() && ! $this->is_legacy_admin_ajax_submit() ) {
			return;
		}

		$result = $this->check_request();
		$this->legacy_spam = $result;

		if ( empty( $result['spam'] ) ) {
			return;
		}

		$this->maybe_record_stats( true );

		$this->log_debug(
			'legacy_submit_block',
			array(
				'result' => $result,
				'is_ajax' => $this->is_legacy_ajax_submit() ? '1' : '0',
			)
		);

		if ( $this->is_legacy_ajax_submit() ) {
			$this->send_legacy_ajax_spam_response( $result );
		}

		$this->mark_legacy_nonajax_spam( $result );
	}

	public function before_send_mail( $contact_form, &$abort = false, $submission = null ) {
		if ( ! $this->is_submission_enabled() ) {
			return;
		}

		if ( null === $this->legacy_spam ) {
			$this->legacy_spam = $this->check_request( $contact_form );
		} elseif ( empty( $this->legacy_spam['spam'] ) && $this->form_id_mismatch( $contact_form, $this->normalize_unit_tag( $this->posted_value( '_wpcf7_unit_tag' ) ) ) ) {
			$this->legacy_spam = $this->spam_result( __( 'Form marker does not match the submitted form.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( empty( $this->legacy_spam['spam'] ) ) {
			$claimed = BASCF7_Core::claim_token( $this->posted_value( self::TOKEN_FIELD ) );
			if ( false === $claimed ) {
				$this->legacy_spam = $this->spam_result( __( 'Anti-spam token has already been used.', 'berestov-anti-spam-for-contact-form-7' ) );
			} elseif ( null === $claimed ) {
				$this->legacy_spam = $this->spam_result( __( 'Could not verify the anti-spam token. Please try again.', 'berestov-anti-spam-for-contact-form-7' ) );
			}
		}

		$this->maybe_record_stats( ! empty( $this->legacy_spam['spam'] ) );

		if ( empty( $this->legacy_spam['spam'] ) ) {
			$this->log_debug(
				'before_send_mail_pass',
				array(
					'result' => $this->legacy_spam,
				)
			);
			return;
		}

		$abort = true;
		if ( func_num_args() < 2 && $this->is_legacy_submit_request() ) {
			if ( $this->is_legacy_ajax_submit() ) {
				$this->send_legacy_ajax_spam_response( $this->legacy_spam );
			}
			wp_die( esc_html( $this->legacy_spam_message( $this->legacy_spam ) ), '', array( 'response' => 403 ) );
		}
		$this->log_debug(
			'before_send_mail_abort',
			array(
				'result' => $this->legacy_spam,
			)
		);
	}


	private function has_form_id( $contact_form ) {
		return is_object( $contact_form ) && is_callable( array( $contact_form, 'id' ) ) && absint( $contact_form->id() ) > 0;
	}

	private function submission_contact_form( $submission ) {
		if ( is_object( $submission ) && method_exists( $submission, 'get_contact_form' ) ) {
			$contact_form = $submission->get_contact_form();
			if ( $this->has_form_id( $contact_form ) ) {
				return $contact_form;
			}
		}

		return null;
	}

	private function is_legacy_submit_request() {
		if ( 'POST' !== strtoupper( (string) $this->server_value( 'REQUEST_METHOD' ) ) ) {
			return false;
		}

		if ( '' === $this->posted_value( '_wpcf7' ) ) {
			return false;
		}

		if ( $this->is_rest_feedback_request() ) {
			return false;
		}

		if ( $this->is_front_ajax_request() ) {
			return false;
		}

		return true;
	}

	private function is_legacy_ajax_submit() {
		return '' !== $this->posted_value( '_wpcf7_is_ajax_call' );
	}

	private function is_legacy_admin_ajax_submit() {
		if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX || ! $this->is_legacy_ajax_submit() ) {
			return false;
		}

		if ( ! isset( $_REQUEST['action'] ) || ! is_string( $_REQUEST['action'] ) ) {
			return false;
		}

		$raw_action = wp_unslash( $_REQUEST['action'] );
		$action = sanitize_key( $raw_action );
		if ( $raw_action !== $action ) {
			return false;
		}

		return 'wpcf7' === $action || 0 === strpos( $action, 'wpcf7_' );
	}

	private function mark_legacy_nonajax_spam( $result ) {
		$message = $this->legacy_spam_message( $result );
		$id = absint( $this->posted_value( '_wpcf7' ) );

		$_POST['_wpcf7_mail_sent'] = array(
			'id' => $id,
			'ok' => false,
			'message' => $message,
			'spam' => true,
		);

		unset( $_POST['_wpcf7'] );
	}

	private function send_legacy_ajax_spam_response( $result ) {
		$unit_tag = $this->normalize_unit_tag( $this->posted_value( '_wpcf7_unit_tag' ) );
		$items = array(
			'mailSent' => false,
			'into' => '' !== $unit_tag ? '#' . $unit_tag : '',
			'captcha' => null,
			'message' => $this->legacy_spam_message( $result ),
			'spam' => true,
		);

		$echo = wp_json_encode( $items );

		if ( 'XMLHttpRequest' === $this->server_value( 'HTTP_X_REQUESTED_WITH' ) ) {
			if ( ! headers_sent() ) {
				header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response for legacy AJAX client.
			echo $echo;
		} else {
			if ( ! headers_sent() ) {
				header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
			}

			echo '<textarea>' . esc_textarea( $echo ) . '</textarea>';
		}

		exit;
	}

	private function legacy_spam_message( $result ) {
		$message = '';

		if ( function_exists( 'wpcf7_get_message' ) ) {
			$message = (string) wpcf7_get_message( 'akismet_says_spam' );
		}

		if ( '' !== $message ) {
			return $message;
		}

		if ( ! empty( $result['reason'] ) ) {
			/* translators: %s: anti-spam block reason. */
			return sprintf( __( 'Anti-spam protection was triggered. %s', 'berestov-anti-spam-for-contact-form-7' ), (string) $result['reason'] );
		}

		return __( 'Anti-spam protection was triggered. Please reload the page and try again.', 'berestov-anti-spam-for-contact-form-7' );
	}

	private function server_value( $key ) {
		return isset( $_SERVER[ $key ] ) ? sanitize_text_field( wp_unslash( $_SERVER[ $key ] ) ) : '';
	}

	private function is_front_enabled() {
		if ( is_admin() && ! $this->is_front_ajax_request() ) {
			return false;
		}

		return BASCF7_Core::is_cf7_enabled();
	}

	private function is_submission_enabled() {
		return BASCF7_Core::is_cf7_enabled();
	}

	private function is_any_front_enabled() {
		if ( is_admin() && ! $this->is_front_ajax_request() ) {
			return false;
		}

		return BASCF7_Core::is_any_front_protection_enabled();
	}

	private function is_front_ajax_request() {
		if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX ) {
			return false;
		}

		$action = '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public anti-spam request.
		if ( isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public anti-spam request.
			$action = sanitize_key( wp_unslash( $_REQUEST['action'] ) );
		}

		return self::AJAX_ACTION === $action;
	}

	private function get_request_data() {
		if ( null !== $this->request_data ) {
			return $this->request_data;
		}

		$this->request_data = array(
			'get'  => array(),
			'post' => array(),
		);

		foreach ( $this->allowed_get_request_keys() as $bascf7_key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public anti-spam request, fixed allowlist key check only.
			if ( ! isset( $_GET[ $bascf7_key ] ) ) {
				continue;
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public anti-spam request, fixed allowlist key sanitized below.
			$bascf7_value = wp_unslash( $_GET[ $bascf7_key ] );
			$this->request_data['get'][ $bascf7_key ] = $this->sanitize_allowed_request_value( $bascf7_key, $bascf7_value );
		}

		$this->request_fields = BASCF7_Core::resolve_fields( $_POST );
		foreach ( $this->allowed_post_request_keys() as $bascf7_key ) {
			$posted_key = isset( $this->request_fields[ $bascf7_key ] ) ? $this->request_fields[ $bascf7_key ] : $bascf7_key;
			if ( ! isset( $_POST[ $posted_key ] ) ) {
				continue;
			}
			$bascf7_value = wp_unslash( $_POST[ $posted_key ] );
			$this->request_data['post'][ $bascf7_key ] = $this->sanitize_allowed_request_value( $bascf7_key, $bascf7_value );
		}

		$bascf7_hp_name = isset( $this->request_data['post'][ self::HP_NAME_FIELD ] ) ? $this->sanitize_hp_name( $this->request_data['post'][ self::HP_NAME_FIELD ] ) : '';
		if ( '' !== $bascf7_hp_name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public anti-spam request, validated dynamic honeypot key check only.
			if ( isset( $_POST[ $bascf7_hp_name ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public anti-spam request, validated dynamic honeypot key sanitized below.
				$this->request_data['post'][ $bascf7_hp_name ] = is_string( $_POST[ $bascf7_hp_name ] ) && '' === trim( wp_unslash( $_POST[ $bascf7_hp_name ] ), " \t\n\r" ) ? '' : '1';
			}
		}

		return $this->request_data;
	}

	private function allowed_get_request_keys() {
		return array( 'bascf7_nonce' );
	}

	private function allowed_post_request_keys() {
		return array(
			'unit_tags',
			'unit_tag',
			'bascf7_action',
			'action',
			'bascf7_check',
			'_wpcf7',
			'_wpcf7_version',
			'_wpcf7_locale',
			'_wpcf7_unit_tag',
			'_wpcf7_container_post',
			'_wpcf7_posted_data_hash',
			'_wpcf7nonce',
			'_wp_http_referer',
			'_wpcf7_is_ajax_call',
			'bascf7_protocol',
			'bascf7_nonce',
			self::TOKEN_FIELD,
			self::HP_NAME_FIELD,
			self::Q_FIELD,
			self::JS_FIELD,
			self::TS_FIELD,
			self::Y_FIELD,
			self::D_FIELD,
			self::B_FIELD,
			self::BM_FIELD,
			BASCF7_Comments::COMMENT_UNIT_TAG_FIELD,
		);
	}

	private function sanitize_allowed_request_value( $key, $value ) {
		if ( 'unit_tags' === $key ) {
			if ( ! is_array( $value ) || count( $value ) > 20 ) {
				return array();
			}
			$tags = array();
			foreach ( $value as $item ) {
				$tag = $this->sanitize_allowed_request_value( 'unit_tag', $item );
				if ( '' === $tag ) {
					return array();
				}
				$tags[] = $tag;
			}
			return $tags;
		}
		if ( ! is_string( $value ) ) {
			return in_array( $key, array( 'bascf7_protocol', 'bascf7_check' ), true ) ? 'invalid' : '';
		}
		if ( in_array( $key, array( 'unit_tag', '_wpcf7_unit_tag' ), true ) ) {
			return preg_match( '/^[-_:a-zA-Z0-9]{1,191}$/D', $value ) ? $value : '';
		}
		if ( in_array( $key, BASCF7_Core::field_keys(), true ) ) {
			return BASCF7_Core::validate_control_value( $key, $value );
		}
		if ( in_array( $key, array( 'bascf7_protocol', 'bascf7_check', 'bascf7_action', 'bascf7_nonce' ), true ) ) {
			return preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $value ) ? $value : 'invalid';
		}
		return sanitize_text_field( $value );
	}

	private function request_post( $key ) {
		$data = $this->get_request_data();
		return isset( $data['post'][ $key ] ) ? $data['post'][ $key ] : '';
	}

	private function request_get( $key ) {
		$data = $this->get_request_data();
		return isset( $data['get'][ $key ] ) ? $data['get'][ $key ] : '';
	}

	private function get_requested_unit_tags() {
		$tags = $this->request_post( 'unit_tags' );
		if ( is_array( $tags ) ) {
			return array_values( array_unique( $tags ) );
		}
		$tag = $this->request_post( 'unit_tag' );
		return '' === $tag ? array() : array( $tag );
	}

	private function detect_unit_tag( $content ) {
		$unit_tag = '';

		if ( preg_match( "/name=[\"\']_wpcf7_unit_tag[\"\']\\s+value=[\"\']([^\"\']+)[\"\']/i", $content, $matches ) ) {
			$unit_tag = $matches[1];
		}

		if ( '' === $unit_tag ) {
			$unit_tag = $this->detect_current_unit_tag();
		}

		return $this->normalize_unit_tag( $unit_tag );
	}

	private function detect_current_unit_tag() {
		$unit_tag = '';

		$bascf7_contact_form = isset( $GLOBALS['wpcf7_contact_form'] ) ? $GLOBALS['wpcf7_contact_form'] : null;

		if ( is_object( $bascf7_contact_form ) ) {
			if ( isset( $bascf7_contact_form->unit_tag ) ) {
				$unit_tag = $bascf7_contact_form->unit_tag;
			} elseif ( method_exists( $bascf7_contact_form, 'unit_tag' ) ) {
				$unit_tag = $bascf7_contact_form->unit_tag();
			}
		}

		if ( '' === $unit_tag && class_exists( 'WPCF7_ContactForm' ) && method_exists( 'WPCF7_ContactForm', 'get_current' ) ) {
			$current_form = WPCF7_ContactForm::get_current();

			if ( is_object( $current_form ) ) {
				if ( isset( $current_form->unit_tag ) ) {
					$unit_tag = $current_form->unit_tag;
				} elseif ( method_exists( $current_form, 'unit_tag' ) ) {
					$unit_tag = $current_form->unit_tag();
				}
			}
		}

		return $this->normalize_unit_tag( $unit_tag );
	}

	private function normalize_unit_tag( $unit_tag ) {
		return BASCF7_Core::normalize_unit_tag( $unit_tag );
	}

	private function sanitize_token( $token ) {
		return BASCF7_Core::sanitize_token( $token );
	}

	private function sanitize_hp_name( $hp_name ) {
		return BASCF7_Core::sanitize_hp_name( $hp_name );
	}

	private function challenge_protocol() {
		$protocol = $this->request_post( 'bascf7_protocol' );
		return in_array( $protocol, array( '3', '4' ), true ) ? (int) $protocol : 2;
	}

	private function is_legacy_challenge_client() {
		$protocol = $this->request_post( 'bascf7_protocol' );
		return ! in_array( $protocol, array( '2', '3', '4' ), true );
	}

	private function issue_challenge( $unit_tag, $legacy_names = false, $protocol = 2 ) {
		$unit_tag = $this->normalize_unit_tag( $unit_tag );
		$cache_key = $unit_tag . ( $legacy_names ? '|legacy' : '|current' ) . '|' . $protocol;

		if ( '' !== $unit_tag && isset( $this->challenge_cache[ $cache_key ] ) && is_array( $this->challenge_cache[ $cache_key ] ) ) {
			return $this->challenge_cache[ $cache_key ];
		}

		$challenge = BASCF7_Core::issue_challenge( $unit_tag, $legacy_names, $protocol );

		if ( '' !== $unit_tag ) {
			$this->challenge_cache[ $cache_key ] = $challenge;
		}

		return $challenge;
	}

	private function get_token_data( $token ) {
		return BASCF7_Core::get_token_data( $token );
	}

	private function consume_token( $token ) {
		BASCF7_Core::consume_token( $token );
	}

	private function honeypot_name( $unit_tag, $token ) {
		return BASCF7_Core::honeypot_name( $unit_tag, $token );
	}

	private function min_submit_age() {
		return BASCF7_Core::min_submit_age();
	}

	private function max_age() {
		$age = (int) apply_filters( 'bascf7_max_age', 43200 );
		if ( $age < 60 ) {
			$age = 60;
		}

		return $age;
	}


	private function allowed_behavior_modes() {
		return array( 'mouse', 'touch', 'keyboard' );
	}

	private function sanitize_behavior_mode( $value ) {
		$value = sanitize_key( (string) $value );
		return in_array( $value, $this->allowed_behavior_modes(), true ) ? $value : '';
	}

	private function posted_value( $key ) {
		$value = $this->request_post( $key );

		if ( is_array( $value ) ) {
			return '';
		}

		return (string) $value;
	}


	private function is_rest_feedback_request() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return false !== strpos( $uri, '/wp-json/contact-form-7/' );
	}

	private function form_id_mismatch( $contact_form, $unit_tag ) {
		if ( ! $this->has_form_id( $contact_form ) ) {
			return false;
		}

		$form_id = absint( $contact_form->id() );
		if ( preg_match( '/^wpcf7-f([1-9][0-9]*)(?:-p[0-9]+)?-o[0-9]+$/D', $unit_tag, $matches ) ) {
			return $form_id !== absint( $matches[1] );
		}

		return false;
	}

	private function check_request( $contact_form = null ) {
		$result = array(
			'spam'   => false,
			'reason' => '',
		);

		$unit_tag = $this->normalize_unit_tag( $this->posted_value( '_wpcf7_unit_tag' ) );
		$token = $this->sanitize_token( $this->posted_value( self::TOKEN_FIELD ) );
		$token_data = $this->get_token_data( $token );
		$hp_name = $this->sanitize_hp_name( $this->posted_value( self::HP_NAME_FIELD ) );
		$expected_hp_name = $token_data && isset( $token_data['field_names']['honeypot'] )
			? $token_data['field_names']['honeypot'] : $this->honeypot_name( $unit_tag, $token );
		$q = trim( $this->posted_value( self::Q_FIELD ) );
		$js = trim( $this->posted_value( self::JS_FIELD ) );
		$ts = absint( $this->posted_value( self::TS_FIELD ) );
		$y = trim( $this->posted_value( self::Y_FIELD ) );
		$d = trim( $this->posted_value( self::D_FIELD ) );
		$behavior = trim( $this->posted_value( self::B_FIELD ) );
		$behavior_mode = $this->sanitize_behavior_mode( $this->posted_value( self::BM_FIELD ) );
		$year = $token_data && isset( $token_data['created'] ) && is_numeric( $token_data['created'] )
			? gmdate( 'Y', (int) $token_data['created'] ) : gmdate( 'Y' );
		$context = array(
			'token_present' => '' !== $token ? '1' : '0',
			'token_length'  => strlen( $token ),
			'token_found'   => $token_data ? '1' : '0',
			'doing_ajax'    => wp_doing_ajax() ? '1' : '0',
			'is_admin'      => is_admin() ? '1' : '0',
		);

		if ( ! $token_data ) {
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'missing_or_expired_token' ) ) );
			return $this->spam_result( __( 'Missing or expired anti-spam token.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( isset( $token_data['field_names'] ) && $this->request_fields !== $token_data['field_names'] ) {
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'challenge_fields_mismatch' ) ) );
			return $this->spam_result( __( 'Honeypot marker does not match the issued token.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( empty( $token_data['unit_tag'] ) || $unit_tag !== $this->normalize_unit_tag( $token_data['unit_tag'] ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'token_unit_tag_mismatch' ) ) );
			return $this->spam_result( __( 'Form marker does not match the issued token.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( $this->form_id_mismatch( $contact_form, $unit_tag ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'contact_form_id_mismatch' ) ) );
			return $this->spam_result( __( 'Form marker does not match the submitted form.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( empty( $token_data['created'] ) || ! is_numeric( $token_data['created'] ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'token_data_invalid', 'token_created' => isset( $token_data['created'] ) ? $token_data['created'] : '' ) ) );
			return $this->spam_result( __( 'Issued token data is invalid.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		$token_age = BASCF7_Core::token_age( $token_data );
		$context['token_age'] = $token_age;
		if ( $token_age < $this->min_submit_age() || $token_age > $this->max_age() ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'token_age_out_of_range' ) ) );
			return $this->spam_result( __( 'Issued token is outside the accepted age window.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( '' === $hp_name || $expected_hp_name !== $hp_name ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'honeypot_name_mismatch' ) ) );
			return $this->spam_result( __( 'Honeypot marker does not match the issued token.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( ! isset( $_POST[ $expected_hp_name ] ) || ! is_string( $_POST[ $expected_hp_name ] ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'honeypot_missing' ) ) );
			return $this->spam_result( __( 'Dynamic honeypot field is missing.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		$hp_value = trim( $this->posted_value( $expected_hp_name ) );
		$context['honeypot_filled'] = '' !== $hp_value ? '1' : '0';
		if ( '' !== $hp_value ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'honeypot_filled' ) ) );
			return $this->spam_result( __( 'Dynamic honeypot field is filled.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( isset( $token_data['protocol'] ) && in_array( $token_data['protocol'], array( 3, 4 ), true ) ) {
			$values = isset( $token_data['control_values'] ) && is_array( $token_data['control_values'] ) ? $token_data['control_values'] : array();
			$markers = array( self::Q_FIELD => $q, self::JS_FIELD => $js, self::Y_FIELD => $y, self::D_FIELD => $d );
			foreach ( $markers as $key => $value ) {
				if ( ! isset( $values[ $key ] ) || ! is_string( $values[ $key ] ) || ! hash_equals( $values[ $key ], $value ) ) {
					$this->consume_token( $token );
					$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'control_markers_mismatch' ) ) );
					return $this->spam_result( __( 'Anti-spam control values do not match the issued token.', 'berestov-anti-spam-for-contact-form-7' ) );
				}
			}
		} else {
			if ( '1' !== $js ) {
				$this->consume_token( $token );
				$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'js_marker_missing' ) ) );
				return $this->spam_result( __( 'JavaScript marker was not set.', 'berestov-anti-spam-for-contact-form-7' ) );
			}

			if ( $year !== $q || $year !== $y || $year !== $d ) {
				$this->consume_token( $token );
				$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'year_markers_mismatch' ) ) );
				return $this->spam_result( __( 'JavaScript time markers do not match the current year.', 'berestov-anti-spam-for-contact-form-7' ) );
			}
		}

		if ( '1' !== $behavior || '' === $behavior_mode ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'behavior_marker_missing' ) ) );
			return $this->spam_result( __( 'Behavior marker was not set.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( ! in_array( $behavior_mode, $this->allowed_behavior_modes(), true ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'behavior_mode_invalid' ) ) );
			return $this->spam_result( __( 'Behavior marker mode is invalid.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( $ts <= 0 ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'timestamp_missing' ) ) );
			return $this->spam_result( __( 'Submission timestamp is missing.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		$submit_age = time() - $ts;
		$context['submit_age'] = $submit_age;
		if ( $submit_age < 0 || $submit_age > $this->max_age() || ( isset( $token_data['issued_at'] ) && $ts !== (int) $token_data['created'] ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'submit_age_out_of_range' ) ) );
			return $this->spam_result( __( 'Submission timestamp is outside the accepted age window.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		$this->log_debug( 'check_request_pass', $context );
		return $result;
	}

	public function finalize_pending_stats() {
		if ( $this->pending_pass_stats ) {
			$this->maybe_record_stats( false );
			$this->pending_pass_stats = false;
		}
	}

	private function maybe_record_stats( $blocked ) {
		if ( $this->stats_counted ) {
			return;
		}

		$this->stats_counted = true;
		BASCF7_Stats::record( 'cf7', $blocked );
	}

	private function log_debug( $event, $context ) {
		BASCF7_Core::log_debug( $event, $context );
	}

	private function spam_result( $reason ) {
		return array(
			'spam'   => true,
			'reason' => (string) $reason,
		);
	}
}
