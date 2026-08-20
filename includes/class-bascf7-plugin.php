<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BASCF7_Plugin {

	private static $instance = null;
	private $admin = null;
	private $antispam = null;
	private $comments = null;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		$this->admin = new BASCF7_Admin();
		$this->antispam = new BASCF7_Antispam();
		$this->comments = new BASCF7_Comments();

		register_activation_hook( BASCF7_FILE, array( $this, 'activate' ) );

		add_action( 'plugins_loaded', array( $this, 'bootstrap' ), 20 );
	}

	public function activate() {
		if ( false === get_option( BASCF7_Admin::OPTION_ENABLED, false ) ) {
			add_option( BASCF7_Admin::OPTION_ENABLED, '1' );
		}

		if ( false === get_option( BASCF7_Admin::OPTION_DEBUG, false ) ) {
			add_option( BASCF7_Admin::OPTION_DEBUG, '0' );
		}

		if ( false === get_option( BASCF7_Admin::OPTION_COMMENTS_ENABLED, false ) ) {
			add_option( BASCF7_Admin::OPTION_COMMENTS_ENABLED, '0' );
		}

		if ( false === get_option( BASCF7_Admin::OPTION_STATS, false ) ) {
			add_option( BASCF7_Admin::OPTION_STATS, BASCF7_Stats::default_stats() );
		}

		if ( false === get_option( BASCF7_Admin::OPTION_STATS_COMMENTS, false ) ) {
			add_option( BASCF7_Admin::OPTION_STATS_COMMENTS, BASCF7_Stats::default_stats() );
		}

		$this->maybe_prepare_log_dir();
	}

	private function maybe_prepare_log_dir() {
		if ( ! function_exists( 'WP_Filesystem' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! function_exists( 'WP_Filesystem' ) ) {
			return;
		}

		global $wp_filesystem;

		if ( ! WP_Filesystem() || ! is_object( $wp_filesystem ) ) {
			return;
		}

		$dir = trailingslashit( BASCF7_DIR ) . 'logs';
		if ( ! $wp_filesystem->is_dir( $dir ) ) {
			$wp_filesystem->mkdir( $dir, FS_CHMOD_DIR );
		}
	}

	public function get_plugin_data() {
		static $data = null;

		if ( null !== $data ) {
			return $data;
		}

		$data = array(
			'Name'    => 'Berestov Anti-spam for Contact Form 7',
			'Version' => BASCF7_VERSION,
		);

		if ( function_exists( 'get_file_data' ) ) {
			$header = get_file_data(
				BASCF7_FILE,
				array(
					'Name'    => 'Plugin Name',
					'Version' => 'Version',
				)
			);

			if ( ! empty( $header['Name'] ) ) {
				$data['Name'] = $header['Name'];
			}

			if ( ! empty( $header['Version'] ) ) {
				$data['Version'] = $header['Version'];
			}
		}
		return $data;
	}


	public function bootstrap() {
		$this->admin->init();
		$this->antispam->init();
		$this->comments->init();

		if ( $this->admin->is_enabled() && ! $this->is_cf7_available() ) {
			add_action( 'admin_notices', array( $this, 'cf7_missing_notice' ) );
		}
	}

	public function is_cf7_available() {
		return class_exists( 'WPCF7_ContactForm' ) || function_exists( 'wpcf7_contact_form' );
	}

	public function cf7_missing_notice() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		echo '<div class="notice notice-warning"><p>';
		echo esc_html__( 'Berestov Anti-spam for Contact Form 7 is active, but Contact Form 7 was not detected.', 'berestov-anti-spam-for-contact-form-7' );
		echo '</p></div>';
	}
}
