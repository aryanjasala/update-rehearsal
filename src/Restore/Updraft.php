<?php
/**
 * UpdraftPlus backup sets on this server.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Restore;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the sets in the UpdraftPlus folder from their file names. It only ever
 * reads: nothing in that folder is written, moved or removed.
 */
class Updraft {

	/**
	 * The names UpdraftPlus gives its files: date, site name, 12 character ID, what is inside.
	 */
	private const NAME = '/^backup_(\d{4}-\d{2}-\d{2}-\d{4})_.*_([0-9a-f]{12})-(db|plugins|themes|uploads|others)(\d*)\.(zip|gz|gz\.crypt)$/';

	/**
	 * The folder UpdraftPlus stores backups in.
	 *
	 * @return string With a trailing slash.
	 */
	public function folder(): string {
		$dir = untrailingslashit( (string) get_option( 'updraft_dir', '' ) );
		if ( '' === $dir ) {
			$dir = WP_CONTENT_DIR . '/updraft';
		} elseif ( ! preg_match( '#^([a-zA-Z]:|[/\\\\])#', $dir ) ) {
			$dir = WP_CONTENT_DIR . '/' . $dir;
		}

		/**
		 * Filters the folder read for UpdraftPlus backups.
		 *
		 * @param string $dir The folder UpdraftPlus is set to use.
		 */
		return trailingslashit( (string) apply_filters( 'update_rehearsal_updraft_dir', $dir ) );
	}

	/**
	 * The backup sets, newest first.
	 *
	 * @return array<string, array{id: string, date: string, files: array<string, string[]>, bytes: int, problem: string}>
	 */
	public function sets(): array {
		$folder = $this->folder();
		$sets   = array();
		foreach ( is_dir( $folder ) ? (array) scandir( $folder ) : array() as $name ) {
			$path = $folder . $name;
			if ( ! preg_match( self::NAME, (string) $name, $found ) || ! is_file( $path ) || is_link( $path ) ) {
				continue;
			}
			list( , $date, $id, $entity, $index, $extension ) = $found;
			$sets[ $id ]                                      = $sets[ $id ] ?? array(
				'id'        => $id,
				'date'      => substr( $date, 0, 10 ) . ' ' . substr( $date, 11, 2 ) . ':' . substr( $date, 13, 2 ),
				'files'     => array(),
				'bytes'     => 0,
				'problem'   => '',
				'encrypted' => false,
			);
			if ( 'gz.crypt' === $extension ) {
				$sets[ $id ]['encrypted'] = true;
				continue;
			}
			// An extra database (db1) is another database than the site's.
			if ( ( 'db' === $entity ) !== ( 'gz' === $extension ) || ( 'db' === $entity && '' !== $index ) ) {
				continue;
			}
			$sets[ $id ]['files'][ $entity ][ (int) $index ] = $path;
			$sets[ $id ]['bytes']                           += (int) filesize( $path );
		}
		foreach ( $sets as &$set ) {
			foreach ( $set['files'] as &$files ) {
				ksort( $files );
				$files = array_values( $files );
			}
			unset( $files );
			$set['problem'] = self::problem( $set );
			unset( $set['encrypted'] );
		}
		unset( $set );
		uasort( $sets, static fn( array $a, array $b ): int => strcmp( $b['date'], $a['date'] ) );

		return $sets;
	}

	/**
	 * Why a set cannot be rehearsed, or ''.
	 *
	 * @param array $set Set.
	 * @return string
	 */
	private static function problem( array $set ): string {
		if ( $set['encrypted'] ) {
			return __( 'The database is encrypted. Encrypted backups cannot be rehearsed yet.', 'update-rehearsal' );
		}
		if ( empty( $set['files']['db'] ) ) {
			return __( 'No database file. If the backup is in remote storage, download it in UpdraftPlus first.', 'update-rehearsal' );
		}
		if ( empty( $set['files']['plugins'] ) || empty( $set['files']['themes'] ) ) {
			return __( 'No plugin or theme files. Pick a set that has the database, plugins and themes.', 'update-rehearsal' );
		}

		return '';
	}
}
