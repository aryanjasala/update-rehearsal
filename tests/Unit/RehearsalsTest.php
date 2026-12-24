<?php
/**
 * Tests for storing reports.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Bundle\Ledger;
use AryanX\Axle\UpdateRehearsal\Rehearsals;
use AryanX\Axle\UpdateRehearsal\Tests\Doubles\Post;
use AryanX\Axle\UpdateRehearsal\Tests\Doubles\User;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * Reports are private posts; the latest verdict per update is remembered.
 */
final class RehearsalsTest extends PluginTestCase {

	/**
	 * Posts by ID.
	 *
	 * @var array<int, Post>
	 */
	private $posts = array();

	/**
	 * Post meta: ID => key => value.
	 *
	 * @var array
	 */
	private $meta = array();

	protected function setUp(): void {
		parent::setUp();

		$this->posts = array();
		$this->meta  = array();
		Functions\when( 'wp_insert_post' )->alias(
			function ( $args ) {
				$id                 = 100 + count( $this->posts );
				$this->posts[ $id ] = new Post( array( 'ID' => $id ) + $args + array( 'post_date_gmt' => '2026-10-23 08:00:00' ) );
				return $id;
			}
		);
		Functions\when( 'update_post_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'get_post_meta' )->alias(
			function ( $id, $key ) {
				return $this->meta[ $id ][ $key ] ?? '';
			}
		);
		Functions\when( 'get_post' )->alias(
			function ( $id ) {
				return $this->posts[ $id ] ?? null;
			}
		);
		Functions\when( 'get_userdata' )->justReturn( new User( 1, 'admin' ) );
	}

	private function report( string $verdict = 'green' ): array {
		return array(
			'status'  => 'finished',
			'verdict' => $verdict,
			'items'   => array(
				array(
					'key'  => 'plugin:shop-kit/shop-kit.php',
					'type' => 'plugin',
					'name' => 'Shop Kit',
					'from' => '2.0',
					'to'   => '2.1',
				),
			),
			'php'     => array(
				'from' => '8.3',
				'to'   => '8.4',
			),
			'bundle'  => array( 'id' => str_repeat( 'b', 32 ) ),
			'urls'    => array( array( 'path' => '/' ) ),
		);
	}

	/**
	 * Notes the bundle the sample report names, as the builder does.
	 *
	 * @param int $user Who asked for it.
	 */
	private function built( int $user = 1 ): void {
		Ledger::note( str_repeat( 'b', 32 ), $user, array( array( 'key' => 'plugin:shop-kit/shop-kit.php', 'to' => '2.1' ) ), '8.4' );
	}

	public function test_a_sample_bundle_marks_the_verdict_whatever_the_browser_says(): void {
		$this->built();
		Ledger::sample( str_repeat( 'b', 32 ), array( 'posts' => 50, 'posts_total' => 300, 'size' => 50 ) );
		$rehearsals = new Rehearsals();

		$saved = $rehearsals->save( $this->report(), 1 );

		$this->assertSame( 300, $saved['report']['sample']['posts_total'] );
		$this->assertStringContainsString( '(sample)', $saved['title'] );
		$this->assertTrue( $rehearsals->latest( 'plugin:shop-kit/shop-kit.php' )['sample'] );
	}

	public function test_a_report_for_a_bundle_the_server_built_is_remembered(): void {
		$this->built();
		$saved = ( new Rehearsals() )->save( $this->report(), 1 );

		$this->assertTrue( $saved['report']['verified'] );
		$this->assertSame( 'green', ( new Rehearsals() )->latest( 'plugin:shop-kit/shop-kit.php', '2.1' )['verdict'] );
	}

	public function test_a_report_nobody_built_a_bundle_for_is_stored_but_not_remembered(): void {
		$rehearsals = new Rehearsals();

		// No bundle at all.
		$rehearsals->save( $this->report(), 1 );
		// Built for someone else.
		$this->built( 2 );
		$rehearsals->save( $this->report(), 1 );
		// Another version than the one built.
		$this->built();
		$other                   = $this->report();
		$other['items'][0]['to'] = '9.9';
		$rehearsals->save( $other, 1 );

		$this->assertArrayNotHasKey( Rehearsals::LATEST_OPTION, $this->options );
		$this->assertCount( 3, $this->posts );
	}

