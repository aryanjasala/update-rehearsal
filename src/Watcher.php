<?php
/**
 * Notices updates when they first appear and warns while they wait for a rehearsal.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal;

use AryanX\Axle\UpdateRehearsal\Admin\Page;

defined( 'ABSPATH' ) || exit;

/**
 * A rehearsal needs a browser, so nothing can run by itself. What can be done
 * without one is to remember when each update first showed up, and to say so
 * where the person looks: the Update Rehearsal screen, Site Health and WP-CLI.
 * Results are kept per update version, so a rehearsal done by one admin counts
 * for the whole team.
 */
final class Watcher implements Service {

	public const OPTION = 'update_rehearsal_seen';

	public const SCAN_TRANSIENT = 'update_rehearsal_scan';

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
	 * Sets up the watcher.
	 *
	 * @param Updates    $updates    Pending updates.
	 * @param Rehearsals $rehearsals Stored reports.
	 */
	public function __construct( Updates $updates, Rehearsals $rehearsals ) {
		$this->updates    = $updates;
		$this->rehearsals = $rehearsals;
	}

	/**
	 * Hooks in.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'scan' ) );
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
	}

	/**
	 * Whether the current person may see and rehearse updates here.
	 *
	 * @return bool
	 */
	private function allowed(): bool {
		return is_main_site() && current_user_can( Settings::capability() );
	}

	/**
	 * Days after which an update that nobody rehearsed is worth a warning.
	 *
	 * @return int Zero turns the warnings off.
	 */
	public static function warn_after_days(): int {
		/**
		 * Filters how many days an update can wait for a rehearsal before Site Health
		 * and the Update Rehearsal screen warn about it.
		 *
		 * @param int $days Default 3. Zero turns the warnings off.
		 */
		return max( 0, min( 365, (int) apply_filters( 'update_rehearsal_warn_after_days', 3 ) ) );
	}

	/**
	 * Notes the updates that appeared since the last look.
	 *
	 * Runs when a capable admin opens any admin screen, at most every 15 minutes.
	 */
	public function scan(): void {
		if ( ! $this->allowed() || false !== get_transient( self::SCAN_TRANSIENT ) ) {
			return;
		}
		set_transient( self::SCAN_TRANSIENT, 1, 15 * MINUTE_IN_SECONDS );
		$this->record( $this->updates->pending() );
	}

	/**
	 * Stores when each pending update was first seen, and forgets the ones that are gone.
	 *
	 * @param array $pending Pending updates, see Updates::pending().
	 * @return array<string, array{to: string, time: int}> What is stored.
	 */
	public function record( array $pending ): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$seen   = array();
		foreach ( $pending as $item ) {
			$key = (string) $item['key'];
			$to  = (string) $item['to'];
			if ( isset( $stored[ $key ]['to'], $stored[ $key ]['time'] ) && (string) $stored[ $key ]['to'] === $to ) {
				$seen[ $key ] = array(
					'to'   => $to,
					'time' => (int) $stored[ $key ]['time'],
				);
				continue;
			}
			$seen[ $key ] = array(
				'to'   => $to,
				'time' => time(),
			);

			/**
			 * Fires the first time an update of this version is seen on the site.
			 *
			 * @param array $item The pending update: key, type, name, from and to.
			 */
			do_action( 'update_rehearsal_update_seen', $item );
		}
		if ( $seen !== $stored ) {
			update_option( self::OPTION, $seen, false );
		}

