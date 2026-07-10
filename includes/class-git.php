<?php
/**
 * LH_GHP_Git
 *
 * Shells out to the system git binary to push a plugin directory to GitHub.
 * Disk is always canonical for Peter's own plugins — all pushes are force
 * pushes. The .git directory is removed after each push so it never
 * pollutes the live plugin directory or ends up inside a zip/update package.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Git {

	use LH_GHP_Identity;

	private string $plugin_dir;
	private string $pat;
	private string $org;
	private string $slug;
	private string $remote_url;

	public function __construct( string $slug, string $pat, string $org ) {
		$this->slug       = $slug;
		$this->plugin_dir = WP_PLUGIN_DIR . '/' . $slug;
		$this->pat        = $pat;
		$this->org        = $org;
		$this->remote_url = "https://{$pat}@github.com/{$org}/{$slug}.git";
	}

	/**
	 * Stage everything, commit, force-push, then remove the .git directory.
	 *
	 * @return array{ success: bool, output: string }
	 */
	public function push( string $commit_message ): array {
		$this->run( 'git remote remove origin' ); // ignore failure, won't exist on first run

		$steps = [
			$this->run( 'git init -b main' ),
			$this->run( 'git config user.email "' . self::return_plugin_namespace() . '@localhero"' ),
			$this->run( 'git config user.name "' . self::plugin_name() . '"' ),
			$this->run( 'git remote add origin ' . escapeshellarg( $this->remote_url ) ),
			$this->run( 'git add -A' ),
			$this->commit( $commit_message ),
			$this->run( 'git push --force origin main' ),
		];

		$lines = [];
		foreach ( $steps as $step ) {
			if ( ! empty( $step['output'] ) ) {
				$lines[] = $step['output'];
			}
			if ( ! $step['success'] ) {
				$this->cleanup();
				return [ 'success' => false, 'output' => implode( "\n", $lines ) ];
			}
		}

		$this->cleanup();

		return [ 'success' => true, 'output' => implode( "\n", $lines ) ];
	}

	/**
	 * Return [ sha, date ] of the last commit on GitHub, or [ '', '' ].
	 * Since we clean up .git after each push, this checks GitHub directly.
	 */
	public function last_commit(): array {
		$result = LH_GHP_Github_Api::get_instance()->request(
			'GET',
			"repos/{$this->org}/{$this->slug}/commits/main"
		);

		if ( ! $result['success'] ) {
			return [ '', '' ];
		}

		$sha  = substr( $result['body']['sha'] ?? '', 0, 7 );
		$date = $result['body']['commit']['committer']['date'] ?? '';

		return [ $sha, $date ];
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	private function commit( string $message ): array {
		$result = $this->run( 'git commit --allow-empty -m ' . escapeshellarg( $message ) );
		if ( ! $result['success'] && str_contains( $result['output'], 'nothing to commit' ) ) {
			return [ 'success' => true, 'output' => 'Nothing new to commit.' ];
		}
		return $result;
	}

	/**
	 * Remove the .git directory after push so it doesn't linger in the plugin dir.
	 */
	private function cleanup(): void {
		$git_dir = $this->plugin_dir . '/.git';
		if ( is_dir( $git_dir ) ) {
			$this->run( 'rm -rf ' . escapeshellarg( $git_dir ) );
		}
	}

	private function run( string $command ): array {
		$full = 'cd ' . escapeshellarg( $this->plugin_dir ) . ' && ' . $command . ' 2>&1';
		$out  = (string) shell_exec( $full );
		$out  = str_replace( $this->pat, '***', $out ); // scrub PAT from output
		$ok   = ! preg_match( '/^(error|fatal):/im', $out );
		return [ 'success' => $ok, 'output' => trim( $out ) ];
	}
}
