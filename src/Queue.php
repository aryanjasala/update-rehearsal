<?php
/**
 * Updates waiting to be rehearsed when someone next opens Update Rehearsal.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal;

defined( 'ABSPATH' ) || exit;

/**
 * A rehearsal needs a browser, so a queued one only starts on the Update
 * Rehearsal screen. The queue is off until someone turns it on. Each update
 * version is queued once: after it was started or cancelled it stays out until
 * a newer version appears.
 */
final class Queue {

	public const OPTION = 'update_rehearsal_queue';

	/**
	 * Pending updates.
	 *
	 * @var Updates
	 */
	private Updates $updates;

	/**
	 * Stored reports.
	 *
	 * @var Rehearsals
	 */
	private Rehearsals $rehearsals;

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Sets up the queue.
	 *
	 * @param Updates    $updates    Pending updates.
	 * @param Rehearsals $rehearsals Stored reports.
	 * @param Settings   $settings   Saved settings.
	 */
	public function __construct( Updates $updates, Rehearsals $rehearsals, Settings $settings ) {
		$this->updates    = $updates;
		$this->rehearsals = $rehearsals;
		$this->settings   = $settings;
	}

	/**
	 * Seconds the Update Rehearsal screen waits before it starts a queued rehearsal.
	 *
	 * @return int
	 */
	public static function delay_seconds(): int {
		/**
		 * Filters how long the Update Rehearsal screen counts down before a queued
		 * rehearsal starts, which is the time to cancel it there.
		 *
		 * @param int $seconds Default 10, between 5 and 120.
		 */
		return max( 5, min( 120, (int) apply_filters( 'update_rehearsal_queue_delay_seconds', 10 ) ) );
	}

	/**
	 * The updates waiting in the queue, noting any that are new.
	 *
	 * @return array<int, array{key: string, name: string, to: string}>
	 */
	public function items(): array {
		if ( ! $this->settings->queue_updates() ) {
			return array();
		}

		$stored  = $this->stored();
		$changed = false;
		$items   = array();
		foreach ( $this->updates->pending() as $update ) {
			$key = (string) $update['key'];
			$to  = (string) $update['to'];
			if ( ! $this->in_copy( $update ) || $this->rehearsals->latest( $key, $to ) ) {
				continue;
			}
			$known = isset( $stored[ $key ]['to'] ) && (string) $stored[ $key ]['to'] === $to;
			if ( $known && 'done' === ( $stored[ $key ]['state'] ?? '' ) ) {
				continue;
			}
			if ( ! $known ) {
				$stored[ $key ] = array(
					'to'    => $to,
					'state' => 'queued',
				);
				$changed        = true;

				/**
				 * Fires when an update is put in the rehearsal queue.
				 *
				 * @param array $update The pending update: key, type, name, from and to.
				 */
				do_action( 'update_rehearsal_queued', $update );
			}
			$items[] = array(
				'key'  => $key,
				'name' => (string) $update['name'],
				'to'   => $to,
			);
		}
		if ( $changed ) {
			update_option( self::OPTION, $stored, false );
		}

		/**
		 * Filters the updates the queued rehearsal will try. Items can be left out,
		 * not added.
		 *
		 * @param array[] $items Each with key, name and to.
		 */
		$filtered = (array) apply_filters( 'update_rehearsal_queue_items', $items );
		$keys     = array_column( $filtered, 'key' );

		return array_values(
			array_filter(
				$items,
				static function ( array $item ) use ( $keys ): bool {
					return in_array( $item['key'], $keys, true );
				}
			)
		);
	}

	/**
	 * Takes updates out of the queue because a person cancelled them.
	 *
	 * @param string[] $keys Update keys. Empty means all.
	 * @return string[] Keys taken out.
	 */
	public function cancel( array $keys = array() ): array {
		$removed = $this->remove( $keys );
		if ( $removed ) {
			/**
			 * Fires after queued rehearsals were cancelled.
			 *
			 * @param string[] $removed Update keys.
			 */
			do_action( 'update_rehearsal_queue_cancelled', $removed );
		}

		return $removed;
	}

	/**
	 * Hands the queue to the screen that is about to rehearse it, so it starts once.
	 *
	 * @param string[] $keys Update keys. Empty means all.
	 * @return string[] Keys this call took; another tab gets none of them.
	 */
	public function start( array $keys = array() ): array {
		$removed = $this->remove( $keys );
		if ( $removed ) {
			/**
			 * Fires when a queued rehearsal starts.
			 *
			 * @param string[] $removed Update keys.
			 */
			do_action( 'update_rehearsal_queue_started', $removed );
		}

		return $removed;
	}

	/**
	 * Marks queued entries as done.
	 *
	 * @param string[] $keys Update keys. Empty means all.
	 * @return string[]
	 */
	private function remove( array $keys ): array {
		$queued = array_column( $this->items(), 'key' );
		$take   = $keys ? array_values( array_intersect( $queued, array_map( 'strval', $keys ) ) ) : $queued;
		if ( ! $take ) {
			return array();
		}
		$stored = $this->stored();
		foreach ( $take as $key ) {
			$stored[ $key ]['state'] = 'done';
		}
		update_option( self::OPTION, $stored, false );

		return $take;
	}

	/**
	 * The stored entries.
	 *
	 * @return array<string, array>
	 */
	private function stored(): array {
		$stored = get_option( self::OPTION, array() );

		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Whether the copy holds the thing being updated, so a rehearsal can tell anything about it.
	 *
	 * @param array $update Pending update.
	 * @return bool
	 */
	private function in_copy( array $update ): bool {
		if ( 'theme' === $update['type'] ) {
			return in_array( $update['id'], array( get_stylesheet(), get_template() ), true );
		}
		if ( 'plugin' !== $update['type'] || $this->settings->include_inactive_plugins() ) {
			return true;
		}
		$active = (array) get_option( 'active_plugins', array() );
		if ( is_multisite() ) {
			$active = array_merge( $active, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
		}

		return in_array( $update['id'], $active, true );
	}
}
