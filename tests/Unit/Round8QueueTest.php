<?php
/**
 * Tests for the rehearsal queue and the marks on Dashboard > Updates.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Admin\UpdatesScreen;
use AryanX\Axle\UpdateRehearsal\Queue;
use AryanX\Axle\UpdateRehearsal\Rehearsals;
use AryanX\Axle\UpdateRehearsal\Settings;
use AryanX\Axle\UpdateRehearsal\Updates;
use Brain\Monkey\Functions;
use Mockery;

/**
 * Queued once per version, cancellable, off until turned on.
 */
final class Round8QueueTest extends PluginTestCase {

	/**
	 * Pending updates.
	 *
	 * @var array[]
	 */
	private array $pending = array();

	/**
	 * Rehearsals by key.
	 *
	 * @var array<string, array>
	 */
	private array $done = array();

	protected function setUp(): void {
		parent::setUp();

		$this->pending = array( $this->plugin( 'shop/shop.php', '2.0' ), $this->plugin( 'idle/idle.php', '2.0' ) );
		$this->done    = array();

		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'add_query_arg' )->alias(
			static function ( ...$args ) {
				$url  = is_array( $args[0] ) ? $args[1] : $args[2];
				$more = is_array( $args[0] ) ? $args[0] : array( $args[0] => $args[1] );
				return $url . ( $more ? '&' . http_build_query( $more ) : '' );
			}
		);
		Functions\when( 'wp_nonce_url' )->alias( static fn( $url ) => $url . '&_wpnonce=x' );
		Functions\when( 'human_time_diff' )->justReturn( '2 hours' );
		$this->options['active_plugins'] = array( 'shop/shop.php' );
		$this->options[ Settings::OPTION ] = array( 'queue_updates' => true );
	}

	private function plugin( string $file, string $to ): array {
		return array(
			'key'     => 'plugin:' . $file,
			'type'    => 'plugin',
			'id'      => $file,
			'name'    => $file,
			'from'    => '1.0',
			'to'      => $to,
			'package' => '',
		);
	}

	private function updates(): Updates {
		$updates = Mockery::mock( Updates::class );
		$updates->shouldReceive( 'pending' )->andReturnUsing( fn() => $this->pending );

		return $updates;
	}

	private function rehearsals(): Rehearsals {
		$rehearsals = Mockery::mock( Rehearsals::class );
		$rehearsals->shouldReceive( 'latest' )->andReturnUsing( fn( $key ) => $this->done[ $key ] ?? null );

		return $rehearsals;
	}

	private function queue(): Queue {
		return new Queue( $this->updates(), $this->rehearsals(), new Settings() );
	}

	public function test_nothing_is_queued_until_turned_on(): void {
		unset( $this->options[ Settings::OPTION ] );

		$this->assertSame( array(), $this->queue()->items() );
		$this->assertArrayNotHasKey( Queue::OPTION, $this->options );
	}

	public function test_only_unrehearsed_updates_the_copy_holds_are_queued(): void {
		$this->assertSame( array( 'plugin:shop/shop.php' ), array_column( $this->queue()->items(), 'key' ) );

		$this->done['plugin:shop/shop.php'] = array( 'id' => 1 );
		$this->assertSame( array(), $this->queue()->items() );
	}

	public function test_a_cancelled_or_started_version_stays_out_until_a_newer_one(): void {
		$this->assertSame( array( 'plugin:shop/shop.php' ), $this->queue()->cancel() );
		$this->assertSame( array(), $this->queue()->items() );

		// WordPress empties the update list after any update; the cancel must hold.
		$pending       = $this->pending;
		$this->pending = array();
		$this->queue()->items();
		$this->pending = $pending;
		$this->assertSame( array(), $this->queue()->items() );

		$this->pending = array( $this->plugin( 'shop/shop.php', '2.1' ) );
		$this->assertSame( array( 'plugin:shop/shop.php' ), $this->queue()->start() );
		$this->assertSame( array(), $this->queue()->start(), 'A second tab gets nothing.' );
	}

	public function test_marks_show_the_verdict_or_the_queued_rehearsal_with_a_cancel_link(): void {
		$screen = new UpdatesScreen( $this->updates(), $this->rehearsals(), $this->queue() );

		$marks = $screen->marks();
		$this->assertStringContainsString( 'Queued', $marks[0]['text'] );
		$this->assertStringContainsString( 'update_rehearsal_cancel_queue', $marks[0]['cancelUrl'] );
		$this->assertStringContainsString( 'Not rehearsed', $marks[1]['text'] );

		$this->done['plugin:shop/shop.php'] = array(
			'id'      => 3,
			'verdict' => 'red',
			'time'    => 1,
		);
		$marks                              = $screen->marks();
		$this->assertSame( 'red', $marks[0]['verdict'] );
		$this->assertSame( '', $marks[0]['cancelUrl'] );
	}
}
