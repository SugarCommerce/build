<?php
/**
 * Where Strauss writes a plugin's prefixed packages.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\Target;

/**
 * The folder is the plugin's own choice, and Strauss's default when it made none.
 */
final class TargetTest extends TestCase {

	use Workspace;

	public function test_the_plugins_choice_is_read(): void {
		$root = $this->workspace( array( 'composer.json' => '{"extra":{"strauss":{"target_directory":"libraries"}}}' ) );

		$this->assertSame( 'libraries', Target::of( $root ) );
		$this->assertSame( 'libraries', Target::of( $root . '/' ) );
	}

	public function test_slashes_around_the_choice_are_dropped(): void {
		$root = $this->workspace( array( 'composer.json' => '{"extra":{"strauss":{"target_directory":"/libraries/"}}}' ) );

		$this->assertSame( 'libraries', Target::of( $root ) );
	}

	public function test_no_choice_is_strausss_default(): void {
		foreach ( array( '{}', '{"extra":{"strauss":{}}}', '{"extra":{"strauss":{"target_directory":""}}}', '{"extra":{"strauss":{"target_directory":["x"]}}}', 'not json' ) as $json ) {
			$this->assertSame( 'vendor-prefixed', Target::of( $this->workspace( array( 'composer.json' => $json ) ) ), $json );
		}

		$this->assertSame( 'vendor-prefixed', Target::of( $this->workspace( array( 'readme.txt' => '' ) ) ), 'No composer.json at all.' );
	}
}
