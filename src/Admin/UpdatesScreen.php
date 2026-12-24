<?php
/**
 * A rehearsal mark next to each update on Dashboard > Updates.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Admin;

use AryanX\Axle\UpdateRehearsal\Queue;
use AryanX\Axle\UpdateRehearsal\Rehearsals;
use AryanX\Axle\UpdateRehearsal\Report;
use AryanX\Axle\UpdateRehearsal\Service;
use AryanX\Axle\UpdateRehearsal\Settings;
use AryanX\Axle\UpdateRehearsal\Updates;
use const AryanX\Axle\UpdateRehearsal\PLUGIN_FILE;
use const AryanX\Axle\UpdateRehearsal\VERSION;

defined( 'ABSPATH' ) || exit;

/**
 * Core has no hook inside the tables of update-core.php, so a small script puts
 * the marks next to each name. The same screen offers to cancel a queued rehearsal.
 */
final class UpdatesScreen implements Service {

	private const CANCEL = 'update_rehearsal_cancel_queue';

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
	 * Rehearsal queue.
	 *
	 * @var Queue
	 */
	private Queue $queue;

	/**
	 * Sets up the marks.
	 *
	 * @param Updates    $updates    Pending updates.
	 * @param Rehearsals $rehearsals Stored reports.
	 * @param Queue      $queue      Rehearsal queue.
	 */
	public function __construct( Updates $updates, Rehearsals $rehearsals, Queue $queue ) {
		$this->updates    = $updates;
		$this->rehearsals = $rehearsals;
		$this->queue      = $queue;
	}

	/**
	 * Hooks in.
	 */
	public function register(): void {
		add_action( 'load-update-core.php', array( $this, 'hook_screen' ) );
		add_action( 'admin_post_' . self::CANCEL, array( $this, 'cancel' ) );
	}

	/**
	 * Adds the script on the Updates screen for people who may rehearse.
	 */
	public function hook_screen(): void {
		if ( is_main_site() && current_user_can( Settings::capability() ) ) {
			add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
		}
	}

	/**
	 * The script, its data and the layout of the marks.
	 */
	public function assets(): void {
		wp_enqueue_script( 'update-rehearsal-updates', plugin_dir_url( PLUGIN_FILE ) . 'assets/js/updates-screen.js', array(), VERSION, true );
		wp_add_inline_script( 'update-rehearsal-updates', 'window.updateRehearsalMarks = ' . wp_json_encode( $this->marks() ) . ';', 'before' );
		wp_register_style( 'update-rehearsal-updates', false, array( 'dashicons' ), VERSION );
		wp_enqueue_style( 'update-rehearsal-updates' );
		wp_add_inline_style( 'update-rehearsal-updates', '.urh-mark{display:block;font-weight:400}.urh-mark .dashicons{width:16px;height:16px;font-size:16px;margin-right:4px;vertical-align:text-bottom}.urh-mark-green .dashicons{color:#00a32a}.urh-mark-amber .dashicons{color:#dba617}.urh-mark-red .dashicons{color:#d63638}' );
	}

	/**
	 * One mark per pending update.
	 *
	 * @return array<int, array{type: string, id: string, to: string, verdict: string, text: string, url: string, cancelUrl: string, cancelText: string, sample: bool}>
	 */
	public function marks(): array {
		$queued = array_column( $this->queue->items(), 'key' );
		$marks  = array();
		foreach ( $this->updates->pending() as $item ) {
			$latest = $this->rehearsals->latest( $item['key'], $item['to'] );
			$mark   = array(
				'type'       => (string) $item['type'],
				'id'         => (string) $item['id'],
				'to'         => (string) $item['to'],
				'verdict'    => '',
				'text'       => __( 'Not rehearsed. Rehearse it first.', 'update-rehearsal' ),
				'url'        => Page::url( array( 'rehearse' => $item['key'] ) ),
				'cancelUrl'  => '',
				'cancelText' => '',
				'sample'     => false,
			);
			if ( $latest ) {
				$mark['sample']  = ! empty( $latest['sample'] );
				$mark['verdict'] = (string) $latest['verdict'];
				$mark['url']     = Page::url( array( 'rehearsal' => $latest['id'] ) );
				$mark['text']    = sprintf(
					/* translators: 1: time span such as "2 hours", 2: green, amber or red. */
					__( 'Rehearsed %1$s ago: %2$s.', 'update-rehearsal' ),
					human_time_diff( (int) $latest['time'] ),
					Report::marked( Report::verdict_label( $latest['verdict'] ), ! empty( $latest['sample'] ) )
				);
			} elseif ( in_array( $item['key'], $queued, true ) ) {
				$mark['text']       = __( 'Queued: it starts when Update Rehearsal is next opened.', 'update-rehearsal' );
				$mark['url']        = Page::url();
				$mark['cancelUrl']  = html_entity_decode( wp_nonce_url( add_query_arg( 'key', rawurlencode( $item['key'] ), admin_url( 'admin-post.php?action=' . self::CANCEL ) ), self::CANCEL ) );
				$mark['cancelText'] = __( 'Cancel', 'update-rehearsal' );
			}
			$marks[] = $mark;
		}

		/**
		 * Filters the marks shown on Dashboard > Updates.
		 *
		 * @param array[] $marks Each with type, id, to, verdict, text, url, cancelUrl, cancelText and sample.
		 */
		return array_values( (array) apply_filters( 'update_rehearsal_update_marks', $marks ) );
	}

	/**
	 * Cancels one queued rehearsal from the Updates screen.
	 */
	public function cancel(): void {
		check_admin_referer( self::CANCEL );
		if ( ! is_main_site() || ! current_user_can( Settings::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to rehearse updates.', 'update-rehearsal' ), '', array( 'response' => 403 ) );
		}
		$key = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		if ( '' !== $key ) {
			$this->queue->cancel( array( $key ) );
		}
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'update-core.php' ) );
		exit;
	}
}
