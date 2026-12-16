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
			BASCF7_URL . 'assets/js/bascf7-antispam-1.0.42.js',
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

		$controls  = '<span class="bascf7-controls" data-bascf7-controls="1" data-bascf7-unit-tag="' . esc_attr( $unit_tag ) . '" data-bascf7-ready="1">';
		$controls .= '<span style="display:none !important; visibility:hidden !important; margin:0 !important; padding:0 !important; position:absolute !important; left:-9999px !important;" aria-hidden="true">';
		$controls .= '<input type="text" class="wpcf7-form-control" data-bascf7-field="1" name="' . esc_attr( $challenge['items'][0][0] ) . '" value="" autocomplete="new-password" autocapitalize="off" spellcheck="false" inputmode="text" tabindex="-1" />';
		$controls .= '</span>';
		foreach ( array_slice( $challenge['items'], 1, 9 ) as $item ) {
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
					'maxAge' => BASCF7_Core::max_age(),
				'refreshEvents' => array(
					'wpcf7invalid',
					'wpcf7spam',
					'wpcf7mailsent',
					'wpcf7mailfailed',
				),
			)
		);
	}

	public function ajax_challenge() {
		if ( ! $this->is_any_front_enabled() ) {
			$this->log_debug( 'ajax_challenge_disabled', array() );
			wp_send_json_error( array( 'code' => 'disabled' ), 403 );
		}

		$unit_tags = $this->get_requested_unit_tags();
		$payload = array();

		foreach ( $unit_tags as $unit_tag ) {
			$payload[ $unit_tag ] = BASCF7_Core::public_challenge( $this->issue_challenge( $unit_tag, $this->is_legacy_challenge_client() ) );
		}

		$this->log_debug(
			'ajax_challenge_success',
			array(
				'unit_tags' => $unit_tags,
				'count'     => count( $payload ),
			)
		);

		wp_send_json_success( $payload );
	}

	public function maybe_handle_front_challenge() {
		if ( ! $this->is_any_front_enabled() ) {
			return;
		}

		$action = $this->request_post( 'bascf7_action' );
		if ( '' === $action ) {
			$action = $this->request_get( 'bascf7_action' );
		}

		if ( self::FRONT_ACTION !== $action ) {
			return;
		}

		$unit_tags = $this->get_requested_unit_tags();
		$payload = array();

		foreach ( $unit_tags as $unit_tag ) {
			$payload[ $unit_tag ] = BASCF7_Core::public_challenge( $this->issue_challenge( $unit_tag, $this->is_legacy_challenge_client() ) );
		}

		$this->log_debug(
			'front_challenge_success',
			array(
				'unit_tags' => $unit_tags,
				'count'     => count( $payload ),
			)
		);

		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON response.
		echo wp_json_encode( array( 'success' => true, 'data' => $payload ) );
		exit;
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

		if ( empty( $result['spam'] ) && ! $this->has_form_id( $contact_form ) ) {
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

		$this->maybe_record_stats( ! empty( $this->legacy_spam['spam'] ) );

		if ( empty( $this->legacy_spam['spam'] ) ) {
			$this->consume_current_request_token();
			$this->log_debug(
				'before_send_mail_pass',
				array(
					'result' => $this->legacy_spam,
				)
			);
			return;
		}

		$abort = true;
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

	private function is_debug_enabled() {
		return '1' === (string) get_option( BASCF7_Admin::OPTION_DEBUG, '0' );
	}

	private function is_front_ajax_request() {
		if ( ! defined( 'DOING_AJAX' ) || ! DOING_AJAX ) {
			return false;
		}

		$action = '';

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public anti-spam request.
		if ( isset( $_REQUEST['action'] ) ) {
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
				$bascf7_value = wp_unslash( $_POST[ $bascf7_hp_name ] );
				$this->request_data['post'][ $bascf7_hp_name ] = $this->sanitize_allowed_request_value( $bascf7_hp_name, $bascf7_value );
			}
		}

		return $this->request_data;
	}

	private function allowed_get_request_keys() {
		return array(
			'unit_tags',
			'unit_tag',
			'bascf7_action',
			'action',
		);
	}

	private function allowed_post_request_keys() {
		return array_merge(
			$this->allowed_get_request_keys(),
			array(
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
				self::TOKEN_FIELD,
				self::HP_NAME_FIELD,
				self::Q_FIELD,
				self::JS_FIELD,
				self::TS_FIELD,
				self::Y_FIELD,
				self::D_FIELD,
				self::B_FIELD,
				self::BM_FIELD,
			)
		);
	}

	private function sanitize_allowed_request_value( $key, $value ) {
		if ( 'unit_tags' === (string) $key ) {
			if ( ! is_array( $value ) ) {
				return $this->sanitize_request_value( $value );
			}

			$bascf7_items = array();
			foreach ( $value as $bascf7_item ) {
				if ( ! is_array( $bascf7_item ) ) {
					$bascf7_items[] = $this->sanitize_request_value( $bascf7_item );
				}
			}

			return $bascf7_items;
		}

		return is_array( $value ) ? '' : $this->sanitize_request_value( $value );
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

	private function request_post( $key ) {
		$data = $this->get_request_data();
		return isset( $data['post'][ $key ] ) ? $data['post'][ $key ] : '';
	}

	private function request_get( $key ) {
		$data = $this->get_request_data();
		return isset( $data['get'][ $key ] ) ? $data['get'][ $key ] : '';
	}

	private function get_requested_unit_tags() {
		$unit_tags = array();
		$posted_tags = $this->request_post( 'unit_tags' );
		$queried_tags = $this->request_get( 'unit_tags' );
		$posted_tag = $this->request_post( 'unit_tag' );
		$queried_tag = $this->request_get( 'unit_tag' );

		if ( is_array( $posted_tags ) ) {
			$unit_tags = $posted_tags;
		} elseif ( is_array( $queried_tags ) ) {
			$unit_tags = $queried_tags;
		} elseif ( '' !== $posted_tag ) {
			$unit_tags = array( $posted_tag );
		} elseif ( '' !== $queried_tag ) {
			$unit_tags = array( $queried_tag );
		}

		$unit_tags = array_slice( $unit_tags, 0, 20 );
		$result = array();

		foreach ( $unit_tags as $unit_tag ) {
			$unit_tag = $this->normalize_unit_tag( $unit_tag );
			if ( '' !== $unit_tag ) {
				$result[] = $unit_tag;
			}
		}

		return array_values( array_unique( $result ) );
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

	private function is_legacy_challenge_client() {
		return '2' !== $this->request_post( 'bascf7_protocol' );
	}

	private function issue_challenge( $unit_tag, $legacy_names = false ) {
		$unit_tag = $this->normalize_unit_tag( $unit_tag );
		$cache_key = $unit_tag . ( $legacy_names ? '|legacy' : '|current' );

		if ( '' !== $unit_tag && isset( $this->challenge_cache[ $cache_key ] ) && is_array( $this->challenge_cache[ $cache_key ] ) ) {
			return $this->challenge_cache[ $cache_key ];
		}

		$challenge = BASCF7_Core::issue_challenge( $unit_tag, $legacy_names );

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

	private function consume_current_request_token() {
		$token = $this->sanitize_token( $this->posted_value( self::TOKEN_FIELD ) );

		if ( '' !== $token ) {
			$this->consume_token( $token );
		}
	}

	private function honeypot_name( $unit_tag, $token ) {
		return BASCF7_Core::honeypot_name( $unit_tag, $token );
	}

	private function min_submit_age() {
		$age = (int) apply_filters( 'bascf7_min_submit_age', 1 );
		if ( $age < 0 ) {
			$age = 0;
		}

		return $age;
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
		$context = $this->build_debug_context(
			array(
				'unit_tag'         => $unit_tag,
				'token_present'    => '' !== $token ? '1' : '0',
				'token_length'     => strlen( $token ),
				'token_found'      => $token_data ? '1' : '0',
				'hp_name'          => $hp_name,
				'expected_hp_name' => $expected_hp_name,
				'js'               => $js,
				'q'                => $q,
				'y'                => $y,
				'd'                => $d,
				'behavior'         => $behavior,
				'behavior_mode'    => $behavior_mode,
				'ts'               => $ts,
				'year'             => $year,
			)
		);

		if ( ! $token_data ) {
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'missing_or_expired_token' ) ) );
			return $this->spam_result( 'Missing or expired anti-spam token.' );
		}

		if ( isset( $token_data['field_names'] ) && $this->request_fields !== $token_data['field_names'] ) {
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'challenge_fields_mismatch' ) ) );
			return $this->spam_result( 'Honeypot marker does not match the issued token.' );
		}

		if ( empty( $token_data['unit_tag'] ) || $unit_tag !== $this->normalize_unit_tag( $token_data['unit_tag'] ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'token_unit_tag_mismatch', 'token_unit_tag' => isset( $token_data['unit_tag'] ) ? $this->normalize_unit_tag( $token_data['unit_tag'] ) : '' ) ) );
			return $this->spam_result( 'Form marker does not match the issued token.' );
		}

		if ( $this->form_id_mismatch( $contact_form, $unit_tag ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'contact_form_id_mismatch' ) ) );
			return $this->spam_result( __( 'Form marker does not match the submitted form.', 'berestov-anti-spam-for-contact-form-7' ) );
		}

		if ( empty( $token_data['created'] ) || ! is_numeric( $token_data['created'] ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'token_data_invalid', 'token_created' => isset( $token_data['created'] ) ? $token_data['created'] : '' ) ) );
			return $this->spam_result( 'Issued token data is invalid.' );
		}

		$token_age = time() - (int) $token_data['created'];
		$context['token_created'] = (int) $token_data['created'];
		$context['token_age'] = $token_age;
		if ( $token_age < 0 || $token_age > $this->max_age() ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'token_age_out_of_range' ) ) );
			return $this->spam_result( 'Issued token is outside the accepted age window.' );
		}

		if ( '' === $hp_name || $expected_hp_name !== $hp_name ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'honeypot_name_mismatch' ) ) );
			return $this->spam_result( 'Honeypot marker does not match the issued token.' );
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
			return $this->spam_result( 'Dynamic honeypot field is filled.' );
		}

		if ( '1' !== $js ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'js_marker_missing' ) ) );
			return $this->spam_result( 'JavaScript marker was not set.' );
		}

		if ( $year !== $q || $year !== $y || $year !== $d ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'year_markers_mismatch' ) ) );
			return $this->spam_result( 'JavaScript time markers do not match the current year.' );
		}

		if ( '1' !== $behavior || '' === $behavior_mode ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'behavior_marker_missing' ) ) );
			return $this->spam_result( 'Behavior marker was not set.' );
		}

		if ( ! in_array( $behavior_mode, $this->allowed_behavior_modes(), true ) ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'behavior_mode_invalid' ) ) );
			return $this->spam_result( 'Behavior marker mode is invalid.' );
		}

		if ( $ts <= 0 ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'timestamp_missing' ) ) );
			return $this->spam_result( 'Submission timestamp is missing.' );
		}

		$submit_age = time() - $ts;
		$context['submit_age'] = $submit_age;
		if ( $submit_age < $this->min_submit_age() || $submit_age > $this->max_age() ) {
			$this->consume_token( $token );
			$this->log_debug( 'check_request_spam', array_merge( $context, array( 'reason' => 'submit_age_out_of_range' ) ) );
			return $this->spam_result( 'Submission timestamp is outside the accepted age window.' );
		}

		$this->log_debug( 'check_request_pass', $context );
		return $result;
	}

	private function build_debug_context( $context ) {
		$context['request_uri'] = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$context['method'] = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$context['doing_ajax'] = ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ? '1' : '0';
		$context['is_admin'] = is_admin() ? '1' : '0';
		$context['remote_addr'] = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$context['user_agent'] = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		$context['post_keys'] = implode( ',', array_keys( $this->get_request_data()['post'] ) );
		return $context;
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
		if ( ! $this->is_debug_enabled() ) {
			return;
		}

		if ( ! is_array( $context ) ) {
			$context = array( 'value' => (string) $context );
		}

		$payload = array(
			'event' => sanitize_key( (string) $event ),
			'time'  => gmdate( 'c' ),
			'data'  => $context,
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
		$file = trailingslashit( $dir ) . 'bascf7-debug.log';
		$index_file = trailingslashit( $dir ) . 'index.php';
		$htaccess_file = trailingslashit( $dir ) . '.htaccess';

		if ( ! $wp_filesystem->is_dir( $dir ) ) {
			if ( ! $wp_filesystem->mkdir( $dir, FS_CHMOD_DIR ) ) {
				return false;
			}
		}

		if ( ! $wp_filesystem->exists( $index_file ) ) {
			$wp_filesystem->put_contents( $index_file, "<?php\n", FS_CHMOD_FILE );
		}

		if ( ! $wp_filesystem->exists( $htaccess_file ) ) {
			$wp_filesystem->put_contents( $htaccess_file, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n", FS_CHMOD_FILE );
		}

		$current = '';
		if ( $wp_filesystem->exists( $file ) ) {
			$current = $wp_filesystem->get_contents( $file );
			if ( false === $current ) {
				$current = '';
			}
		}

		$max_size = 1048576;
		if ( strlen( $current ) > $max_size ) {
			$current = substr( $current, -524288 );
		}

		return (bool) $wp_filesystem->put_contents( $file, $current . $line, FS_CHMOD_FILE );
	}

	private function spam_result( $reason ) {
		return array(
			'spam'   => true,
			'reason' => (string) $reason,
		);
	}
}
