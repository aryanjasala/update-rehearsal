<?php
/**
 * Tests for reading a backup's SQL and serialized values.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Restore\Serialized;
use AryanX\Axle\UpdateRehearsal\Restore\Sql;
use AryanX\Axle\UpdateRehearsal\Restore\Statements;

/**
 * Statements, rows and secrets inside serialized text.
 */
final class RestoreSqlTest extends PluginTestCase {

	private function read( string $sql, int $max = 100000 ): array {
		$path = $this->tmp . '/d.gz';
		file_put_contents( $path, gzencode( $sql ) );
		$reader = new Statements( $path, 0, $max );
		$out    = array();
		while ( null !== ( $statement = $reader->next() ) ) {
			$out[] = $statement;
		}

		return $out;
	}

	public function test_statements_split_outside_strings_and_comments_only(): void {
		$sql = "# one; comment\n-- two;\n/*!40101 SET x=1 */;\nINSERT INTO `a;b` VALUES ('x;\\'y', \"z;\");\nDROP TABLE `c`;\n";

		$this->assertSame( array( "INSERT INTO `a;b` VALUES ('x;\\'y', \"z;\")", 'DROP TABLE `c`' ), $this->read( $sql ) );
	}

	public function test_reading_resumes_at_the_offset(): void {
		$path = $this->tmp . '/d.gz';
		file_put_contents( $path, gzencode( "A 1;\nB 2;\n" ) );
		$first = new Statements( $path, 0, 1000 );
		$this->assertSame( 'A 1', $first->next() );
		$second = new Statements( $path, $first->offset(), 1000 );
		$this->assertSame( 'B 2', $second->next() );
		$this->assertNull( $second->next() );
	}

	public function test_a_dump_that_stops_in_the_middle_is_refused(): void {
		$this->expectException( \RuntimeException::class );
		$this->read( "INSERT INTO `a` VALUES ('cut off" );
	}

	public function test_a_statement_over_the_limit_is_refused(): void {
		$this->expectException( \RuntimeException::class );
		$this->read( "INSERT INTO `a` VALUES ('" . str_repeat( 'x', 500 ) . "');", 100 );
	}

	public function test_insert_values_are_decoded(): void {
		$parsed = Sql::insert( "INSERT INTO `t` VALUES (1, -2.5, NULL, 'a\\'b\\\\c\\nd''e', 0x4142, b'101'),\n (2, 0, '', \"q\", '', 3)" );

		$this->assertSame( 't', $parsed['table'] );
		$this->assertSame( array(), $parsed['columns'] );
		$this->assertSame( array( '1', '-2.5', null, "a'b\\c\nd'e", 'AB', '5' ), $parsed['rows'][0] );
		$this->assertSame( array( '2', '0', '', 'q', '', '3' ), $parsed['rows'][1] );
	}

	public function test_a_mysqldump_binary_value_is_read(): void {
		$this->assertSame( array( array( 'ab', '1' ) ), Sql::insert( "INSERT INTO `t` VALUES (_binary 'ab',1)" )['rows'] );
	}

	public function test_insert_with_column_names(): void {
		$parsed = Sql::insert( 'INSERT INTO `t` (`a`, `b`) VALUES (1, 2)' );

		$this->assertSame( array( 'a', 'b' ), $parsed['columns'] );
	}

	public function test_anything_but_plain_values_is_refused(): void {
		$this->expectException( \RuntimeException::class );
		Sql::insert( 'INSERT INTO `t` VALUES (SLEEP(5))' );
	}

	public function test_columns_of_a_create_statement_leave_keys_out(): void {
		$this->assertSame( array( 'a', 'b' ), Sql::columns( "CREATE TABLE `t` (\n  `a` int,\n  `b` text,\n  PRIMARY KEY (`a`),\n  KEY `b` (`b`)\n)" ) );
	}

	public function test_secrets_inside_serialized_text_are_blanked_without_unserializing(): void {
		$secret = static fn( string $key ): bool => 'password' === $key;
		$value  = serialize( array( 'password' => 'hunter', 'more' => array( 'password' => 'x', 'n' => 4, 'f' => false ), 'o' => new \ArrayObject() ) );
		$clean  = Serialized::scrub( $value, $secret );

		$this->assertStringNotContainsString( 'hunter', $clean );
		$this->assertStringContainsString( 's:8:"password";s:0:"";', $clean );
		$this->assertStringContainsString( 's:1:"n";i:4;', $clean );
		$this->assertSame( 'a:1:{broken', Serialized::scrub( 'a:1:{broken', $secret ) );
	}

	public function test_strings_of_a_serialized_list(): void {
		$this->assertSame( array( 'a/a.php', 'b.php' ), Serialized::strings( serialize( array( 'a/a.php', 'b.php' ) ) ) );
		$this->assertSame( array(), Serialized::strings( 'nonsense' ) );
	}
}
