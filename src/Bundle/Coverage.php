<?php
/**
 * What a rehearsal copy could not run or test.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Bundle;

use AryanX\Axle\UpdateRehearsal\Limits;
use AryanX\Axle\UpdateRehearsal\Report;

defined( 'ABSPATH' ) || exit;

/**
 * A green report only speaks for what the copy could run. This lists what it
 * could not: the live services it never reaches, the drop-ins and tables it
 * leaves out. The list travels in the manifest and ends up in the report.
 */
final class Coverage {

	/**
	 * Most tables named in one note.
	 */
	private const MAX_TABLES = 20;

	/**
	 * The notes for a bundle.
	 *
	 * @param array $job Finished job: tables, each with name, mode and reason.
	 * @return array<int, array{id: string, label: string, detail: string}>
	 */
	public static function notes( array $job ): array {
		$notes = array(
			array(
				'id'     => 'outgoing',
				'label'  => __( 'Outgoing requests', 'update-rehearsal' ),
				'detail' => __( 'The copy cannot reach payment gateways, shipping rates, mail services or any other site. A plugin that needs one to start or to finish a step is not tested there.', 'update-rehearsal' ),
			),
			array(
				'id'     => 'email',
				'label'  => __( 'Email', 'update-rehearsal' ),
				'detail' => __( 'No email is sent, so order and password reset emails are not checked.', 'update-rehearsal' ),
			),
			array(
				'id'     => 'cron',
				'label'  => __( 'Scheduled tasks', 'update-rehearsal' ),
				'detail' => __( 'WP-Cron does not run in the copy, so imports, backups and other background jobs are not tried.', 'update-rehearsal' ),
			),
		);

		$counts = (array) ( $job['sample']['counts'] ?? array() );
		if ( $counts ) {
			array_unshift(
				$notes,
				array(
					'id'     => 'sample',
					'label'  => __( 'Only a sample of the content', 'update-rehearsal' ),
					'detail' => Report::sample_line( $counts ) . ' ' . __( 'The rest was not tested, and a database upgrade that takes long on the full tables was not measured. Tables of other plugins are copied as usual and may point to posts that are not in the copy, so a warning about a missing post may be caused by the sample.', 'update-rehearsal' ),
				)
			);
		}

		$skip = Limits::dropins_to_skip();
		$left = array();
		foreach ( $skip as $dropin ) {
			if ( is_file( WP_CONTENT_DIR . '/' . $dropin ) ) {
				$left[] = $dropin;
			}
		}
		if ( $left ) {
			$notes[] = array(
				'id'     => 'dropins',
				'label'  => __( 'Drop-ins left out', 'update-rehearsal' ),
				/* translators: %s: file names such as object-cache.php. */
				'detail' => sprintf( __( 'This site uses %s. The copy runs without it, so caching and a custom database layer are not tested.', 'update-rehearsal' ), implode( ', ', $left ) ),
			);
		}

		$names = array();
		foreach ( (array) ( $job['tables'] ?? array() ) as $table ) {
			if ( 'structure' === ( $table['mode'] ?? '' ) && '' !== (string) ( $table['name'] ?? '' ) ) {
				$names[] = (string) $table['name'];
			}
		}
		if ( $names ) {
			$more    = count( $names ) - self::MAX_TABLES;
			$notes[] = array(
				'id'     => 'tables',
				'label'  => __( 'Tables copied without their rows', 'update-rehearsal' ),
				/* translators: %s: table names. */
				'detail' => sprintf( __( 'These tables are empty in the copy: %s. Pages that read them show nothing there.', 'update-rehearsal' ), implode( ', ', array_slice( $names, 0, self::MAX_TABLES ) ) . ( $more > 0 ? sprintf( /* translators: %d: number of tables. */ __( ' and %d more', 'update-rehearsal' ), $more ) : '' ) ),
			);
		}

		/**
		 * Filters what the report says the copy could not run or test.
		 *
		 * @param array $notes Each with id, label and detail.
		 * @param array $job   The finished bundle job.
		 */
		$notes = (array) apply_filters( 'update_rehearsal_not_covered', $notes, $job );

		$clean = array();
		foreach ( $notes as $note ) {
			if ( is_array( $note ) && ! empty( $note['label'] ) ) {
				$clean[] = array(
					'id'     => sanitize_key( (string) ( $note['id'] ?? '' ) ),
					'label'  => (string) $note['label'],
					'detail' => (string) ( $note['detail'] ?? '' ),
				);
			}
		}

		return array_slice( $clean, 0, 30 );
	}
}
