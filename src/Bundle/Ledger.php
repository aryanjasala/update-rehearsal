<?php
/**
 * The bundles this site built for the browser, kept so a report can be matched to one.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Bundle;

defined( 'ABSPATH' ) || exit;

/**
 * A short list of bundle ids with who asked for them and what they held.
 *
 * The rehearsal runs in the browser, so the server cannot see it. What it can
 * check is that a report names a bundle it built for that person, with the
 * same updates and PHP version. A report that does not match is still stored,
 * but it is not shown as a verdict next to the update.
 */
final class Ledger {

	public const OPTION = 'update_rehearsal_bundle_ledger';

	/**
	 * Most bundles remembered.
	 */
	private const MAX = 50;

	/**
	 * Notes a bundle that was built for a person.
	 *
	 * @param string $id    Bundle ID.
	 * @param int    $user  Who asked for it.
	 * @param array  $items Updates in it, each with key and to.
	 * @param string $php   PHP version tried, or ''.
	 */
	public static function note( string $id, int $user, array $items, string $php ): void {
		$ledger = self::entries();
		$keys   = array();
		foreach ( $items as $item ) {
			$keys[ (string) ( $item['key'] ?? '' ) ] = (string) ( $item['to'] ?? '' );
		}
		$ledger[ $id ] = array(
			'user'  => $user,
			'time'  => time(),
			'items' => $keys,
			'php'   => $php,
		);

		update_option( self::OPTION, array_slice( $ledger, -self::MAX, null, true ), false );
	}

	/**
	 * Notes that a bundle holds only part of the content.
	 *
	 * @param string $id     Bundle ID.
	 * @param array  $counts What the sample holds, out of how much.
	 */
	public static function sample( string $id, array $counts ): void {
		$ledger = self::entries();
		if ( isset( $ledger[ $id ] ) ) {
			$ledger[ $id ]['sample'] = $counts;
			update_option( self::OPTION, $ledger, false );
		}
	}

	/**
	 * What the sample in a person's bundle holds.
	 *
	 * @param string $id      Bundle ID.
	 * @param int    $user_id Who asks.
	 * @return array|null Null when the bundle was not a sample, or is not theirs.
	 */
	public static function sample_of( string $id, int $user_id ): ?array {
		$entry = self::entries()[ $id ] ?? null;

		return is_array( $entry ) && (int) $entry['user'] === $user_id && ! empty( $entry['sample'] ) ? (array) $entry['sample'] : null;
	}

	/**
	 * Whether a report matches a bundle this site built for that person.
	 *
	 * @param array $report  Cleaned report.
	 * @param int   $user_id Who sends it.
	 * @return bool
	 */
	public static function proves( array $report, int $user_id ): bool {
		/**
		 * Filters whether a report must name a bundle the server built for the same
		 * person. With false, every report counts, as before version 1.2.
		 *
		 * @param bool $required Default true.
		 * @param array $report  The cleaned report.
		 */
		if ( ! apply_filters( 'update_rehearsal_require_bundle_proof', true, $report ) ) {
			return true;
		}
		$id    = (string) ( $report['bundle']['id'] ?? '' );
		$entry = self::entries()[ $id ] ?? null;
		if ( ! is_array( $entry ) || (int) $entry['user'] !== $user_id || time() - (int) $entry['time'] > self::lifetime() ) {
			return false;
		}
		foreach ( (array) ( $report['items'] ?? array() ) as $item ) {
			$key = (string) ( $item['key'] ?? '' );
			if ( 0 === strpos( $key, 'upload:' ) ) {
				continue;
			}
			if ( ! isset( $entry['items'][ $key ] ) || (string) ( $item['to'] ?? '' ) !== (string) $entry['items'][ $key ] ) {
				return false;
			}
		}
		$php = (string) ( $report['php']['to'] ?? '' );

		return '' === $php || (string) $entry['php'] === $php || (string) ( $report['php']['from'] ?? '' ) === $php;
	}

	/**
	 * How long a bundle can still vouch for a report.
	 *
	 * @return int Seconds.
	 */
	public static function lifetime(): int {
		/**
		 * Filters how long after a bundle was built a report for it is accepted.
		 *
		 * @param int $seconds Default one day. Between one hour and one week.
		 */
		return max( HOUR_IN_SECONDS, min( WEEK_IN_SECONDS, (int) apply_filters( 'update_rehearsal_bundle_proof_lifetime', DAY_IN_SECONDS ) ) );
	}

	/**
	 * The stored list.
	 *
	 * @return array<string, array>
	 */
	private static function entries(): array {
		$ledger = get_option( self::OPTION, array() );

		return is_array( $ledger ) ? $ledger : array();
	}
}
