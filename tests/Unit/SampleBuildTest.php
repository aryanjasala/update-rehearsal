<?php
/**
 * A sample from the Start button to the stored verdict.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Admin\Page;
use AryanX\Axle\UpdateRehearsal\Bundle\Builder;
use AryanX\Axle\UpdateRehearsal\Bundle\Code;
use AryanX\Axle\UpdateRehearsal\Bundle\Estimate;
use AryanX\Axle\UpdateRehearsal\Bundle\Ledger;
use AryanX\Axle\UpdateRehearsal\Limits;
use AryanX\Axle\UpdateRehearsal\Report;
use AryanX\Axle\UpdateRehearsal\Settings;
use AryanX\Axle\UpdateRehearsal\TestUrls;
use AryanX\Axle\UpdateRehearsal\Tests\Doubles\Theme;
use AryanX\Axle\UpdateRehearsal\Updates;
use Brain\Monkey\Functions;
use Mockery;

/**
 * The real builder, estimate, choice and export over the SQLite shop.
 */
final class SampleBuildTest extends SampleFixture {

	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'get_plugins' )->justReturn( array() );
		Functions\when( 'get_stylesheet' )->justReturn( 'kitchen' );
		Functions\when( 'get_template' )->justReturn( 'kitchen' );
		Functions\when( 'wp_get_theme' )->justReturn( new Theme( array( 'Name' => 'Kitchen', 'Version' => '1.4' ) ) );

		$this->posts( 1, 300 );
		$this->meta( 1, 'note', 'old-meta' );
		$this->meta( 300, 'note', 'new-meta' );
	}

	/**
	 * The code is 10 MB and the limit 11 MB, so a database of 300 posts at 40 KB each is over and 50 are not.
	 */
	private function too_big(): void {
		$this->wpdb->row_bytes = array( 'wp_posts' => 40000 );
		$this->cache           = array();
		Functions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) {
				return 'update_rehearsal_bundle_max_bytes' === $hook ? 11 * Limits::MB : $value;
			}
		);
	}

	private function code(): Code {
		$code = Mockery::mock( Code::class );
		$code->shouldReceive( 'files' )->andReturn( array() );
		$code->shouldReceive( 'includes_inactive' )->andReturn( false );
		$measure = array(
			'bytes'    => 40 * Limits::MB,
			'packed'   => 10 * Limits::MB,
			'folders'  => array(),
			'measured' => 1,
		);
		$code->shouldReceive( 'measure' )->andReturn( $measure );
		$code->shouldReceive( 'cached' )->andReturn( $measure );

		return $code;
	}

	private function estimate(): Estimate {
		return new Estimate( $this->database(), $this->code() );
	}

	private function builder(): Builder {
		$urls = Mockery::mock( TestUrls::class );
		$urls->shouldReceive( 'all' )->andReturn( array( TestUrls::entry( '/', 'Home' ) ) );

		return new Builder( new Settings(), $this->database(), $this->code(), Mockery::mock( Updates::class ), $this->estimate(), $urls );
	}

	/**
	 * Builds to the end.
	 *
	 * @return array{0: array, 1: array, 2: string} Last progress, manifest and the SQL of all parts.
	 */
	private function build( Builder $builder, array $state ): array {
		for ( $i = 0; $i < 50 && ! $state['done'] && 'failed' !== $state['phase']; $i++ ) {
			$state = $builder->step( $state['id'] );
		}
		$dir      = Limits::work_dir() . $state['id'] . '/';
		$manifest = is_file( $dir . 'manifest.json' ) ? json_decode( file_get_contents( $dir . 'manifest.json' ), true ) : array();
		$sql      = '';
		foreach ( glob( $dir . 'part-*.zip' ) as $part ) {
			$zip = new \ZipArchive();
			$zip->open( $part );
			for ( $i = 0; $i < $zip->count(); $i++ ) {
				$sql .= $zip->getFromIndex( $i );
			}
			$zip->close();
		}

		return array( $state, $manifest, $sql );
	}

	public function test_the_estimate_offers_a_sample_only_over_the_limit(): void {
		$this->assertNull( $this->estimate()->get()['sample'] );

		$this->too_big();
		$estimate = $this->estimate()->get();

		$this->assertTrue( $estimate['over_limit'] );
		$this->assertSame( 50, $estimate['sample']['posts'] );
		$this->assertSame( 300, $estimate['sample']['posts_total'] );
		$this->assertLessThan( $estimate['max_bytes'], $estimate['sample']['bytes'] );
	}

	public function test_a_site_that_fits_is_copied_whole_even_when_a_sample_is_asked_for(): void {
		$builder = $this->builder();

		list( $state, $manifest, $sql ) = $this->build( $builder, $builder->create( array( 'sample' => true ), 'cli' ) );

		$this->assertTrue( $state['done'], $state['error'] );
		$this->assertNull( $manifest['sample'] );
		$this->assertStringContainsString( 'old-meta', $sql );
		$this->assertNotContains( 'sample', array_column( $manifest['not_covered'], 'id' ) );
	}

	public function test_a_site_over_the_limit_is_still_refused_without_the_sample(): void {
		$this->too_big();

		$this->assertSame( 'update_rehearsal_too_big', $this->builder()->create( array() )->get_error_code() );
	}

	public function test_a_sample_bundle_holds_the_chosen_rows_and_says_so(): void {
		$this->too_big();
		$builder = $this->builder();
		$state   = $builder->create(
			array(
				'sample' => true,
				'user'   => 1,
			)
		);
		$this->assertSame( 'sample', $state['phase'] );

		list( $state, $manifest, $sql ) = $this->build( $builder, $state );

		$this->assertTrue( $state['done'], $state['error'] );
		$this->assertStringContainsString( 'new-meta', $sql );
		$this->assertStringNotContainsString( 'old-meta', $sql );
		$this->assertSame( 50, $manifest['sample']['posts'] );
		$this->assertSame( 300, $manifest['sample']['posts_total'] );
		$this->assertSame( 'sample', $manifest['not_covered'][0]['id'] );
		$this->assertStringContainsString( '50 of 300 posts', $manifest['not_covered'][0]['detail'] );
		$this->assertNotContains( 'sample.json', $manifest['files'], 'the list stays on the site' );
		$this->assertSame( 50, Ledger::sample_of( $state['id'], 1 )['posts'] );
		$this->assertNull( Ledger::sample_of( $state['id'], 2 ) );
	}

	public function test_a_lost_list_fails_the_bundle(): void {
		$this->too_big();
		$builder = $this->builder();
		$state   = $builder->create( array( 'sample' => true ), 'cli' );
		$state   = $builder->step( $state['id'] );
		$dir     = Limits::work_dir() . $state['id'] . '/';
		for ( $i = 0; $i < 10 && 'sample' === $state['phase']; $i++ ) {
			$state = $builder->step( $state['id'] );
		}
		if ( is_file( $dir . 'sample.json' ) ) {
			unlink( $dir . 'sample.json' );
		}
		if ( $state['done'] ) {
			$this->markTestSkipped( 'The bundle finished in one step.' );
		}

		list( $state ) = $this->build( $this->builder(), $state );

		$this->assertSame( 'failed', $state['phase'] );
		$this->assertStringContainsString( 'sample list is missing', $state['error'] );
	}

	public function test_a_query_that_fails_fails_the_bundle(): void {
		$this->too_big();
		$builder          = $this->builder();
		$state            = $builder->create( array( 'sample' => true ), 'cli' );
		$this->wpdb->fail = '/SELECT \* FROM `wp_postmeta`/';

		list( $state ) = $this->build( $builder, $state );

		$this->assertSame( 'failed', $state['phase'] );
		$this->assertStringContainsString( 'wp_postmeta', $state['error'] );
	}

	public function test_a_restore_is_never_a_sample(): void {
		$error = $this->builder()->create(
			array(
				'backup' => 'abcdefabcdef',
				'sample' => true,
			),
			'cli'
		);

		$this->assertSame( 'update_rehearsal_sample_backup', $error->get_error_code() );
	}

	public function test_the_report_names_the_sample(): void {
		$sample = array(
			'posts'        => 1200,
			'posts_total'  => 210000,
			'orders'       => 50,
			'orders_total' => 900,
			'size'         => 50,
		);
		$report = Report::sanitize(
			array(
				'verdict' => 'green',
				'sample'  => $sample,
				'items'   => array(
					array(
						'type' => 'plugin',
						'name' => 'Shop Kit',
						'from' => '1',
						'to'   => '2',
					),
				),
			)
		);

		$this->assertSame( 1200, $report['sample']['posts'] );
		$this->assertSame( 'Shop Kit 1 to 2 (sample)', Report::title( $report ) );
		$this->assertSame( 'Tested on a sample: 1,200 of 210,000 posts and 50 of 900 orders.', Report::sample_line( $report['sample'] ) );
		$this->assertNull( Report::sanitize( array( 'verdict' => 'green' ) )['sample'] );
	}

	public function test_the_size_box_offers_the_sample_with_its_counts(): void {
		$this->too_big();
		$estimate = $this->estimate()->get();

		$html = Page::estimate_html( $estimate );

		$this->assertStringContainsString( 'Too big to copy whole. Rehearse with a sample: about 50 of 300 posts', $html );
		$this->assertStringContainsString( 'urh-sample-start', $html );
		$this->assertStringContainsString( 'data-state="over"', $html );
		$this->assertStringNotContainsString( 'urh-sample-start', Page::estimate_html( array( 'sample' => null ) + $estimate ) );
	}
}
