<?php
/**
 * LH_GHP_Admin
 *
 * Handles everything UI-side: settings storage form, plugin scanning,
 * menu registration, and form-post actions for pushing Peter's own plugins.
 *
 * On Multisite: registers under the Network Admin Settings menu.
 * On single-site: registers under the normal Tools menu.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Admin {

	use LH_GHP_Identity;

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		if ( is_multisite() ) {
			add_action( 'network_admin_menu',    [ $this, 'register_menu' ] );
			add_action( 'network_admin_notices', [ $this, 'show_notice' ] );
		} else {
			add_action( 'admin_menu',    [ $this, 'register_menu' ] );
			add_action( 'admin_notices', [ $this, 'show_notice' ] );
		}

		add_action( 'admin_post_lh_ghp_save_settings',   [ $this, 'handle_save_settings' ] );
		add_action( 'admin_post_lh_ghp_push',            [ $this, 'handle_push' ] );
		add_action( 'admin_post_lh_ghp_refresh_version', [ $this, 'handle_refresh_version' ] );
	}

	// -------------------------------------------------------------------------
	// Menu
	// -------------------------------------------------------------------------

	public function register_menu(): void {
		$parent = is_multisite() ? 'settings.php' : 'tools.php';
		add_submenu_page(
			$parent,
			self::plugin_name(),
			self::plugin_name(),
			'install_plugins',
			self::return_plugin_namespace(),
			[ $this, 'render_page' ]
		);
	}

	// -------------------------------------------------------------------------
	// Plugin scanner (own repos)
	// -------------------------------------------------------------------------

	/**
	 * Return all plugins that have a README.md in their directory.
	 *
	 * @return array<string, array{ name: string, version: string, sha: string, date: string, github_version: string }>
	 */
	private function get_publishable_plugins(): array {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$settings = LH_GHP_Settings::get_instance();
		$own_repo = LH_GHP_Own_Repo::get_instance();
		$org      = $settings->get_org();
		$result   = [];

		foreach ( get_plugins() as $plugin_file => $data ) {
			$slug = dirname( $plugin_file );
			if ( '.' === $slug ) {
				continue; // single-file plugin, skip
			}

			$plugin_dir = WP_PLUGIN_DIR . '/' . $slug;
			if ( ! file_exists( $plugin_dir . '/README.md' ) && ! file_exists( $plugin_dir . '/readme.md' ) ) {
				continue;
			}

			[ $sha, $date ] = ( new LH_GHP_Git( $slug, $settings->get_pat(), $org ) )->last_commit();

			$result[ $slug ] = [
				'name'           => $data['Name'],
				'version'        => $data['Version'],
				'sha'            => $sha,
				'date'           => $date,
				'github_version' => $own_repo->get_github_version( $slug, $org ),
			];
		}

		ksort( $result );
		return $result;
	}

	// -------------------------------------------------------------------------
	// Form handlers
	// -------------------------------------------------------------------------

	public function handle_save_settings(): void {
		$this->check_permissions();
		check_admin_referer( 'lh_ghp_settings' );

		$settings = LH_GHP_Settings::get_instance();
		$settings->update_secret( LH_GHP_Settings::OPTION_PAT, sanitize_text_field( wp_unslash( $_POST['lh_ghp_pat'] ?? '' ) ) );
		$settings->update_secret( LH_GHP_Settings::OPTION_ORG, sanitize_text_field( wp_unslash( $_POST['lh_ghp_org'] ?? '' ) ) );

		delete_transient( 'lh_ghp_auth_login' );

		wp_safe_redirect( $this->page_url( [ 'saved' => '1' ] ) );
		exit;
	}

	public function handle_push(): void {
		$this->check_permissions();
		check_admin_referer( 'lh_ghp_push' );

		$slug   = sanitize_text_field( wp_unslash( $_POST['slug'] ?? '' ) );
		$action = sanitize_text_field( wp_unslash( $_POST['push_action'] ?? 'update' ) ); // 'publish' or 'update'

		if ( ! $slug ) {
			wp_safe_redirect( $this->page_url( [ 'error' => 'missing_slug' ] ) );
			exit;
		}

		$plugin_dir = WP_PLUGIN_DIR . '/' . $slug;

		if ( ! is_dir( $plugin_dir ) || ( ! file_exists( $plugin_dir . '/README.md' ) && ! file_exists( $plugin_dir . '/readme.md' ) ) ) {
			wp_safe_redirect( $this->page_url( [ 'error' => 'invalid_plugin' ] ) );
			exit;
		}

		$settings = LH_GHP_Settings::get_instance();
		$own_repo = LH_GHP_Own_Repo::get_instance();
		$pat      = $settings->get_pat();
		$org      = $settings->get_org();

		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$description   = '';
		$local_version = '';
		foreach ( get_plugins() as $file => $data ) {
			if ( dirname( $file ) === $slug ) {
				$description   = $data['Description'];
				$local_version = $data['Version'];
				break;
			}
		}

		$github_version = $own_repo->fetch_github_version_live( $slug, $org );
		if ( $github_version && $local_version && $github_version === $local_version ) {
			set_transient( 'lh_ghp_result_' . get_current_user_id(), [
				'success' => false,
				'output'  => "v{$local_version} is already on GitHub — nothing to push. Increment the version before pushing.",
			], 60 );
			wp_safe_redirect( $this->page_url() );
			exit;
		}

		$create_result = $own_repo->maybe_create_repo_public( $slug, $org, $description );
		if ( is_wp_error( $create_result ) ) {
			set_transient( 'lh_ghp_result_' . get_current_user_id(), [
				'success' => false,
				'output'  => $create_result->get_error_message(),
			], 60 );
			wp_safe_redirect( $this->page_url() );
			exit;
		}

		$message = ( 'publish' === $action ) ? 'Initial publish via ' . self::plugin_name() : 'Update via ' . self::plugin_name();
		$git     = new LH_GHP_Git( $slug, $pat, $org );
		$result  = $git->push( $message );

		$own_repo->clear_github_version_cache( $slug );

		set_transient( 'lh_ghp_result_' . get_current_user_id(), $result, 60 );

		wp_safe_redirect( $this->page_url() );
		exit;
	}

	public function handle_refresh_version(): void {
		$this->check_permissions();
		check_admin_referer( 'lh_ghp_refresh_version' );

		$slug = sanitize_text_field( wp_unslash( $_POST['slug'] ?? '' ) );
		if ( $slug ) {
			LH_GHP_Own_Repo::get_instance()->clear_github_version_cache( $slug );
		}

		wp_safe_redirect( $this->page_url() );
		exit;
	}

	// -------------------------------------------------------------------------
	// Notices
	// -------------------------------------------------------------------------

	public function show_notice(): void {
		$result = get_transient( 'lh_ghp_result_' . get_current_user_id() );
		if ( ! $result ) {
			return;
		}
		delete_transient( 'lh_ghp_result_' . get_current_user_id() );

		$class   = $result['success'] ? 'notice-success' : 'notice-error';
		$message = nl2br( esc_html( $result['output'] ) );
		printf(
			'<div class="notice %s is-dismissible"><p>%s</p></div>',
			esc_attr( $class ),
			wp_kses_post( $message )
		);
	}

	// -------------------------------------------------------------------------
	// Render
	// -------------------------------------------------------------------------

	public function render_page(): void {
		$this->check_permissions();
		$settings = LH_GHP_Settings::get_instance();
		$plugins  = $settings->is_configured() ? $this->get_publishable_plugins() : [];
		$org      = $settings->get_org();
		$td       = self::return_plugin_text_domain();
		?>
		<div class="wrap">
			<h1><?php echo esc_html( self::plugin_name() ); ?> <small style="font-weight:normal;color:#777;">v<?php echo esc_html( self::plugin_version() ); ?></small></h1>

			<?php if ( isset( $_GET['saved'] ) ) : // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only UI flag, no state change; the actual save is nonce-verified in handle_save_settings(). ?>
				<div class="notice notice-success is-dismissible">
					<p><?php esc_html_e( 'Settings saved.', 'lh-github-publisher' ); ?></p>
				</div>
			<?php endif; ?>

			<h2><?php esc_html_e( 'Settings', 'lh-github-publisher' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'lh_ghp_settings' ); ?>
				<input type="hidden" name="action" value="lh_ghp_save_settings">
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">
							<label for="lh_ghp_pat"><?php esc_html_e( 'GitHub Personal Access Token', 'lh-github-publisher' ); ?></label>
						</th>
						<td>
							<input type="password" id="lh_ghp_pat" name="lh_ghp_pat"
								value="<?php echo esc_attr( $settings->get_pat() ); ?>"
								class="regular-text" autocomplete="new-password">
							<p class="description"><?php esc_html_e( 'Needs repo scope (plus workflow if targeting Actions files). Stored encrypted in site options.', 'lh-github-publisher' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="lh_ghp_org"><?php esc_html_e( 'Default GitHub Org (for own plugins)', 'lh-github-publisher' ); ?></label>
						</th>
						<td>
							<input type="text" id="lh_ghp_org" name="lh_ghp_org"
								value="<?php echo esc_attr( $org ); ?>"
								class="regular-text" placeholder="e.g. lhero-org">
						</td>
					</tr>
				</table>
				<?php submit_button( __( 'Save Settings', 'lh-github-publisher' ) ); ?>
			</form>

			<?php if ( ! $settings->is_configured() ) : ?>
				<div class="notice notice-warning inline">
					<p><?php esc_html_e( 'Configure your GitHub token and org above to get started.', 'lh-github-publisher' ); ?></p>
				</div>
			<?php elseif ( empty( $plugins ) ) : ?>
				<p><?php esc_html_e( 'No plugins with a README.md found.', 'lh-github-publisher' ); ?></p>
			<?php else : ?>

				<h2><?php esc_html_e( 'Your Plugins', 'lh-github-publisher' ); ?></h2>
				<p class="description" style="margin-bottom:1rem;">
					<?php esc_html_e( 'Disk is canonical. Publish creates the GitHub repo and pushes. Update force-pushes current files.', 'lh-github-publisher' ); ?>
				</p>

				<table class="wp-list-table widefat fixed striped">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Plugin', 'lh-github-publisher' ); ?></th>
							<th><?php esc_html_e( 'Local', 'lh-github-publisher' ); ?></th>
							<th><?php esc_html_e( 'GitHub', 'lh-github-publisher' ); ?></th>
							<th><?php esc_html_e( 'Status', 'lh-github-publisher' ); ?></th>
							<th><?php esc_html_e( 'Repository', 'lh-github-publisher' ); ?></th>
							<th><?php esc_html_e( 'Last Push', 'lh-github-publisher' ); ?></th>
							<th><?php esc_html_e( 'Action', 'lh-github-publisher' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $plugins as $slug => $plugin ) :
							$repo_url     = "https://github.com/{$org}/{$slug}";
							$is_published = ! empty( $plugin['sha'] );
						?>
						<tr>
							<td>
								<strong><?php echo esc_html( $plugin['name'] ); ?></strong>
								<div class="row-actions"><span><?php echo esc_html( $slug ); ?></span></div>
							</td>
							<td><?php echo esc_html( $plugin['version'] ); ?></td>
							<td>
								<?php if ( $plugin['github_version'] ) : ?>
									<?php echo esc_html( $plugin['github_version'] ); ?>
								<?php else : ?>
									&mdash;
								<?php endif; ?>
							</td>
							<td>
								<?php
								if ( $is_published && $plugin['github_version'] ) {
									if ( version_compare( $plugin['version'], $plugin['github_version'], '>' ) ) {
										echo '<span style="color:#d63638;">&#9650; Ahead</span>';
									} elseif ( version_compare( $plugin['version'], $plugin['github_version'], '<' ) ) {
										echo '<span style="color:#dba617;">&#9660; Behind</span>';
									} else {
										echo '<span style="color:#00a32a;">&#10003; In sync</span>';
									}
								} else {
									echo '&mdash;';
								}
								?>
								<?php if ( $is_published ) : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline;margin-left:6px;">
										<?php wp_nonce_field( 'lh_ghp_refresh_version' ); ?>
										<input type="hidden" name="action" value="lh_ghp_refresh_version">
										<input type="hidden" name="slug" value="<?php echo esc_attr( $slug ); ?>">
										<button type="submit" class="button-link" style="font-size:11px;color:#999;"><?php esc_html_e( '&#8635;', 'lh-github-publisher' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $is_published ) : ?>
									<a href="<?php echo esc_url( $repo_url ); ?>" target="_blank" rel="noopener">
										<?php echo esc_html( $org . '/' . $slug ); ?>
									</a>
								<?php else : ?>
									<span style="color:#999;"><?php esc_html_e( 'Not published', 'lh-github-publisher' ); ?></span>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $plugin['sha'] ) : ?>
									<code><?php echo esc_html( $plugin['sha'] ); ?></code>
									<br><small style="color:#777;"><?php echo esc_html( $plugin['date'] ); ?></small>
								<?php else : ?>
									&mdash;
								<?php endif; ?>
							</td>
							<td>
								<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
									<?php wp_nonce_field( 'lh_ghp_push' ); ?>
									<input type="hidden" name="action" value="lh_ghp_push">
									<input type="hidden" name="slug" value="<?php echo esc_attr( $slug ); ?>">
									<input type="hidden" name="push_action" value="<?php echo $is_published ? 'update' : 'publish'; ?>">
									<button type="submit" class="button <?php echo $is_published ? 'button-secondary' : 'button-primary'; ?>">
										<?php echo $is_published ? esc_html__( 'Update', 'lh-github-publisher' ) : esc_html__( 'Publish', 'lh-github-publisher' ); ?>
									</button>
								</form>
							</td>
						</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

			<?php endif; ?>
		</div>
		<?php
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function check_permissions(): void {
		if ( ! current_user_can( 'install_plugins' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'lh-github-publisher' ) );
		}
	}

	private function page_url( array $args = [] ): string {
		$base = is_multisite() ? network_admin_url( 'settings.php' ) : admin_url( 'tools.php' );
		return add_query_arg( array_merge( [ 'page' => self::return_plugin_namespace() ], $args ), $base );
	}
}
