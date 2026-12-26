<?php

namespace RebelCode\SiteSwitchboard\Tests;

use RebelCode\SiteSwitchboard\Safety\Journal;

class Test_Scrub extends \WP_UnitTestCase {

	private function scrubbed( array $input ): array {
		$truncated = false;
		return Journal::scrub( $input, $truncated, 0, 0 );
	}

	/** Built from parts, so the fixtures aren't read as real credentials. */
	public function secrets(): array {
		$long = str_repeat( 'aB3d', 8 );
		return array(
			'option and value'        => array( array( 'option' => 'smtp_password', 'value' => 'hunter2-value' ), 'hunter2-value' ),
			'name and value'          => array( array( 'name' => 'Stripe API Key', 'value' => 'plain-thing' ), 'plain-thing' ),
			'key and value'           => array( array( 'key' => 'clientSecret', 'value' => 'plain-thing' ), 'plain-thing' ),
			'meta pair in a list'     => array( array( 'meta' => array( array( 'meta_key' => '_smtp_pass', 'meta_value' => 'plain-thing' ) ) ), 'plain-thing' ),
			'licence key by shape'    => array( array( 'license' => 'ABCD-1234-EFGH' ), 'ABCD-1234' ),
			'PIN'                     => array( array( 'pin' => '4711' ), '4711' ),
			'numeric PIN in a pair'   => array( array( 'name' => 'card_pin', 'value' => 4711 ), '4711' ),
			'webhook signing secret'  => array( array( 'hook' => 'whsec' . '_' . $long ), $long ),
			'mail API key'            => array( array( 'hook' => 'SG' . '.' . $long . '.' . $long ), $long ),
			'model API key'           => array( array( 'note' => 'sk' . '-proj-' . $long ), $long ),
			'private key block'       => array( array( 'note' => '-----BEGIN PRIVATE' . " KEY-----\nMIIEvQIBADAN\n-----END PRIVATE KEY-----" ), 'MIIEvQ' ),
			'Slack webhook'           => array( array( 'url' => 'https://hooks.slack' . '.com/services/T000/B000/' . $long ), $long ),
			'basic credentials'       => array( array( 'note' => 'Authorization: Basic dXNlcjpwYXNzd29yZA==' ), 'dXNlcjpw' ),
			'long mixed run'          => array( array( 'note' => str_repeat( 'aB3d', 12 ) ), str_repeat( 'aB3d', 12 ) ),
		);
	}

	/** @dataProvider secrets */
	public function test_secrets_are_blanked( array $input, string $secret ): void {
		$this->assertStringNotContainsString( $secret, (string) wp_json_encode( $this->scrubbed( $input ) ) );
	}

	public function ordinary(): array {
		return array(
			'ordinary pair'          => array( array( 'name' => 'blogname', 'value' => 'My site' ) ),
			'key that is a meta key' => array( array( 'name' => 'primary key', 'value' => 'colour' ) ),
			'on/off password option' => array( array( 'option' => 'show_password_field', 'value' => 'yes' ) ),
			'heading in a pair'      => array( array( 'name' => 'How to choose a good password for your site', 'value' => 'Read this' ) ),
			'software licence'       => array( array( 'license' => 'GPL-2.0-or-later' ) ),
			'pinned flag'            => array( array( 'pin' => true, 'map_pin' => 'red' ) ),
			'long post slug'         => array( array( 'slug' => 'how-to-set-up-your-wordpress-site-for-speed-in-2026' ) ),
			'prose with basic'       => array( array( 'content' => 'A basic understanding of each token holder is enough.' ) ),
			'slug starting sk'       => array( array( 'slug' => 'sk-novinky-zo-sveta-wordpress' ) ),
		);
	}

	/** @dataProvider ordinary */
	public function test_ordinary_content_is_left_alone( array $input ): void {
		$this->assertSame( $input, $this->scrubbed( $input ) );
	}
}
