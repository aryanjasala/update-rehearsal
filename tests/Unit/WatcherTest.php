<?php
/**
 * Tests for the watcher of pending updates.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Rehearsals;
use AryanX\Axle\UpdateRehearsal\Updates;
use AryanX\Axle\UpdateRehearsal\Watcher;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * First seen times, the waiting list and the warning.
 */
final class WatcherTest extends PluginTestCase {

	private function item( string $key, string $to ): array {
		return array(
			'key'  => $key,
			'name' => 'Plugin ' . $key,
			'from' => '1.0',
			'to'   => $to,
		);
	}

	private function watcher( array $pending, array $latest = array() ): Watcher {
		$updates = $this->createMock( Updates::class );
		$updates->method( 'pending' )->willReturn( $pending );
		$rehearsals = $this->createMock( Rehearsals::class );
		$rehearsals->method( 'latest' )->willReturnCallback(
			static function ( string $key, string $to ) use ( $latest ) {
				return isset( $latest[ $key ] ) && $latest[ $key ] === $to ? array( 'id' => 1 ) : null;
			}
		);

		return new Watcher( $updates, $rehearsals );
	}

	public function test_an_update_is_recorded_once_and_the_action_fires_for_a_new_version(): void {
		Actions\expectDone( 'update_rehearsal_update_seen' )->twice();

		$watcher = $this->watcher( array( $this->item( 'plugin:a/a.php', '1.1' ) ) );
		$first   = $watcher->record( array( $this->item( 'plugin:a/a.php', '1.1' ) ) );
		$again   = $watcher->record( array( $this->item( 'plugin:a/a.php', '1.1' ) ) );
		$this->assertSame( $first['plugin:a/a.php']['time'], $again['plugin:a/a.php']['time'] );

		$newer = $watcher->record( array( $this->item( 'plugin:a/a.php', '1.2' ) ) );
		$this->assertSame( '1.2', $newer['plugin:a/a.php']['to'] );
	}

	public function test_an_update_that_is_gone_is_forgotten(): void {
		$watcher = $this->watcher( array() );
		$watcher->record( array( $this->item( 'plugin:a/a.php', '1.1' ) ) );

		$this->assertSame( array(), $watcher->record( array() ) );
	}

	public function test_waiting_leaves_out_a_rehearsed_version_and_lists_the_oldest_first(): void {
		update_option( Watcher::OPTION, array( 'plugin:old/old.php' => array( 'to' => '2.0', 'time' => time() - 5 * DAY_IN_SECONDS ) ) );
		$watcher = $this->watcher(
			array( $this->item( 'plugin:new/new.php', '1.1' ), $this->item( 'plugin:old/old.php', '2.0' ), $this->item( 'plugin:done/done.php', '3.0' ) ),
			array( 'plugin:done/done.php' => '3.0' )
		);

		$this->assertSame( array( 'plugin:old/old.php', 'plugin:new/new.php' ), array_column( $watcher->waiting(), 'key' ) );
	}

	public function test_only_updates_past_the_warning_age_are_stale_and_zero_turns_it_off(): void {
		update_option( Watcher::OPTION, array( 'plugin:old/old.php' => array( 'to' => '2.0', 'time' => time() - 5 * DAY_IN_SECONDS ) ) );
		$watcher = $this->watcher( array( $this->item( 'plugin:new/new.php', '1.1' ), $this->item( 'plugin:old/old.php', '2.0' ) ) );

		$this->assertSame( array( 'plugin:old/old.php' ), array_column( $watcher->stale(), 'key' ) );
		$this->assertSame( 'recommended', $watcher->run_test()['status'] );

		Filters\expectApplied( 'update_rehearsal_warn_after_days' )->once()->andReturn( 0 );
		$this->assertSame( array(), $watcher->stale() );
	}

	public function test_site_health_is_good_when_nothing_waited_long(): void {
		$this->assertSame( 'good', $this->watcher( array( $this->item( 'plugin:new/new.php', '1.1' ) ) )->run_test()['status'] );
	}

	public function test_the_scan_runs_for_a_capable_admin_at_most_every_fifteen_minutes(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		$watcher = $this->watcher( array( $this->item( 'plugin:a/a.php', '1.1' ) ) );
		$watcher->scan();
		$this->assertArrayHasKey( 'plugin:a/a.php', get_option( Watcher::OPTION ) );

		update_option( Watcher::OPTION, array() );
		$watcher->scan();
		$this->assertSame( array(), get_option( Watcher::OPTION ) );
	}

	public function test_a_person_without_the_capability_is_not_scanned(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		$this->watcher( array( $this->item( 'plugin:a/a.php', '1.1' ) ) )->scan();

		$this->assertFalse( get_option( Watcher::OPTION, false ) );
	}
}
