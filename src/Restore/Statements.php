<?php
/**
 * SQL statements of a gzipped database dump.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Reads one statement at a time, without comments and the closing semicolon.
 * offset() says where the next one starts, so a later request can go on there.
 * Nothing is written to disk and nothing is run.
 */
final class Statements {

	/**
	 * Bytes read at once.
	 */
	private const CHUNK = 262144;

	/**
	 * Open gzip file.
	 *
	 * @var resource
	 */
	private $handle;

	/**
	 * Read and not yet used.
	 *
	 * @var string
	 */
	private string $buffer = '';

	/**
	 * Position in the unpacked dump of the start of the buffer.
	 *
	 * @var int
	 */
	private int $offset;

	/**
	 * Longest statement accepted.
	 *
	 * @var int
	 */
	private int $max;

	/**
	 * Opens a dump.
	 *
	 * @param string $path   Gzipped SQL file.
	 * @param int    $offset Where to start in the unpacked text.
	 * @param int    $max    Longest statement accepted, in bytes.
	 * @throws \RuntimeException When the file cannot be read.
	 */
	public function __construct( string $path, int $offset, int $max ) {
		$handle = function_exists( 'gzopen' ) ? gzopen( $path, 'rb' ) : false;
		if ( ! $handle || ( $offset > 0 && 0 !== gzseek( $handle, $offset ) ) ) {
			throw new \RuntimeException( esc_html__( 'The database file of the backup cannot be read.', 'update-rehearsal' ) );
		}
		$this->handle = $handle;
		$this->offset = $offset;
		$this->max    = $max;
	}

	/**
	 * Closes the file.
	 */
	public function __destruct() {
		gzclose( $this->handle );
	}

	/**
	 * Where the next statement starts.
	 *
	 * @return int
	 */
	public function offset(): int {
		return $this->offset;
	}

	/**
	 * The next statement, or null at the end.
	 *
	 * @return string|null
	 * @throws \RuntimeException When the dump stops in the middle of a statement or one is too long.
	 */
	public function next(): ?string {
		$out   = '';
		$at    = 0;
		$quote = '';
		while ( true ) {
			// Plain text up to the next character that can change the state.
			$run  = strcspn( $this->buffer, '' === $quote ? "'\"`;#-/" : ( '`' === $quote ? '`' : $quote . '\\' ), $at );
			$out .= substr( $this->buffer, $at, $run );
			$at  += $run;
			if ( strlen( $out ) > $this->max ) {
				throw new \RuntimeException( esc_html__( 'The database of the backup holds a statement that is too long to read. The limit is set by the update_rehearsal_backup_max_statement_bytes filter.', 'update-rehearsal' ) );
			}
			// Every decision below looks at up to three characters.
			if ( strlen( $this->buffer ) - $at < 3 && $this->fill( $at ) ) {
				continue;
			}
			if ( $at >= strlen( $this->buffer ) ) {
				break;
			}
			$char = $this->buffer[ $at ];
			$next = $this->buffer[ $at + 1 ] ?? '';

			if ( '' !== $quote ) {
				if ( '\\' === $char ) {
					$out .= $char . $next;
					$at  += 2;
					continue;
				}
				$out  .= $char;
				$quote = $char === $quote ? '' : $quote;
				++$at;
			} elseif ( "'" === $char || '"' === $char || '`' === $char ) {
				$quote = $char;
				$out  .= $char;
				++$at;
			} elseif ( ';' === $char ) {
				++$at;
				$this->drop( $at );
				$statement = trim( $out );
				if ( '' !== $statement ) {
					return $statement;
				}
				$out = '';
				$at  = 0;
			} elseif ( '#' === $char || ( '-' === $char && '-' === $next && ctype_space( $this->buffer[ $at + 2 ] ?? ' ' ) ) ) {
				$this->skip_past( $at, "\n" );
				$out .= "\n";
			} elseif ( '/' === $char && '*' === $next ) {
				$at += 2;
				$this->skip_past( $at, '*/' );
				$out .= ' ';
			} else {
				$out .= $char;
				++$at;
			}
		}
		if ( '' !== $quote || '' !== trim( $out ) ) {
			throw new \RuntimeException( esc_html__( 'The database of the backup stops in the middle of a statement, so the backup is incomplete.', 'update-rehearsal' ) );
		}
		$this->drop( $at );

		return null;
	}

	/**
	 * Moves past the next occurrence of a marker, or to the end.
	 *
	 * @param int    $at     Position in the buffer, by reference.
	 * @param string $marker What closes the comment.
	 */
	private function skip_past( int &$at, string $marker ): void {
		while ( false === ( $found = strpos( $this->buffer, $marker, $at ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
			// Keep the last character: the marker can straddle two reads.
			$this->drop( max( $at, strlen( $this->buffer ) - strlen( $marker ) + 1 ) );
			$at = 0;
			if ( ! $this->fill( $at ) ) {
				$at = strlen( $this->buffer );
				return;
			}
		}
		$at = $found + strlen( $marker );
	}

	/**
	 * Forgets the used part of the buffer.
	 *
	 * @param int $bytes How much.
	 */
	private function drop( int $bytes ): void {
		$bytes         = min( $bytes, strlen( $this->buffer ) );
		$this->buffer  = (string) substr( $this->buffer, $bytes );
		$this->offset += $bytes;
	}

	/**
	 * Reads more, after forgetting what is used.
	 *
	 * @param int $at Position in the buffer, moved with it.
	 * @return bool False at the end of the file.
	 */
	private function fill( int &$at ): bool {
		$more = gzread( $this->handle, self::CHUNK );
		if ( false === $more || '' === $more ) {
			return false;
		}
		$this->drop( $at );
		$at            = 0;
		$this->buffer .= $more;

		return true;
	}
}