	public function test_the_proof_can_be_switched_off_with_a_filter(): void {
		Filters\expectApplied( 'update_rehearsal_require_bundle_proof' )->andReturn( false );
		( new Rehearsals() )->save( $this->report(), 1 );

		$this->assertArrayHasKey( 'plugin:shop-kit/shop-kit.php', $this->options[ Rehearsals::LATEST_OPTION ] );
	}

	public function test_register_adds_the_post_type_on_init(): void {
		$rehearsals = new Rehearsals();
		$rehearsals->register();
		$this->assertNotFalse( has_action( 'init', array( $rehearsals, 'register_post_type' ) ) );

		Functions\expect( 'register_post_type' )->once()->with(
			'upd_rehearsal',
			\Mockery::on(
				static function ( $args ) {
					return false === $args['public'] && false === $args['show_ui'] && false === $args['delete_with_user'];
				}
			)
		);
		$rehearsals->register_post_type();
		$this->assertLessThanOrEqual( 20, strlen( Rehearsals::POST_TYPE ) );
	}

	public function test_save_stores_the_report_remembers_each_update_and_fires_finished(): void {
		$this->built();
		Actions\expectDone( 'update_rehearsal_rehearsal_finished' )->once()->with(
			\Mockery::on(
				static function ( $report ) {
					return 'green' === $report['verdict'];
				}
			),
			100
		);
		Actions\expectDone( 'update_rehearsal_rehearsal_failed' )->never();

		$saved = ( new Rehearsals() )->save( $this->report(), 1 );

		$this->assertSame( 100, $saved['id'] );
		$this->assertSame( 'Shop Kit 2.0 to 2.1, PHP 8.3 to 8.4', $saved['title'] );
		$this->assertSame( 'green', $saved['verdict'] );
		$this->assertSame( 'admin', $saved['user'] );
		$this->assertSame( 'upd_rehearsal', $this->posts[100]->post_type );
		$this->assertSame( '/', $saved['report']['urls'][0]['path'] );

		$latest = $this->options[ Rehearsals::LATEST_OPTION ];
		$this->assertSame( array( 'plugin:shop-kit/shop-kit.php', 'php:8.4' ), array_keys( $latest ) );
		$this->assertSame( '2.1', $latest['plugin:shop-kit/shop-kit.php']['to'] );
	}

	public function test_a_plugin_tried_again_is_the_newest_entry_and_the_oldest_are_cut(): void {
		$this->built();
		$old = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$old[ 'plugin:p' . $i . '/p.php' ] = array(
				'id'      => $i,
				'verdict' => 'green',
				'time'    => 1,
				'to'      => '1',
			);
		}
		$this->options[ Rehearsals::LATEST_OPTION ] = array( 'plugin:shop-kit/shop-kit.php' => array( 'id' => 1, 'verdict' => 'red', 'time' => 1, 'to' => '2.0' ) ) + $old;

		( new Rehearsals() )->save( $this->report(), 1 );

