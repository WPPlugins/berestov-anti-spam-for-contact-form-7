<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BASCF7_Comments {

		const COMMENT_UNIT_TAG_FIELD = '_bascf7_comment_unit_tag';

	private $script_enqueued = false;
	private $request_data = null;
	private $request_fields = null;
	private $challenge_cache = array();
	private $token_claimed = false;
	private $pending_post_id = 0;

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
			'nonce' => wp_create_nonce( BASCF7_Antispam::AJAX_ACTION ),
			'refreshError' => __( 'Could not refresh form protection. Please try again.', 'berestov-anti-spam-for-contact-form-7' ),
			'changedError' => __( 'The form has changed. Please submit it again.', 'berestov-anti-spam-for-contact-form-7' ),
			'maxAge' => BASCF7_Core::max_age(),
			'minAge' => BASCF7_Core::min_submit_age(),
			'refreshEvents' => array( 'wpcf7invalid','wpcf7spam','wpcf7mailsent','wpcf7mailfailed','wpcf7aborted' ),
		) );
	}

	private function controls_html( $unit_tag, $challenge ) {
		$items = $challenge ? $challenge['items'] : BASCF7_Core::placeholder_items();
		$controls  = '<span class="bascf7-controls" data-bascf7-controls="1" data-bascf7-unit-tag="' . esc_attr( $unit_tag ) . '" data-bascf7-ready="' . ( $challenge ? '1' : '0' ) . '">';
		$controls .= '<span style="display:none !important; visibility:hidden !important; margin:0 !important; padding:0 !important; position:absolute !important; left:-9999px !important;" aria-hidden="true">';
		$controls .= '<input type="text" data-bascf7-field="1" name="' . esc_attr( $items[0][0] ) . '" value="" autocomplete="new-password" autocapitalize="off" spellcheck="false" inputmode="text" tabindex="-1" />';
		$controls .= '</span>';
		foreach ( array_slice( $items, 1 ) as $item ) {
			$controls .= '<input type="hidden" data-bascf7-field="1" name="' . esc_attr( $item[0] ) . '" value="' . esc_attr( $item[1] ) . '" />';
		}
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
				'data-bascf7-field' => true,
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

		$this->request_fields = BASCF7_Core::resolve_fields( $_POST );
		foreach ( $this->allowed_request_keys() as $bascf7_key ) {
			$posted_key = isset( $this->request_fields[ $bascf7_key ] ) ? $this->request_fields[ $bascf7_key ] : $bascf7_key;
			if ( ! isset( $_POST[ $posted_key ] ) ) {
				continue;
			}
			$bascf7_value = wp_unslash( $_POST[ $posted_key ] );
			if ( ! is_string( $bascf7_value ) ) {
				continue;
			}
			$this->request_data['post'][ $bascf7_key ] = in_array( $bascf7_key, BASCF7_Core::field_keys(), true )
				? BASCF7_Core::validate_control_value( $bascf7_key, $bascf7_value )
				: ( preg_match( '/^[0-9]{1,20}$/D', $bascf7_value ) ? $bascf7_value : '' );
		}

		$bascf7_hp_name = isset( $this->request_data['post'][ BASCF7_Antispam::HP_NAME_FIELD ] ) ? $this->sanitize_hp_name( $this->request_data['post'][ BASCF7_Antispam::HP_NAME_FIELD ] ) : '';
		if ( '' !== $bascf7_hp_name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public comment anti-spam request, validated dynamic honeypot key check only.
			if ( isset( $_POST[ $bascf7_hp_name ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotValidated, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Public comment anti-spam request, validated dynamic honeypot key sanitized below.
				$this->request_data['post'][ $bascf7_hp_name ] = is_string( $_POST[ $bascf7_hp_name ] ) && '' === trim( wp_unslash( $_POST[ $bascf7_hp_name ] ), " \t\n\r" ) ? '' : '1';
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

	private function check_request( $post_id ) {
		$unit_tag = preg_replace( '/[^-_:a-zA-Z0-9]/', '', (string) $this->request_post( self::COMMENT_UNIT_TAG_FIELD ) );
		$token = $this->sanitize_token( $this->request_post( BASCF7_Antispam::TOKEN_FIELD ) );
		$token_data = $this->get_token_data( $token );
		$hp_name = $this->sanitize_hp_name( $this->request_post( BASCF7_Antispam::HP_NAME_FIELD ) );
		$expected = $token_data && isset( $token_data['field_names']['honeypot'] ) ? $token_data['field_names']['honeypot'] : $this->honeypot_name( $unit_tag, $token );
		$year = $token_data && isset( $token_data['created'] ) && is_numeric( $token_data['created'] )
			? gmdate( 'Y', (int) $token_data['created'] ) : gmdate( 'Y' );
		if ( ! $token_data ) { return $this->spam_result( __( 'Missing or expired anti-spam token.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		if ( isset( $token_data['field_names'] ) && $this->request_fields !== $token_data['field_names'] ) { return $this->spam_result( __( 'Honeypot marker does not match the issued token.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		if ( empty( $token_data['unit_tag'] ) || $unit_tag !== preg_replace( '/[^-_:a-zA-Z0-9]/', '', (string) $token_data['unit_tag'] ) ) { $this->consume_token( $token ); return $this->spam_result( __( 'Form marker does not match the issued token.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		if ( ! $post_id || 'comment-form-' . $post_id !== $unit_tag ) {
			return $this->spam_result( __( 'The comment form does not match this post.', 'berestov-anti-spam-for-contact-form-7' ) );
		}
		$token_age = BASCF7_Core::token_age( $token_data );
		if ( $token_age < $this->min_submit_age() || $token_age > $this->max_age() ) { $this->consume_token( $token ); return $this->spam_result( __( 'Issued token is outside the accepted age window.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		if ( '' === $hp_name || $expected !== $hp_name ) { $this->consume_token( $token ); return $this->spam_result( __( 'Honeypot marker does not match the issued token.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		if ( ! isset( $_POST[ $expected ] ) || ! is_string( $_POST[ $expected ] ) ) {
			$this->consume_token( $token );
			return $this->spam_result( __( 'Dynamic honeypot field is missing.', 'berestov-anti-spam-for-contact-form-7' ) );
		}
		if ( '' !== trim( (string) $this->request_post( $expected ) ) ) { $this->consume_token( $token ); return $this->spam_result( __( 'Dynamic honeypot field is filled.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		if ( isset( $token_data['protocol'] ) && in_array( $token_data['protocol'], array( 3, 4 ), true ) ) {
			$values = isset( $token_data['control_values'] ) && is_array( $token_data['control_values'] ) ? $token_data['control_values'] : array();
			foreach ( array( BASCF7_Antispam::Q_FIELD, BASCF7_Antispam::JS_FIELD, BASCF7_Antispam::Y_FIELD, BASCF7_Antispam::D_FIELD ) as $key ) {
				if ( ! isset( $values[ $key ] ) || ! is_string( $values[ $key ] ) || ! hash_equals( $values[ $key ], trim( (string) $this->request_post( $key ) ) ) ) {
					$this->consume_token( $token );
					return $this->spam_result( __( 'Anti-spam control values do not match the issued token.', 'berestov-anti-spam-for-contact-form-7' ) );
				}
			}
		} else {
			if ( '1' !== trim( (string) $this->request_post( BASCF7_Antispam::JS_FIELD ) ) ) { $this->consume_token( $token ); return $this->spam_result( __( 'JavaScript marker was not set.', 'berestov-anti-spam-for-contact-form-7' ) ); }
			if ( $year !== trim( (string) $this->request_post( BASCF7_Antispam::Q_FIELD ) ) || $year !== trim( (string) $this->request_post( BASCF7_Antispam::Y_FIELD ) ) || $year !== trim( (string) $this->request_post( BASCF7_Antispam::D_FIELD ) ) ) { $this->consume_token( $token ); return $this->spam_result( __( 'JavaScript time markers do not match the current year.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		}
		if ( '1' !== trim( (string) $this->request_post( BASCF7_Antispam::B_FIELD ) ) || '' === $this->sanitize_behavior_mode( $this->request_post( BASCF7_Antispam::BM_FIELD ) ) ) { $this->consume_token( $token ); return $this->spam_result( __( 'Behavior marker was not set.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		$ts = absint( $this->request_post( BASCF7_Antispam::TS_FIELD ) );
		if ( $ts <= 0 ) { $this->consume_token( $token ); return $this->spam_result( __( 'Submission timestamp is missing.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		$submit_age = time() - $ts;
		if ( $submit_age < 0 || $submit_age > $this->max_age() || ( isset( $token_data['issued_at'] ) && $ts !== (int) $token_data['created'] ) ) { $this->consume_token( $token ); return $this->spam_result( __( 'Submission timestamp is outside the accepted age window.', 'berestov-anti-spam-for-contact-form-7' ) ); }
		return array( 'spam' => false, 'reason' => '' );
	}

	private function has_comment_fields() {
		foreach ( array_keys( $_POST ) as $key ) {
			if ( self::COMMENT_UNIT_TAG_FIELD === $key || BASCF7_Antispam::TOKEN_FIELD === $key
				|| ( is_string( $key ) && preg_match( '/^_?f[a-f0-9]{20}$/D', $key ) ) ) {
				return true;
			}
		}
		return false;
	}

	public function preprocess_comment( $commentdata ) {
		if ( ! $this->is_enabled() || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $commentdata;
		}
		if ( wp_doing_ajax() && ! $this->has_comment_fields() ) {
			return $commentdata;
		}
		$post_id = isset( $commentdata['comment_post_ID'] ) ? absint( $commentdata['comment_post_ID'] ) : 0;
		$result = $this->check_request( $post_id );
		if ( empty( $result['spam'] ) ) {
			$this->token_claimed = false;
			$this->pending_post_id = $post_id;
			add_filter( 'pre_comment_approved', array( $this, 'claim_comment_token' ), PHP_INT_MAX, 2 );
			return $commentdata;
		}
		BASCF7_Stats::record( 'comments', true );
		$this->log_debug( 'comment_check_spam', $this->build_log_context( $result ) );
		$this->consume_current_request_token();
		wp_die( esc_html( $this->comment_block_message( $result ) ), esc_html__( 'Comment blocked', 'berestov-anti-spam-for-contact-form-7' ), array( 'response' => 403 ) );
	}

	public function claim_comment_token( $approved, $commentdata ) {
		remove_filter( 'pre_comment_approved', array( $this, 'claim_comment_token' ), PHP_INT_MAX );
		if ( is_wp_error( $approved ) ) {
			return $approved;
		}

		if ( ! isset( $commentdata['comment_post_ID'] ) || $this->pending_post_id !== absint( $commentdata['comment_post_ID'] ) ) {
			BASCF7_Stats::record( 'comments', true );
			$this->consume_current_request_token();
			return new WP_Error( 'bascf7_post', __( 'The comment form does not match this post.', 'berestov-anti-spam-for-contact-form-7' ), 403 );
		}
		$context = $this->build_log_context( array() );
		$claimed = BASCF7_Core::claim_token( $this->request_post( BASCF7_Antispam::TOKEN_FIELD ) );
		BASCF7_Stats::record( 'comments', true !== $claimed );
		if ( true !== $claimed ) {
			$reason = false === $claimed
				? __( 'Anti-spam token has already been used.', 'berestov-anti-spam-for-contact-form-7' )
				: __( 'Could not verify the anti-spam token. Please try again.', 'berestov-anti-spam-for-contact-form-7' );
			$context['reason'] = $reason;
			$this->log_debug( 'comment_check_spam', $context );
			return new WP_Error( 'bascf7_token', $this->comment_block_message( $this->spam_result( $reason ) ), 403 );
		}
		$this->token_claimed = true;
		$this->log_debug( 'comment_check_pass', $context );
		return $approved;
	}

	private function build_log_context( $result ) {
		if ( ! BASCF7_Core::is_debug_enabled() ) {
			return array();
		}
		$token = $this->sanitize_token( $this->request_post( BASCF7_Antispam::TOKEN_FIELD ) );
		$data = $this->get_token_data( $token );
		$ts = absint( $this->request_post( BASCF7_Antispam::TS_FIELD ) );
		return array(
			'token_present' => '' !== $token ? '1' : '0',
			'token_length'  => strlen( $token ),
			'token_found'   => $data ? '1' : '0',
			'token_age'     => BASCF7_Core::token_age( $data ),
			'submit_age'    => $ts > 0 ? time() - $ts : -1,
			'doing_ajax'    => wp_doing_ajax() ? '1' : '0',
			'is_admin'      => is_admin() ? '1' : '0',
			'reason'        => isset( $result['reason'] ) ? (string) $result['reason'] : '',
		);
	}

	private function log_debug( $event, $data ) {
		BASCF7_Core::log_debug( $event, $data );
	}

	private function comment_block_message( $result ) {
		if ( ! empty( $result['reason'] ) ) {
			/* translators: %s: anti-spam block reason. */
			return sprintf( __( 'Anti-spam protection was triggered. %s', 'berestov-anti-spam-for-contact-form-7' ), (string) $result['reason'] );
		}
		return __( 'Anti-spam protection was triggered. Please reload the page and try again.', 'berestov-anti-spam-for-contact-form-7' );
	}

	public function comment_post( $comment_id, $approved, $commentdata ) {
		if ( ! $this->is_enabled() || $this->token_claimed || ! $this->pending_post_id ) {
			return;
		}
		$this->consume_current_request_token();
	}
}
