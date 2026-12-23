<?php
/**
 * The two statements a dump is read for: CREATE TABLE and INSERT.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the SQL text of a backup into names and values. A value that is not a
 * plain literal is refused: nothing from a backup is passed on as SQL.
 */
final class Sql {

	/**
	 * Column names of a CREATE TABLE statement.
	 *
	 * @param string $create Statement, one column per line.
	 * @return string[]
	 */
	public static function columns( string $create ): array {
		preg_match_all( '/^\s*`((?:[^`]|``)+)`\s/m', $create, $found );

		return array_map( static fn( string $name ): string => str_replace( '``', '`', $name ), $found[1] );
	}

	/**
	 * Table, columns and rows of an INSERT statement.
	 *
	 * @param string $statement Statement without its semicolon.
	 * @return array{table: string, columns: string[], rows: array<int, array<int, string|null>>}|null Null for another statement.
	 * @throws \RuntimeException When a value is not a literal.
	 */
	public static function insert( string $statement ): ?array {
		if ( ! preg_match( '/^INSERT\s+(?:IGNORE\s+)?INTO\s+`((?:[^`]|``)+)`\s*(\([^)]*\))?\s*VALUES\s*/i', $statement, $head ) ) {
			return null;
		}
		$columns = array();
		if ( ! empty( $head[2] ) ) {
			preg_match_all( '/`((?:[^`]|``)+)`/', $head[2], $names );
			$columns = $names[1];
		}

		$at     = strlen( $head[0] );
		$length = strlen( $statement );
		$rows   = array();
		while ( $at < $length ) {
			self::expect( $statement, $at, '(' );
			$row = array();
			do {
				self::space( $statement, $at );
				$row[] = self::value( $statement, $at );
				self::space( $statement, $at );
				$more = ',' === ( $statement[ $at ] ?? '' );
				$at  += $more ? 1 : 0;
			} while ( $more );
			self::expect( $statement, $at, ')' );
			$rows[] = $row;
			self::space( $statement, $at );
			if ( $at < $length ) {
				self::expect( $statement, $at, ',' );
				self::space( $statement, $at );
			}
		}

		return array(
			'table'   => str_replace( '``', '`', $head[1] ),
			'columns' => $columns,
			'rows'    => $rows,
		);
	}

	/**
	 * One literal at a position.
	 *
	 * @param string $sql Statement.
	 * @param int    $at  Position, moved past the value.
	 * @return string|null
	 * @throws \RuntimeException When it is not a literal.
	 */
	private static function value( string $sql, int &$at ): ?string {
		// mysqldump marks binary strings.
		if ( preg_match( '/\G_binary\s*/i', $sql, $found, 0, $at ) ) {
			$at += strlen( $found[0] );
		}
		$char = $sql[ $at ] ?? '';
		if ( "'" === $char || '"' === $char ) {
			return self::string( $sql, $at );
		}
		if ( preg_match( '/\G(?:NULL|0x([0-9a-f]*)|b\'([01]*)\'|(-?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?))/i', $sql, $found, 0, $at ) ) {
			$at += strlen( $found[0] );
			if ( 'NULL' === strtoupper( $found[0] ) ) {
				return null;
			}
			if ( isset( $found[3] ) ) {
				return $found[3];
			}
			if ( isset( $found[2] ) && 'b' === strtolower( $found[0][0] ) ) {
				return (string) bindec( $found[2] );
			}
			$hex = $found[1];

			return (string) hex2bin( ( strlen( $hex ) % 2 ? '0' : '' ) . $hex );
		}

		throw self::unreadable();
	}

	/**
	 * A quoted string.
	 *
	 * @param string $sql Statement.
	 * @param int    $at  Position of the opening quote, moved past the closing one.
	 * @return string
	 * @throws \RuntimeException When it does not close.
	 */
	private static function string( string $sql, int &$at ): string {
		$quote   = $sql[ $at++ ];
		$value   = '';
		$escapes = array(
			'0' => "\0",
			'n' => "\n",
			'r' => "\r",
			't' => "\t",
			'b' => "\x08",
			'Z' => "\x1a",
		);
		while ( true ) {
			$run    = strcspn( $sql, $quote . '\\', $at );
			$value .= substr( $sql, $at, $run );
			$at    += $run;
			if ( $at >= strlen( $sql ) ) {
				throw self::unreadable();
			}
			if ( '\\' === $sql[ $at ] ) {
				$next   = $sql[ $at + 1 ] ?? '';
				$value .= $escapes[ $next ] ?? $next;
				$at    += 2;
				continue;
			}
			++$at;
			// Two quotes in a row are one quote inside the string.
			if ( ( $sql[ $at ] ?? '' ) !== $quote ) {
				return $value;
			}
			$value .= $quote;
			++$at;
		}
	}

	/**
	 * Skips white space.
	 *
	 * @param string $sql Statement.
	 * @param int    $at  Position, moved.
	 */
	private static function space( string $sql, int &$at ): void {
		$at += strspn( $sql, " \t\r\n", $at );
	}

	/**
	 * Moves past a character that has to be there.
	 *
	 * @param string $sql  Statement.
	 * @param int    $at   Position, moved.
	 * @param string $char Character.
	 * @throws \RuntimeException When something else is there.
	 */
	private static function expect( string $sql, int &$at, string $char ): void {
		if ( ( $sql[ $at ] ?? '' ) !== $char ) {
			throw self::unreadable();
		}
		++$at;
	}

	/**
	 * The one error for rows that cannot be read.
	 *
	 * @return \RuntimeException
	 */
	private static function unreadable(): \RuntimeException {
		return new \RuntimeException( esc_html__( 'The database of the backup holds rows that cannot be read.', 'update-rehearsal' ) );
	}
}
