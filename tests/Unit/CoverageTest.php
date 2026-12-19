<?php
/**
 * Tests for the list of what the copy could not run.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Bundle\Coverage;
use AryanX\Axle\UpdateRehearsal\Report;
use Brain\Monkey\Filters;

/**
 * The not covered notes in the manifest and the report.
 */
final class CoverageTest extends PluginTestCase {

	private function ids( array $notes ): array {
		return array_column( $notes, 'id' );
	}

	public function test_a_plain_site_lists_the_services_the_copy_never_reaches(): void {
		$notes = Coverage::notes( array( 'tables' => array( array( 'name' => 'wp_posts', 'mode' => 'full' ) ) ) );

		$this->assertSame( array( 'outgoing', 'email', 'cron' ), $this->ids( $notes ) );
	}

	public function test_tables_without_rows_are_named(): void {
		$notes = Coverage::notes( array( 'tables' => array( array( 'name' => 'wp_big_log', 'mode' => 'structure' ), array( 'name' => 'wp_posts', 'mode' => 'full' ) ) ) );

		$this->assertContains( 'tables', $this->ids( $notes ) );
		$detail = $notes[ array_search( 'tables', $this->ids( $notes ), true ) ]['detail'];
		$this->assertStringContainsString( 'wp_big_log', $detail );
		$this->assertStringNotContainsString( 'wp_posts', $detail );
	}

	public function test_a_drop_in_that_exists_is_named(): void {
		wp_mkdir_p( WP_CONTENT_DIR );
		file_put_contents( WP_CONTENT_DIR . '/object-cache.php', '<?php' );
		$notes = Coverage::notes( array() );
		unlink( WP_CONTENT_DIR . '/object-cache.php' );

		$this->assertContains( 'dropins', $this->ids( $notes ) );
	}

	public function test_the_filter_can_add_and_remove_notes_and_bad_entries_are_dropped(): void {
		Filters\expectApplied( 'update_rehearsal_not_covered' )->once()->andReturn(
			array(
				array( 'id' => 'gateway', 'label' => 'Gateway', 'detail' => 'Needs the internet.' ),
				array( 'id' => 'no-label' ),
				'junk',
			)
		);

		$this->assertSame( array( array( 'id' => 'gateway', 'label' => 'Gateway', 'detail' => 'Needs the internet.' ) ), Coverage::notes( array() ) );
	}

	public function test_the_report_keeps_clean_not_covered_notes(): void {
		$report = Report::sanitize(
			array(
				'status'      => 'finished',
				'not_covered' => array( array( 'id' => 'cron', 'label' => 'Scheduled tasks', 'detail' => 'Not run.', 'extra' => 'x' ) ),
			)
		);

		$this->assertSame( array( array( 'id' => 'cron', 'label' => 'Scheduled tasks', 'detail' => 'Not run.' ) ), $report['not_covered'] );
	}
}
