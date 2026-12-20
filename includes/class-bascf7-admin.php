<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class BASCF7_Admin {

	const OPTION_ENABLED = 'bascf7_enabled';
	const OPTION_DEBUG = 'bascf7_debug_logging';
	const OPTION_COMMENTS_ENABLED = 'bascf7_comments_enabled';
	const OPTION_STATS = 'bascf7_stats';
	const OPTION_STATS_COMMENTS = 'bascf7_stats_comments';
	const PAGE_SLUG = 'bascf7-settings';

	public function init() {
		add_action( 'admin_menu', array( $this, 'admin_menu' ) );
		add_action( 'admin_init', array( $this, 'handle_save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin_enqueue_scripts' ) );
		add_filter( 'plugin_action_links_' . BASCF7_BASENAME, array( $this, 'plugin_action_links' ) );
	}

	public function admin_menu() {
		add_options_page(
			__( 'CF7 Anti-spam', 'berestov-anti-spam-for-contact-form-7' ),
			__( 'CF7 Anti-spam', 'berestov-anti-spam-for-contact-form-7' ),
			'manage_options',
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	public function admin_enqueue_scripts( $hook_suffix ) {
		if ( 'settings_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'bascf7-admin',
			BASCF7_URL . 'assets/css/admin.css',
			array(),
			BASCF7_VERSION
		);

		wp_register_script(
			'bascf7-admin',
			BASCF7_URL . 'assets/js/bascf7-admin.js',
			array(),
			BASCF7_VERSION,
			true
		);
		wp_enqueue_script( 'bascf7-admin' );
	}

	public function plugin_action_links( $links ) {
		$settings_link = '<a href="' . esc_url( admin_url( 'options-general.php?page=' . self::PAGE_SLUG ) ) . '">' . esc_html__( 'Settings', 'berestov-anti-spam-for-contact-form-7' ) . '</a>';
		array_unshift( $links, $settings_link );
		return $links;
	}

	public function is_enabled() {
		return '1' === (string) get_option( self::OPTION_ENABLED, '1' );
	}

	public function is_debug_enabled() {
		return BASCF7_Core::is_debug_enabled();
	}

	public function is_comments_enabled() {
		return '1' === (string) get_option( self::OPTION_COMMENTS_ENABLED, '0' );
	}

	public function handle_save() {
		if ( ! is_admin() || ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is verified immediately below for settings save.
		if ( isset( $_POST['bascf7_settings_submit'] ) ) {
			$this->verify_admin_nonce( 'bascf7_save_settings', 'bascf7_nonce' );

			$options = array( self::OPTION_ENABLED, self::OPTION_DEBUG, self::OPTION_COMMENTS_ENABLED );
			$settings = array();
			foreach ( $options as $option ) {
				if ( ! isset( $_POST[ $option ] ) ) {
					$settings[ $option ] = '0';
					continue;
				}
				if ( ! is_string( $_POST[ $option ] ) || ! in_array( wp_unslash( $_POST[ $option ] ), array( '0', '1' ), true ) ) {
					wp_die( esc_html__( 'Invalid setting.', 'berestov-anti-spam-for-contact-form-7' ), '', array( 'response' => 400 ) );
				}
				$settings[ $option ] = '1' === wp_unslash( $_POST[ $option ] ) ? '1' : '0';
			}
			foreach ( $settings as $option => $value ) {
				update_option( $option, $value );
			}

			foreach ( $settings as $option => $value ) {
				if ( $value !== (string) get_option( $option ) ) {
					wp_die( esc_html__( 'Could not save all settings. Please try again.', 'berestov-anti-spam-for-contact-form-7' ), '', array( 'response' => 503 ) );
				}
			}

			$log_status = BASCF7_Core::migrate_debug_log();
			$this->redirect_with_notice( 'bascf7-updated', '1', $log_status );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce is verified immediately below for stats reset.
		if ( isset( $_POST['bascf7_reset_stats_submit'] ) ) {
			$this->verify_admin_nonce( 'bascf7_reset_stats', 'bascf7_reset_nonce' );
			if ( ! BASCF7_Stats::reset( 'cf7' ) ) {
				wp_die( esc_html__( 'Could not reset statistics. Please try again.', 'berestov-anti-spam-for-contact-form-7' ), '', array( 'response' => 503 ) );
			}
			$this->redirect_with_notice( 'bascf7-stats-reset', '1' );
		}

		if ( isset( $_POST['bascf7_reset_comment_stats_submit'] ) ) {
			$this->verify_admin_nonce( 'bascf7_reset_comment_stats', 'bascf7_reset_comment_nonce' );
			if ( ! BASCF7_Stats::reset( 'comments' ) ) {
				wp_die( esc_html__( 'Could not reset statistics. Please try again.', 'berestov-anti-spam-for-contact-form-7' ), '', array( 'response' => 503 ) );
			}
			$this->redirect_with_notice( 'bascf7-comment-stats-reset', '1' );
		}

		return;
	}


	private function verify_admin_nonce( $action, $key ) {
		if ( ! isset( $_POST[ $key ], $_REQUEST[ $key ] ) || ! is_string( $_POST[ $key ] ) ||
			! is_string( $_REQUEST[ $key ] ) || $_POST[ $key ] !== $_REQUEST[ $key ] ) {
			wp_nonce_ays( $action );
		}
		check_admin_referer( $action, $key );
	}

	private function redirect_with_notice( $key, $value, $log_status = '' ) {
		$args = array(
			'page' => self::PAGE_SLUG,
			$key   => $value,
		);
		if ( in_array( $log_status, array( 'migrated', 'recovered', 'failed' ), true ) ) {
			$args['bascf7-log-status'] = $log_status;
		}
		$redirect = add_query_arg( $args, admin_url( 'options-general.php' ) );

		wp_safe_redirect( $redirect );
		exit;
	}

	public function get_stats( $module ) {
		return BASCF7_Stats::get_summary( $module );
	}

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$enabled = $this->is_enabled();
		$debug_enabled = $this->is_debug_enabled();
		$comments_enabled = $this->is_comments_enabled();
		$plugin_data = BASCF7_Plugin::instance()->get_plugin_data();
		$stats = $this->get_stats( 'cf7' );
		$comment_stats = $this->get_stats( 'comments' );
		?>
		<div class="wrap">
			<h1 class="bascf7-page-title">
				<span class="bascf7-page-title-text"><?php echo esc_html( $plugin_data['Name'] ); ?></span>
				<span class="bascf7-version-badge"><?php echo esc_html( 'v' . $plugin_data['Version'] ); ?></span>
			</h1>
			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success flag. ?>
			<?php if ( isset( $_GET['bascf7-updated'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Settings saved.', 'berestov-anti-spam-for-contact-form-7' ); ?></p></div>
				<?php $log_status = isset( $_GET['bascf7-log-status'] ) && is_string( $_GET['bascf7-log-status'] ) ? sanitize_key( wp_unslash( $_GET['bascf7-log-status'] ) ) : ''; ?>
				<?php if ( 'migrated' === $log_status ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Legacy diagnostic log migrated.', 'berestov-anti-spam-for-contact-form-7' ); ?></p></div>
				<?php elseif ( 'recovered' === $log_status ) : ?>
					<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Diagnostic log recovered.', 'berestov-anti-spam-for-contact-form-7' ); ?></p></div>
				<?php elseif ( 'failed' === $log_status ) : ?>
					<div class="notice notice-warning is-dismissible"><p><?php echo esc_html__( 'Could not check or update the diagnostic log. Verify filesystem access and save settings again.', 'berestov-anti-spam-for-contact-form-7' ); ?></p></div>
				<?php endif; ?>
			<?php endif; ?>
			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success flag. ?>
			<?php if ( isset( $_GET['bascf7-stats-reset'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Contact Form 7 statistics reset.', 'berestov-anti-spam-for-contact-form-7' ); ?></p></div>
			<?php endif; ?>
			<?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success flag. ?>
			<?php if ( isset( $_GET['bascf7-comment-stats-reset'] ) ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php echo esc_html__( 'Comment statistics reset.', 'berestov-anti-spam-for-contact-form-7' ); ?></p></div>
			<?php endif; ?>
			<div class="bascf7-card bascf7-settings-card">
			<form method="post" action="">
				<?php wp_nonce_field( 'bascf7_save_settings', 'bascf7_nonce' ); ?>
				<table class="form-table bascf7-form-table" role="presentation">
					<tbody>
						<tr>
							<th scope="row"><?php echo esc_html__( 'Contact Form 7 protection', 'berestov-anti-spam-for-contact-form-7' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="bascf7_enabled" value="1" <?php checked( $enabled, true ); ?> />
									<?php echo esc_html__( 'Enable protection for all Contact Form 7 forms', 'berestov-anti-spam-for-contact-form-7' ); ?>
								</label>
								<p class="description"><?php echo esc_html__( 'Uses layered anti-spam checks with front-end protection data loaded only where protected forms are rendered.', 'berestov-anti-spam-for-contact-form-7' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'Comment protection', 'berestov-anti-spam-for-contact-form-7' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="bascf7_comments_enabled" value="1" <?php checked( $comments_enabled, true ); ?> />
									<?php echo esc_html__( 'Enable protection for WordPress comments', 'berestov-anti-spam-for-contact-form-7' ); ?>
								</label>
								<p class="description"><?php echo esc_html__( 'Applies the same anti-spam layers to the native WordPress comment form when comments are open and the form is rendered.', 'berestov-anti-spam-for-contact-form-7' ); ?></p>
							</td>
						</tr>
						<tr>
							<th scope="row"><?php echo esc_html__( 'Debug logging', 'berestov-anti-spam-for-contact-form-7' ); ?></th>
							<td>
								<label>
									<input type="checkbox" name="bascf7_debug_logging" value="1" <?php checked( $debug_enabled, true ); ?> />
									<?php echo esc_html__( 'Enable detailed debug logging for anti-spam checks', 'berestov-anti-spam-for-contact-form-7' ); ?>
								</label>
								<p class="description"><?php echo esc_html__( 'Writes diagnostic entries to the plugin log file at /wp-content/plugins/berestov-anti-spam-for-contact-form-7/logs/bascf7-debug.php when the plugin directory is writable. Entries include troubleshooting details for protected requests.', 'berestov-anti-spam-for-contact-form-7' ); ?></p>
							</td>
						</tr>
					</tbody>
				</table>
				<?php submit_button( __( 'Save Settings', 'berestov-anti-spam-for-contact-form-7' ), 'primary', 'bascf7_settings_submit' ); ?>
			</form>
			</div>

			<?php if ( $enabled || $comments_enabled ) : ?>
			<div class="bascf7-stats">
				<div class="bascf7-stats-grid">
					<?php if ( $enabled ) : ?>
						<div class="bascf7-card bascf7-stats-card">
							<h2><?php echo esc_html__( 'Protection statistics (Contact Form 7)', 'berestov-anti-spam-for-contact-form-7' ); ?></h2>
							<?php $this->render_stats_table( $stats, 'cf7' ); ?>
						</div>
					<?php endif; ?>
					<?php if ( $comments_enabled ) : ?>
						<div class="bascf7-card bascf7-stats-card">
							<h2><?php echo esc_html__( 'Protection statistics (Comments)', 'berestov-anti-spam-for-contact-form-7' ); ?></h2>
							<?php $this->render_stats_table( $comment_stats, 'comments' ); ?>
						</div>
					<?php endif; ?>
				</div>
			</div>
			<?php endif; ?>
			<div class="bascf7-donate">
				<button type="button" class="button button-link" id="bascf7-donate-toggle" aria-expanded="false" aria-controls="bascf7-donate-wallet"><?php echo esc_html__( 'If you like this plugin, buy the author a cup of coffee', 'berestov-anti-spam-for-contact-form-7' ); ?></button>
				<div class="bascf7-donate-wallet" id="bascf7-donate-wallet" style="display:none;">
					<span class="bascf7-donate-label"><?php echo esc_html__( 'Wallet (ETH / USDT ERC-20):', 'berestov-anti-spam-for-contact-form-7' ); ?></span>
					<code>0x37385DA1388F2921583d4750FB44Def7D76cAb23</code>
				</div>
			</div>
		</div>
		<?php
	}
	private function render_stats_table( $stats, $module ) {
		$rows = array(
			'today' => __( 'Last 24 hours', 'berestov-anti-spam-for-contact-form-7' ),
			'7days' => __( 'Last 7 days', 'berestov-anti-spam-for-contact-form-7' ),
			'30days' => __( 'Last 30 days', 'berestov-anti-spam-for-contact-form-7' ),
			'all' => __( 'All time', 'berestov-anti-spam-for-contact-form-7' ),
		);
		?>
		<table class="widefat striped bascf7-stats-table">
			<thead><tr><th><?php echo esc_html__( 'Period', 'berestov-anti-spam-for-contact-form-7' ); ?></th><th><?php echo esc_html__( 'Passed', 'berestov-anti-spam-for-contact-form-7' ); ?></th><th><?php echo esc_html__( 'Blocked', 'berestov-anti-spam-for-contact-form-7' ); ?></th></tr></thead>
			<tbody>
			<?php foreach ( $rows as $key => $label ) : ?>
				<tr><td><?php echo esc_html( $label ); ?></td><td><?php echo esc_html( isset( $stats[ $key ]['passed'] ) ? absint( $stats[ $key ]['passed'] ) : 0 ); ?></td><td><?php echo esc_html( isset( $stats[ $key ]['blocked'] ) ? absint( $stats[ $key ]['blocked'] ) : 0 ); ?></td></tr>
			<?php endforeach; ?>
			</tbody>
		</table>
		<form method="post" action="" class="bascf7-stats-form">
			<?php if ( 'comments' === $module ) : ?>
				<?php wp_nonce_field( 'bascf7_reset_comment_stats', 'bascf7_reset_comment_nonce' ); ?>
				<p><input type="submit" name="bascf7_reset_comment_stats_submit" class="button button-secondary" value="<?php echo esc_attr__( 'Reset statistics', 'berestov-anti-spam-for-contact-form-7' ); ?>" /></p>
			<?php else : ?>
				<?php wp_nonce_field( 'bascf7_reset_stats', 'bascf7_reset_nonce' ); ?>
				<p><input type="submit" name="bascf7_reset_stats_submit" class="button button-secondary" value="<?php echo esc_attr__( 'Reset statistics', 'berestov-anti-spam-for-contact-form-7' ); ?>" /></p>
			<?php endif; ?>
		</form>
		<?php
	}

}
