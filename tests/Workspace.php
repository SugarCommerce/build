<?php
/**
 * A folder of files for a test, removed afterwards.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Trait Workspace
 */
trait Workspace {

	/**
	 * The folders made, to remove.
	 *
	 * @var list<string>
	 */
	private array $workspaces = array();

	/**
	 * Make a folder holding some files.
	 *
	 * @param array<string, string> $files Relative path => contents.
	 * @param string                $name  The folder's own name, when it matters.
	 *
	 * @return string The folder.
	 */
	protected function workspace( array $files, string $name = 'plugin' ): string {
		$base = sys_get_temp_dir() . '/sugar-build-' . bin2hex( random_bytes( 6 ) );
		$dir  = $base . '/' . $name;

		mkdir( $dir, 0777, true );

		// macOS hands out /var/…, which is /private/var/…; the checks compare
		// real paths, so start from one.
		$dir = (string) realpath( $dir );

		foreach ( $files as $path => $contents ) {
			$file = $dir . '/' . $path;

			if ( ! is_dir( dirname( $file ) ) ) {
				mkdir( dirname( $file ), 0777, true );
			}

			file_put_contents( $file, $contents );
		}

		$this->workspaces[] = dirname( $dir );

		return $dir;
	}

	/**
	 * Remove every folder made.
	 */
	protected function tearDown(): void {
		foreach ( $this->workspaces as $base ) {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ),
				RecursiveIteratorIterator::CHILD_FIRST
			);

			foreach ( $items as $item ) {
				$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
			}

			rmdir( $base );
		}

		$this->workspaces = array();

		parent::tearDown();
	}
}
