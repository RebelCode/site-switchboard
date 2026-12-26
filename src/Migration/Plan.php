<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Migration;

use RebelCode\SiteSwitchboard\Abilities\Write;

defined( 'ABSPATH' ) || exit;

/**
 * What a migration would import, section by section.
 *
 * A section is array{label:string,counts:array<string,int>,items:array<int,array{label:string,from:string,to:string,state:string}>,notes:array<int,string>}.
 * `data` is the source's own payload for run() and is never shown.
 */
final class Plan {

	public const SECTION_SETTINGS = 'settings';
	public const SECTION_TOOLS    = 'tools';
	public const SECTION_HISTORY  = 'history';

	public string $source_id;

	/** @var array<string,array<string,mixed>> */
	public array $sections = array();

	/** @var array{clients:array<int,string>,keys:array<int,string>} */
	public array $reconnect = array(
		'clients' => array(),
		'keys'    => array(),
	);

	/** @var array<string,int> Source tool name => calls in the source's history. */
	public array $unmapped = array();

	/** @var array<int,string> */
	public array $notes = array();

	/** @var array<int,string> What the import weakens, shown before it runs. */
	public array $warnings = array();

	/** @var array<string,mixed> */
	public array $data = array();

	public function __construct( string $source_id ) {
		$this->source_id = $source_id;
	}

	/**
	 * @param array<string,int>                                                 $counts
	 * @param array<int,array{label:string,from:string,to:string,state:string}> $items
	 * @param array<int,string>                                                 $notes
	 */
	public function add_section( string $id, string $label, array $counts, array $items = array(), array $notes = array() ): void {
		$this->sections[ $id ] = array(
			'label'  => $label,
			'counts' => $counts,
			'items'  => $items,
			'notes'  => $notes,
		);
	}

	/**
	 * @return array<int,string>
	 */
	public function section_ids(): array {
		return array_keys( $this->sections );
	}

	/**
	 * @return array<string,mixed>
	 */
	public function to_array(): array {
		return array(
			'source'    => $this->source_id,
			'sections'  => $this->sections,
			'reconnect' => $this->reconnect,
			'unmapped'  => $this->unmapped,
			'notes'     => $this->notes,
			'warnings'  => $this->warnings,
		);
	}

	/**
	 * Binds a run to the plan that was reviewed: the same data hashes the same.
	 */
	public function digest(): string {
		return hash( 'sha256', Write::exact( array( $this->source_id, $this->data ) ) );
	}
}
