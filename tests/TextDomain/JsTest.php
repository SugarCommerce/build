<?php
/**
 * Gettext calls in a script.
 *
 * @package SugarCommerce\Build
 */

declare( strict_types=1 );

namespace SugarCommerce\Build\Tests\TextDomain;

use PHPUnit\Framework\TestCase;
use SugarCommerce\Build\TextDomain\Js;

/**
 * A script's calls are found built or not, and nothing else is.
 */
final class JsTest extends TestCase {

	/**
	 * What the domain arguments found in a script are, as written.
	 *
	 * @param string $js The script.
	 *
	 * @return list<string>
	 */
	private function found( string $js ): array {
		return array_map(
			static fn ( array $hit ): string => substr( $js, $hit['start'], $hit['length'] ),
			Js::domains( $js, array( 'sugarcommerce', 'arraypress' ) )
		);
	}

	public function test_a_call_is_found_built_or_not(): void {
		$this->assertSame( array( "'sugarcommerce'" ), $this->found( "const a = __( 'Upload', 'sugarcommerce' );" ) );
		$this->assertSame( array( '"sugarcommerce"' ), $this->found( 'const a = i18n.__( "Upload", "sugarcommerce" );' ) );
		$this->assertSame( array( '"sugarcommerce"' ), $this->found( 'var a=(0,r.__)("Upload","sugarcommerce");' ) );
		$this->assertSame( array( "'sugarcommerce'" ), $this->found( "_n( '%d file', '%d files', count, 'sugarcommerce' )" ) );
		$this->assertSame( array( "'arraypress'" ), $this->found( "_nx( 'One', 'Many', n, 'context', 'arraypress' )" ) );
	}

	public function test_what_is_not_a_call_is_left_alone(): void {
		$this->assertSame( array(), $this->found( "const a = __( 'Upload', 'my-plugin' );" ) );
		$this->assertSame( array(), $this->found( "const a = __( 'sugarcommerce', 'my-plugin' );" ) );
		$this->assertSame( array(), $this->found( "const slug = 'sugarcommerce';" ) );
		$this->assertSame( array(), $this->found( "const a = my__( 'Upload', 'sugarcommerce' );" ) );
		$this->assertSame( array(), $this->found( "const a = __( 'Upload', domain );" ) );
		$this->assertSame( array(), $this->found( "const a = __( 'Upload', `sugarcommerce` );" ), 'A template literal is not a plain string.' );
	}

	public function test_strings_comments_and_templates_do_not_split_an_argument(): void {
		$this->assertSame( array( "'sugarcommerce'" ), $this->found( "__( 'a, b) c', 'sugarcommerce' )" ) );
		$this->assertSame( array( "'sugarcommerce'" ), $this->found( "__( 'It\\'s, here', 'sugarcommerce' )" ) );
		$this->assertSame( array( "'sugarcommerce'" ), $this->found( "__( 'a' /* , 'x' ) */, 'sugarcommerce' )" ) );
		$this->assertSame( array( "'sugarcommerce'" ), $this->found( "_x( 'a', f( [ 1, 2 ], { b: `\${ g( ')' ) },` } ), 'sugarcommerce' )" ) );
	}

	public function test_a_literal_is_read_as_javascript_would_read_it(): void {
		$this->assertSame( "It's", Js::literal( "'It\\'s'" ) );
		$this->assertSame( "a\nb", Js::literal( '"a\\nb"' ) );
		$this->assertSame( 'é', Js::literal( '"\\u00e9"' ) );
		$this->assertSame( 'é', Js::literal( '"\\xe9"' ) );
		$this->assertSame( '😀', Js::literal( '"\\u{1F600}"' ) );
		$this->assertSame( 'plain', Js::literal( "  'plain'  " ) );
		$this->assertNull( Js::literal( 'name' ) );
		$this->assertNull( Js::literal( "'a' + 'b'" ) );
		$this->assertNull( Js::literal( '`a`' ) );
		$this->assertNull( Js::literal( "'" ) );
	}

	public function test_a_call_knows_its_line(): void {
		$js = "// one\n\nconst a = __(\n\t'Upload',\n\t'sugarcommerce'\n);";

		$this->assertSame( 3, Js::domains( $js, array( 'sugarcommerce' ) )[0]['line'] );
	}

	public function test_translator_comments_are_kept_by_the_line_they_end_on(): void {
		$js = "/* translators: %d: how many files */\nconst a = 1;\n// translators: a name\n/* nothing to do with it */";

		$this->assertSame(
			array(
				1 => 'translators: %d: how many files',
				3 => 'translators: a name',
			),
			Js::translator_comments( $js )
		);
	}
}
