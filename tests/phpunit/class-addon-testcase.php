<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Abilities\Support;

/**
 * Registers abilities the way another plugin, and an add-on serving them as
 * this plugin's own tools, would.
 */
abstract class AddonTestCase extends TestCase {

	/** @var array<int,string> */
	private array $registered = array();

	public function tear_down(): void {
		foreach ( $this->registered as $name ) {
			if ( wp_has_ability( $name ) ) {
				wp_unregister_ability( $name );
			}
		}
		$this->registered = array();
		parent::tear_down();
	}

	/**
	 * @param array<string,mixed> $args Overrides for wp_register_ability().
	 */
	protected function register( string $name, array $args = array() ): \WP_Ability {
		global $wp_current_filter;
		wp_get_abilities();
		$wp_current_filter[] = 'wp_abilities_api_categories_init';
		$wp_current_filter[] = 'wp_abilities_api_init';
		try {
			if ( ! wp_has_ability_category( 'addon-test' ) ) {
				wp_register_ability_category( 'addon-test', array( 'label' => 'Add-on test', 'description' => 'Test' ) );
			}
			$ability = wp_register_ability(
				$name,
				$args + array(
					'label'               => 'Tool ' . $name,
					'description'         => 'Does ' . $name,
					'category'            => 'addon-test',
					'input_schema'        => array( 'type' => 'object' ),
					'execute_callback'    => static fn() => array( 'ok' => true ),
					'permission_callback' => '__return_true',
					'meta'                => array( 'annotations' => array( 'readonly' => false, 'destructive' => true ) ),
				)
			);
		} finally {
			array_pop( $wp_current_filter );
			array_pop( $wp_current_filter );
		}
		$this->assertInstanceOf( \WP_Ability::class, $ability );
		$this->registered[] = $name;
		return $ability;
	}

	/**
	 * @param array<string,mixed> $args
	 */
	protected function register_tool( string $name, array $args = array() ): \WP_Ability {
		$ability = $this->register( $name, $args );
		Support::claim( $ability );
		return $ability;
	}
}
