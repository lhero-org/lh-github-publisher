<?php
/**
 * Plugin Name: LH GitHub Publisher
 * Plugin URI:  https://lhero.org
 * Description: Publishes Peter's own LocalHero plugins to GitHub, and triages/contributes fixes to third-party repos (fork, propose, apply, PR). Network-activated on Multisite.
 * Version:     1.02
 * Author:      Peter Shaw
 * Author URI:  https://shawfactor.com
 * License:     GPL-2.0+
 * Text Domain: lh-github-publisher
 * Network:     true
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LH_GHP_VERSION', '1.02' );
define( 'LH_GHP_PATH', plugin_dir_path( __FILE__ ) );

require_once LH_GHP_PATH . 'includes/trait-identity.php';
require_once LH_GHP_PATH . 'includes/class-github-api.php';
require_once LH_GHP_PATH . 'includes/class-settings.php';
require_once LH_GHP_PATH . 'includes/class-own-repo.php';
require_once LH_GHP_PATH . 'includes/class-git.php';
require_once LH_GHP_PATH . 'includes/class-admin.php';
require_once LH_GHP_PATH . 'includes/class-diff.php';
require_once LH_GHP_PATH . 'includes/class-proposal-store.php';
require_once LH_GHP_PATH . 'includes/class-ability-own-repo.php';
require_once LH_GHP_PATH . 'includes/class-ability-triage.php';
require_once LH_GHP_PATH . 'includes/class-ability-fork.php';
require_once LH_GHP_PATH . 'includes/class-ability-contribute.php';
require_once LH_GHP_PATH . 'includes/class-ability-registrar.php';

add_action( 'plugins_loaded', 'lh_github_publisher_init_plugin' );

function lh_github_publisher_init_plugin(): void {
	if ( ! apply_filters( 'lh-github-publisher_init_plugin', true ) ) {
		return;
	}

	LH_GHP_Admin::get_instance();
	LH_GHP_Ability_Registrar::get_instance();
}
