<?php
/**
 * LH_GHP_Ability_Registrar
 *
 * Registers the plugin's MCP ability category, then delegates individual
 * ability registration to each specialised class on the proper hook.
 *
 * Hooks:
 *   wp_abilities_api_categories_init — registers the category
 *   wp_abilities_api_init            — registers all abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class LH_GHP_Ability_Registrar {

	use LH_GHP_Identity;

	private static ?self $instance = null;

	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'wp_abilities_api_categories_init', [ $this, 'register_category' ] );
		add_action( 'wp_abilities_api_init',            [ $this, 'register_abilities' ] );
	}

	public function register_category(): void {
		$ns = self::return_plugin_namespace();
		$td = self::return_plugin_text_domain();

		wp_register_ability_category( $ns, [
			'label'       => __( 'GitHub Publisher', $td ),
			'description' => __( 'Abilities for publishing Peter\'s own plugin repos and for triaging/contributing fixes to third-party GitHub repos.', $td ),
		] );
	}

	public function register_abilities(): void {
		LH_GHP_Ability_Own_Repo::get_instance()->register_abilities();
		LH_GHP_Ability_Triage::get_instance()->register_abilities();
		LH_GHP_Ability_Fork::get_instance()->register_abilities();
		LH_GHP_Ability_Contribute::get_instance()->register_abilities();
	}
}
