<?php
/**
 * PHP serialized text, read as text.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * A backup is untrusted, so nothing in it is ever unserialized. This walks the
 * text, which is enough to empty a password and to read a list of names, and
 * creates no objects and runs no code.
 */
final class Serialized {

	/**
	 * Deepest nesting followed.
	 */
	private const DEPTH = 64;

	/**
	 * Empties every string stored under a secret key.
	 *
	 * @param string   $value     Serialized text.
	 * @param callable $is_secret Whether a key and its string value are a secret: ( string $key, string $value ) => bool.
	 * @return string The same text when it cannot be read or nothing matched.
	 */
	public static function scrub( string $value, callable $is_secret ): string {
		$at    = 0;
		$found = array();
		if ( ! self::walk( $value, $at, 0, '', $is_secret, $found ) || strlen( $value ) !== $at ) {
			return $value;
		}
		foreach ( array_reverse( $found ) as $span ) {
			$value = substr_replace( $value, 's:0:"";', $span[0], $span[1] );
		}

		return $value;
	}

	/**
	 * Every string of a serialized list, such as active_plugins.
	 *
	 * @param string $value Serialized text.
	 * @return string[]
	 */
	public static function strings( string $value ): array {
		$strings = array();
		$at      = 0;
		$found   = array();
		$collect = static function ( string $key, string $item ) use ( &$strings ): bool {
			$strings[] = $item;
			return false;
		};

		return self::walk( $value, $at, 0, '', $collect, $found ) ? $strings : array();
	}

	/**
	 * Reads one value.
	 *
	 * @param string   $text      Serialized text.
	 * @param int      $at        Position, moved past the value.
	 * @param int      $depth     Nesting.
	 * @param string   $key       Key the value is stored under.
	 * @param callable $is_secret See scrub().
	 * @param array    $found     Start and length of each secret string.
	 * @return bool False when the text is not serialized data.
	 */
	private static function walk( string $text, int &$at, int $depth, string $key, callable $is_secret, array &$found ): bool {
		if ( $depth > self::DEPTH ) {
			return false;
		}
		if ( preg_match( '/\G(?:N;|[bidrR]:[^;]*;)/', $text, $match, 0, $at ) ) {
			$at += strlen( $match[0] );
			return true;
		}
		$start = $at;
		$item  = self::text( $text, $at );
		if ( null !== $item ) {
			if ( $is_secret( $key, $item ) ) {
				$found[] = array( $start, $at - $start );
			}
			return true;
		}
		// Custom serialized objects (C:) are skipped as one block.
		if ( preg_match( '/\GC:\d+:"[^"]*":(\d+):\{/', $text, $match, 0, $at ) ) {
			$at += strlen( $match[0] ) + (int) $match[1] + 1;
			return $at <= strlen( $text );
		}
		if ( ! preg_match( '/\G(?:a|O:\d+:"[^"]*"):(\d+):\{/', $text, $match, 0, $at ) ) {
			return false;
		}
		$at += strlen( $match[0] );
		for ( $i = 0, $count = (int) $match[1]; $i < $count; $i++ ) {
			if ( preg_match( '/\Gi:(-?\d+);/', $text, $number, 0, $at ) ) {
				$name = $number[1];
				$at  += strlen( $number[0] );
			} else {
				$name = self::text( $text, $at );
			}
			if ( null === $name || ! self::walk( $text, $at, $depth + 1, $name, $is_secret, $found ) ) {
				return false;
			}
		}
		if ( '}' !== ( $text[ $at ] ?? '' ) ) {
			return false;
		}
		++$at;

		return true;
	}

	/**
	 * A serialized string at a position.
	 *
	 * @param string $text Serialized text.
	 * @param int    $at   Position, moved past it when it is a string.
	 * @return string|null
	 */
	private static function text( string $text, int &$at ): ?string {
		if ( ! preg_match( '/\Gs:(\d+):"/', $text, $match, 0, $at ) ) {
			return null;
		}
		$length = (int) $match[1];
		$from   = $at + strlen( $match[0] );
		if ( $length > strlen( $text ) - $from || '";' !== substr( $text, $from + $length, 2 ) ) {
			return null;
		}
		$at = $from + $length + 2;

		return (string) substr( $text, $from, $length );
	}
}
