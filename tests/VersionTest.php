<?php
/**
 * Tests that every place naming the plugin's version names the same one.
 *
 * @package captchafox
 */

namespace CaptchaFox\Tests;

use PHPUnit\Framework\TestCase;

class VersionTest extends TestCase {

	/**
	 * Return the first capture of a pattern in a file of the plugin.
	 *
	 * @param string $file    Path relative to the plugin root.
	 * @param string $pattern Pattern with one capture group.
	 *
	 * @return string
	 */
	private function capture( $file, $pattern ) {
		$contents = file_get_contents( dirname( __DIR__ ) . '/' . $file );

		$this->assertSame( 1, preg_match( $pattern, $contents, $matches ), "No match for $pattern in $file" );

		return $matches[1];
	}

	public function test_versions_are_equal() {
		$header = $this->capture( 'captchafox.php', '/^ \* Version:\s+(\S+)$/m' );

		$this->assertSame( $header, $this->capture( 'captchafox.php', "/^const PLUGIN_VERSION = '([^']+)';$/m" ), 'PLUGIN_VERSION in captchafox.php' );
		$this->assertSame( $header, $this->capture( 'readme.txt', '/^Stable tag:\s+(\S+)$/m' ), 'Stable tag in readme.txt' );
		$this->assertSame( $header, json_decode( file_get_contents( dirname( __DIR__ ) . '/package.json' ) )->version, 'version in package.json' );
	}
}
