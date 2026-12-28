<?php

namespace RebelCode\SiteSwitchboard\Tests {

	final class Clock {

		/**
		 * @var int|null Null for the real time.
		 */
		public static $now = null;
	}
}

namespace RebelCode\SiteSwitchboard\Safety {

	// PHP keeps the time() it finds first, so this has to load before the plugin runs.
	function time(): int {
		return \RebelCode\SiteSwitchboard\Tests\Clock::$now ?? \time();
	}
}