		$latest = $this->options[ Rehearsals::LATEST_OPTION ];
		$this->assertCount( 200, $latest );
		$this->assertArrayHasKey( 'plugin:shop-kit/shop-kit.php', $latest, 'the entry just written is kept' );
		$this->assertSame( 'plugin:shop-kit/shop-kit.php', array_keys( $latest )[198] );
		$this->assertArrayNotHasKey( 'plugin:p0/p.php', $latest );
	}

	public function test_dates_carry_their_zone_and_show_in_the_site_format(): void {
		$this->options['date_format'] = 'j F Y';
		$this->options['time_format'] = 'g:i a';
		$saved = ( new Rehearsals() )->save( $this->report(), 1 );

		// Stored as GMT; the zone is spelled out, so a browser never reads it as local time.
		$this->assertSame( '2026-10-23T08:00:00+00:00', $saved['date'] );
		$this->assertSame( '23 October 2026 8:00 am', $saved['when'] );
		$this->assertSame( $saved['when'], Rehearsals::summary( $saved )['when'] );

		Filters\expectApplied( 'update_rehearsal_date_format' )->once()->with( 'j F Y g:i a' )->andReturn( 'Y-m-d' );
		$this->assertSame( '2026-10-23', Rehearsals::when( (int) strtotime( '2026-10-23 08:00:00 UTC' ) ) );
	}

	public function test_a_failed_run_fires_failed_and_is_not_remembered(): void {
		Actions\expectDone( 'update_rehearsal_rehearsal_failed' )->once()->with(
			\Mockery::on(
				static function ( $error ) {
					return $error instanceof \WP_Error && 'Playground did not start.' === $error->get_error_message();
				}
			),
			\Mockery::on(
				static function ( $context ) {
					return 100 === $context['post_id'] && 'Shop Kit' === $context['items'][0]['name'];
				}
			)
		);
		Actions\expectDone( 'update_rehearsal_rehearsal_finished' )->never();

		$saved = ( new Rehearsals() )->save(
			array(
				'status' => 'failed',
				'error'  => 'Playground did not start.',
			) + $this->report(),
			1
		);

		$this->assertSame( 'failed', $saved['verdict'] );
		$this->assertArrayNotHasKey( Rehearsals::LATEST_OPTION, $this->options );
	}

	public function test_save_passes_on_insert_errors(): void {
		$error = new \WP_Error( 'db', 'no' );
		Functions\when( 'wp_insert_post' )->justReturn( $error );

		$this->assertSame( $error, ( new Rehearsals() )->save( $this->report(), 1 ) );
	}

	public function test_get_returns_null_for_other_posts(): void {
		$this->posts[5] = new Post(
			array(
				'ID'        => 5,
				'post_type' => 'post',
			)
		);
		$this->assertNull( ( new Rehearsals() )->get( 5 ) );
		$this->assertNull( ( new Rehearsals() )->get( 6 ) );
	}

	public function test_latest_only_counts_the_version_on_offer(): void {
		$this->built();
		$rehearsals = new Rehearsals();
		$rehearsals->save( $this->report( 'amber' ), 1 );

		$this->assertSame( 'amber', $rehearsals->latest( 'plugin:shop-kit/shop-kit.php', '2.1' )['verdict'] );
		$this->assertNull( $rehearsals->latest( 'plugin:shop-kit/shop-kit.php', '2.2' ) );
		$this->assertNull( $rehearsals->latest( 'plugin:other/other.php' ) );

		unset( $this->posts[100] );
		$this->assertNull( $rehearsals->latest( 'plugin:shop-kit/shop-kit.php' ), 'a deleted report does not count' );
	}

	public function test_list_queries_newest_first_and_filters_by_verdict(): void {
		$rehearsals = new Rehearsals();
		$rehearsals->save( $this->report( 'red' ), 1 );
		\WP_Query::$queue = array(
			array(
				'posts'       => array( 100 ),
				'found_posts' => 1,
			),
		);

		$found = $rehearsals->list(
			array(
				'verdict'  => 'red',
				'per_page' => 500,
			)
		);

		$this->assertSame( 1, $found['total'] );
		$this->assertSame( 'red', $found['items'][0]['verdict'] );
		$this->assertSame( 1, $found['items'][0]['pages'] );
		$args = \WP_Query::$made[0];
		$this->assertSame( 100, $args['posts_per_page'] );
		$this->assertSame( 'red', $args['meta_value'] );
		$this->assertSame( 'DESC', $args['order'] );
	}

	public function test_the_list_reads_whole_posts_so_each_rehearsal_costs_no_query_of_its_own(): void {
		$rehearsals = new Rehearsals();
		$rehearsals->save( $this->report( 'green' ), 1 );
		\WP_Query::$queue = array(
			array(
				'posts'       => array( $this->posts[100] ),
				'found_posts' => 1,
			),
		);
		Functions\expect( 'cache_users' )->once()->with( array( 1 ) );

		$found = $rehearsals->list();
		$this->assertSame( 100, $found['items'][0]['id'] );
		$this->assertArrayNotHasKey( 'fields', \WP_Query::$made[0] );
	}

	public function test_purge_deletes_old_reports_in_a_batch(): void {
		Functions\expect( 'get_posts' )->once()->with(
			\Mockery::on(
				static function ( $args ) {
					return 'upd_rehearsal' === $args['post_type'] && 50 === $args['posts_per_page'] && isset( $args['date_query'][0]['before'] );
				}
			)
		)->andReturn( array( 3, 4 ) );
		Functions\expect( 'wp_delete_post' )->twice()->with( \Mockery::type( 'int' ), true );

		$this->assertSame( 2, ( new Rehearsals() )->purge( 90, 50 ) );
	}
}
