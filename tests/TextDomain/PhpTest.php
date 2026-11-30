<?php
/**
 * Gettext calls in PHP.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests\TextDomain;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\TextDomain\Php;

/**
 * Only an argument of a gettext call is ever read.
 */
final class PhpTest extends TestCase {

	/**
	 * The names of the calls found in some PHP.
	 *
	 * @param string $php The source, without its opening tag.
	 *
	 * @return list<string>
	 */
	private function names( string $php ): array {
		return array_column( Php::calls( token_get_all( "<?php\n" . $php ) ), 'name' );
	}

	/**
	 * The domains found in some PHP, as the lines of their calls.
	 *
	 * @param string $php The source, without its opening tag.
	 *
	 * @return list<int>
	 */
	private function lines( string $php ): array {
		return array_column( Php::domains( token_get_all( "<?php\n" . $php ), array( 'sugarcommerce', 'arraypress' ) ), 'line' );
	}

	public function test_a_call_is_found_however_it_is_written(): void {
		$this->assertSame( array( '__' ), $this->names( "__( 'A', 'sugarcommerce' );" ) );
		$this->assertSame( array( '__' ), $this->names( "\\__( 'A', 'sugarcommerce' );" ) );
		$this->assertSame( array( 'esc_html__' ), $this->names( "esc_html__  ( 'A', 'sugarcommerce' );" ) );
		$this->assertSame( array( '_n', '__' ), $this->names( "_n( 'One', 'Many', \$n, 'sugarcommerce' ) . __( 'B', 'sugarcommerce' );" ) );
	}

	public function test_a_method_a_declaration_and_a_constant_are_not_calls(): void {
		$this->assertSame( array(), $this->names( "\$i18n->__( 'A', 'sugarcommerce' );" ) );
		$this->assertSame( array(), $this->names( "\$i18n?->__( 'A', 'sugarcommerce' );" ) );
		$this->assertSame( array(), $this->names( "I18n::__( 'A', 'sugarcommerce' );" ) );
		$this->assertSame( array(), $this->names( "function __( \$text, \$domain ) {}" ) );
		$this->assertSame( array(), $this->names( "\$f = '__';" ) );
		$this->assertSame( array(), $this->names( "// __( 'A', 'sugarcommerce' );" ) );
	}

	public function test_arguments_are_split_at_the_top_level_only(): void {
		$tokens = token_get_all( "<?php\n_n( sprintf( 'a, %s', f( 1, 2 ) ), [ 'b', 'c' ], \$n, /* why */ 'sugarcommerce', );" );
		$calls  = Php::calls( $tokens );

		$this->assertCount( 1, $calls );
		$this->assertCount( 4, $calls[0]['args'], 'Four arguments: a trailing comma adds none, a nested one splits none.' );
		$this->assertSame( 'sugarcommerce', Php::literal( $tokens, $calls[0]['args'][3] ), 'A comment inside an argument is not part of it.' );
		$this->assertNull( Php::literal( $tokens, $calls[0]['args'][0] ), 'An expression is not a literal.' );
	}

	public function test_a_literal_is_read_as_php_would_read_it(): void {
		$read = static function ( string $written ): ?string {
			$tokens = token_get_all( "<?php\n__( {$written}, 'd' );" );

			return Php::literal( $tokens, Php::calls( $tokens )[0]['args'][0] );
		};

		$this->assertSame( "It's", $read( "'It\\'s'" ) );
		$this->assertSame( 'a\\b', $read( "'a\\\\b'" ) );
		$this->assertSame( 'a\\nb', $read( "'a\\nb'" ), 'Single quotes do not make a newline.' );
		$this->assertSame( "a\nb", $read( '"a\\nb"' ) );
		$this->assertSame( 'Costs $5', $read( '"Costs \\$5"' ) );
		$this->assertNull( $read( '$text' ) );
		$this->assertNull( $read( "'a' . 'b'" ) );
		$this->assertNull( $read( '"Hello {$name}"' ) );
	}

	public function test_only_a_library_domain_argument_is_found(): void {
		$this->assertSame( array( 2 ), $this->lines( "__( 'A', 'sugarcommerce' );" ) );
		$this->assertSame( array( 2 ), $this->lines( "_x( 'A', 'context', 'arraypress' );" ) );
		$this->assertSame( array( 2 ), $this->lines( "_nx( 'One', 'Many', \$n, 'context', 'sugarcommerce' );" ) );
		$this->assertSame( array( 2 ), $this->lines( "wp_set_script_translations( 'handle', 'sugarcommerce', \$path );" ) );

		// The plugin's own, another's, a variable, and the word where no domain goes.
		$this->assertSame( array(), $this->lines( "__( 'A', 'my-plugin' );" ) );
		$this->assertSame( array(), $this->lines( "__( 'A', \$domain );" ) );
		$this->assertSame( array(), $this->lines( "__( 'sugarcommerce', 'my-plugin' );" ) );
		$this->assertSame( array(), $this->lines( "\$slug = 'sugarcommerce';" ) );
		$this->assertSame( array(), $this->lines( "__( 'A' );" ) );
	}

	public function test_a_call_over_several_lines_is_placed_on_its_first(): void {
		$this->assertSame( array( 3 ), $this->lines( "\n__(\n\t'A',\n\t'sugarcommerce'\n);" ) );
	}
}
