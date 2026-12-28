<?php

namespace RebelCode\SiteSwitchboard\Tests {

	final class Clock {

		/**
		 * @var int|null Null for the real time.
		 */
		public static $now = null;
	}
}

// PHP keeps the time() it finds first, so these have to load before the plugin runs.
namespace RebelCode\SiteSwitchboard\Safety {

	function time(): int {
		return \RebelCode\SiteSwitchboard\Tests\Clock::$now ?? \time();
	}
}

namespace RebelCode\SiteSwitchboard\Approvals {

	function time(): int {
		return \RebelCode\SiteSwitchboard\Tests\Clock::$now ?? \time();
	}
}