		return $seen;
	}

	/**
	 * Pending updates that have no rehearsal for the version on offer, oldest first.
	 *
	 * @return array<int, array{key: string, name: string, from: string, to: string, since: int}>
	 */
	public function waiting(): array {
		$pending = $this->updates->pending();
		$seen    = $this->record( $pending );
		$waiting = array();
		foreach ( $pending as $item ) {
			if ( $this->rehearsals->latest( $item['key'], $item['to'] ) ) {
				continue;
			}
			$waiting[] = array(
				'key'   => (string) $item['key'],
				'name'  => (string) $item['name'],
				'from'  => (string) $item['from'],
				'to'    => (string) $item['to'],
				'since' => (int) ( $seen[ $item['key'] ]['time'] ?? time() ),
			);
		}
		usort(
			$waiting,
			static function ( array $a, array $b ): int {
				return $a['since'] <=> $b['since'];
			}
		);

		return $waiting;
	}

	/**
	 * The waiting updates that have waited past the warning age.
	 *
	 * @return array
	 */
	public function stale(): array {
		$days = self::warn_after_days();
		if ( 0 === $days ) {
			return array();
		}
		$limit = time() - $days * DAY_IN_SECONDS;

		return array_values(
			array_filter(
				$this->waiting(),
				static function ( array $item ) use ( $limit ): bool {
					return $item['since'] <= $limit;
				}
			)
		);
	}

	/**
	 * A dismissible notice on the Update Rehearsal screen.
	 */
	public function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'tools_page_' . Page::SLUG !== $screen->id || ! $this->allowed() ) {
			return;
		}
		$waiting = $this->waiting();
		if ( ! $waiting ) {
			return;
		}
		$names = array();
		foreach ( array_slice( $waiting, 0, 5 ) as $item ) {
			/* translators: 1: plugin, theme or WordPress name, 2: version on offer. */
			$names[] = sprintf( __( '%1$s %2$s', 'update-rehearsal' ), $item['name'], $item['to'] );
		}
		$more = count( $waiting ) - count( $names );
		printf(
			'<div class="notice notice-info is-dismissible urh-waiting"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: 1: number of updates, 2: names with versions, 3: " and 2 more" or empty. */
					_n( '%1$d update has not been rehearsed yet: %2$s%3$s.', '%1$d updates have not been rehearsed yet: %2$s%3$s.', count( $waiting ), 'update-rehearsal' ),
					count( $waiting ),
					implode( ', ', $names ),
					$more > 0 ? sprintf( /* translators: %d: number of updates. */ __( ' and %d more', 'update-rehearsal' ), $more ) : ''
				)
			)
		);
	}

	/**
	 * Adds the Site Health test.
	 *
	 * @param array $tests Tests.
	 * @return array
	 */
	public function add_test( array $tests ): array {
		if ( ! is_main_site() ) {
			return $tests;
		}
		$tests['direct']['update_rehearsal_waiting'] = array(
			'label' => __( 'Updates waiting for a rehearsal', 'update-rehearsal' ),
			'test'  => array( $this, 'run_test' ),
		);

		return $tests;
	}

	/**
	 * Runs the Site Health test.
	 *
	 * @return array
	 */
	public function run_test(): array {
		$stale = $this->stale();
		$base  = array(
			'badge'       => array(
				'label' => __( 'Updates', 'update-rehearsal' ),
				'color' => 'blue',
			),
			'test'        => 'update_rehearsal_waiting',
			'actions'     => sprintf( '<p><a href="%s">%s</a></p>', esc_url( Page::url() ), esc_html__( 'Open Update Rehearsal', 'update-rehearsal' ) ),
			'description' => '',
		);
		if ( ! $stale ) {
			return array(
				'status'      => 'good',
				'label'       => __( 'No update has been waiting for a rehearsal for long', 'update-rehearsal' ),
				'description' => '<p>' . esc_html__( 'Every update on offer was rehearsed, or appeared only recently.', 'update-rehearsal' ) . '</p>',
			) + $base;
		}
		$names = array();
		foreach ( array_slice( $stale, 0, 5 ) as $item ) {
			$names[] = $item['name'] . ' ' . $item['to'];
		}

		return array(
			'status'      => 'recommended',
			'label'       => sprintf(
				/* translators: %d: number of updates. */
				_n( '%d update has waited for a rehearsal', '%d updates have waited for a rehearsal', count( $stale ), 'update-rehearsal' ),
				count( $stale )
			),
			'description' => '<p>' . esc_html(
				sprintf(
					/* translators: 1: number of days, 2: names with versions. */
					__( 'These updates appeared more than %1$d days ago and nobody rehearsed them on a copy of the site: %2$s.', 'update-rehearsal' ),
					self::warn_after_days(),
					implode( ', ', $names )
				)
			) . '</p>',
		) + $base;
	}
}
