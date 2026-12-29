<?php

declare( strict_types=1 );

namespace RebelCode\SiteSwitchboard\Packs\Bundled;

use RebelCode\SiteSwitchboard\Abilities\Support;

defined( 'ABSPATH' ) || exit;

/**
 * A change to a form that isn't made, with the reason for the agent.
 */
final class FormsRefused extends \RuntimeException {

	private string $reason;

	public function __construct( string $reason, string $message ) {
		parent::__construct( $message );
		$this->reason = $reason;
	}

	/**
	 * What the message quotes of the form can hold anything the owner typed, so all of it is masked like the reading tools do.
	 */
	public function error(): \WP_Error {
		return Support::error( $this->reason, Forms::safe_text( $this->getMessage() ) . ' ' . __( 'Nothing was changed.', 'site-switchboard' ) );
	}
}
