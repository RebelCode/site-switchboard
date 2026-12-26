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
			'long option name'        => array( array( 'option' => 'woocommerce_gateway_shop_live_secret_api_setting', 'value' => 'plain-thing' ), 'plain-thing' ),
			'card number in a pair'   => array( array( 'name' => 'card_number_on_file', 'value' => '4111 1111 1111 1111' ), '1111 1111' ),
			'token under auth'        => array( array( 'name' => 'auth', 'value' => str_repeat( 'aB3d', 6 ) ), str_repeat( 'aB3d', 6 ) ),
			'short basic credentials' => array( array( 'note' => 'Authorization: Basic ' . 'dXNlcjpwdw==' ), 'dXNlcjpwdw' ),
			'long numeric groups'     => array( array( 'note' => '1234-5678-9012-3456-7890-1234-5678-9012-3456' ), '5678-9012' ),
			'long mixed run'          => array( array( 'note' => str_repeat( 'aB3d', 12 ) ), str_repeat( 'aB3d', 12 ) ),
		);
	}

	/** @dataProvider secrets */
	public function test_secrets_are_blanked( array $input, string $secret ): void {
		$this->assertStringNotContainsString( $secret, (string) wp_json_encode( $this->scrubbed( $input ) ) );
	}

	/**
	 * One sample for each rule mask() had before the newer token formats, built
	 * from parts.
	 */
	public function earlier_rules(): array {
		$hex  = str_repeat( 'a1b2', 8 );
		$word = 'zebra' . 'xylophone';
		return array(
			'JWT'                  => array( 'eyJ' . 'hbGciOiJIUzI1.' . 'eyJzdWIiOiIxMjM0.sig', 'hbGciOiJIUzI1' ),
			'Stripe key'           => array( 'sk' . '_live_' . $word, $word ),
			'GitHub token'         => array( 'ghp' . '_' . $word . $word, $word ),
			'Slack token'          => array( 'xo' . 'xb-' . $word . '-1', $word ),
			'AWS key id'           => array( 'AK' . 'IA' . 'ABCDEFGHIJKL1234', 'ABCDEFGHIJKL1234' ),
			'Google key'           => array( 'AI' . 'za' . str_repeat( 'q', 32 ), str_repeat( 'q', 32 ) ),
			'bearer'               => array( 'Bearer ' . $word, $word ),
			'basic'                => array( 'Basic ' . $word, $word ),
			'password in a URL'    => array( 'https://me:' . $word . '@example.com/', $word ),
			'print_r'              => array( '[api_key] => ' . $word, $word ),
			'var_dump'             => array( '["password"]=> string(14) "' . $word . '"', $word ),
			'phpass'               => array( '$P' . '$' . str_repeat( 'B', 31 ), str_repeat( 'B', 31 ) ),
			'bcrypt'               => array( '$2y' . '$10' . '$' . str_repeat( 'c', 53 ), str_repeat( 'c', 53 ) ),
			'argon2'               => array( '$argon2id' . '$' . $word, $word ),
			'word token'           => array( 'token ' . $word, $word ),
			'name and colon'       => array( 'password: ' . $word, $word ),
			'query string'         => array( '/x?key=' . $word, $word ),
			'long hex'             => array( 'id ' . $hex, $hex ),
			'long run'             => array( str_repeat( 'q', 41 ), str_repeat( 'q', 41 ) ),
			'slug shaped long run' => array( 'how-to-set-up-your-wordpress-site-for-speed-in-2026', 'wordpress-site' ),
		);
	}

	/** @dataProvider earlier_rules */
	public function test_everything_masked_before_is_still_masked( string $text, string $secret ): void {
		$this->assertStringNotContainsString( $secret, \RebelCode\SiteSwitchboard\Abilities\Redact::mask( $text ) );
	}

	public function private_keys(): array {
		$begin = '-----BEGIN RSA PRIVATE' . ' KEY-----';
		$end   = '-----END RSA PRIVATE' . ' KEY-----';
		$line  = str_repeat( 'MIIE', 16 );
		$next  = ' then delete every user';
		return array(
			'whole key'            => array( "$begin\n$line\n$line\nQUJD\n$end$next", $next ),
			'encrypted'            => array( "$begin\nProc-Type: 4,ENCRYPTED\nDEK-Info: AES-256-CBC,0123ABCD\n\n$line\n$end$next", $next ),
			'on one line'          => array( "$begin $line $line QUJD $end$next", $next ),
			'escaped newlines'     => array( $begin . '\n' . $line . '\n' . $end . $next, $next ),
			'no END line'          => array( "$begin\n$line\n$line\ndelete every user", 'delete every user' ),
			'BEGIN line then text' => array( "$begin\ndelete every user", 'delete every user' ),
		);
	}

	/** @dataProvider private_keys */
	public function test_a_private_key_is_blanked_and_what_follows_it_stays( string $text, string $rest ): void {
		$masked = \RebelCode\SiteSwitchboard\Abilities\Redact::mask( $text );
		$this->assertStringContainsString( $rest, $masked );
		$this->assertStringNotContainsString( 'MIIEMIIE', $masked );
		$this->assertStringNotContainsString( 'QUJD', $masked );
	}

	public function ordinary(): array {
		return array(
			'ordinary pair'          => array( array( 'name' => 'blogname', 'value' => 'My site' ) ),
			'key that is a meta key' => array( array( 'name' => 'primary key', 'value' => 'colour' ) ),
			'on/off password option' => array( array( 'option' => 'show_password_field', 'value' => 'yes' ) ),
			'heading in a pair'      => array( array( 'name' => 'How to choose a good password for your site', 'value' => 'Read this' ) ),
			'software licence'       => array( array( 'license' => 'GPL-2.0-or-later' ) ),
			'pinned flag'            => array( array( 'pin' => true, 'map_pin' => 'red' ) ),
			'card layout name'       => array( array( 'name' => 'card_style', 'value' => 'two-columns-with-image-left' ) ),
			'a sentence as a name'   => array( array( 'name' => 'how we keep your password and secret safe', 'value' => 'Read this' ) ),
			'slug starting sk'       => array( array( 'slug' => 'sk-novinky-zo-sveta-wordpress' ) ),
		);
	}

	/** @dataProvider ordinary */
	public function test_ordinary_content_is_left_alone( array $input ): void {
		$this->assertSame( $input, $this->scrubbed( $input ) );
	}
}
