<?php
/**
 * Site Health check.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Health;

use AryanX\Axle\UpdateRehearsal\Admin\Page;
use AryanX\Axle\UpdateRehearsal\Bundle\Estimate;
use AryanX\Axle\UpdateRehearsal\Checks;
use AryanX\Axle\UpdateRehearsal\Limits;
use AryanX\Axle\UpdateRehearsal\Service;

defined( 'ABSPATH' ) || exit;

/**
 * Adds an Update Rehearsal test to Tools > Site Health: can this server build
 * a bundle, and is the site small enough to rehearse.
 */
final class SiteHealth implements Service {

	/**
	 * Size estimate.
	 *
	 * @var Estimate
	 */
	private Estimate $estimate;

	/**
	 * Sets up the check.
	 *
	 * @param Estimate $estimate Size estimate.
	 */
	public function __construct( Estimate $estimate ) {
		$this->estimate = $estimate;
	}

	/**
	 * Registers the test.
	 */
	public function register(): void {
		add_filter( 'site_status_tests', array( $this, 'add_test' ) );
	}

	/**
	 * Adds the test to the direct tests, on the main site.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public function add_test( $tests ): array {
		$tests = (array) $tests;
		if ( is_main_site() ) {
			$tests['direct']['update_rehearsal'] = array(
				'label' => __( 'Update Rehearsal', 'update-rehearsal' ),
				'test'  => array( $this, 'run' ),
			);
			if ( Checks::has_checkout() ) {
				$tests['direct']['update_rehearsal_checkout'] = array(
					'label' => __( 'Update Rehearsal checkout', 'update-rehearsal' ),
					'test'  => array( $this, 'run_checkout' ),
				);
			}
		}

		return $tests;
	}

	/**
	 * Runs the test.
	 *
	 * @return array
	 */
	public function run(): array {
		$action = sprintf( '<p><a href="%s">%s</a></p>', esc_url( admin_url( 'tools.php?page=' . Page::SLUG ) ), esc_html__( 'Open Update Rehearsal', 'update-rehearsal' ) );

		if ( ! class_exists( 'ZipArchive' ) ) {
			return $this->result( 'recommended', __( 'Update rehearsals cannot run on this server', 'update-rehearsal' ), __( 'Update Rehearsal packs the copy of your site with the PHP zip extension (ZipArchive), and this server does not have it. Ask your host to turn it on.', 'update-rehearsal' ), '' );
		}

		$dir = Limits::work_dir();
		wp_mkdir_p( $dir );
		if ( ! wp_is_writable( $dir ) ) {
			/* translators: %s: folder path. */
			return $this->result( 'recommended', __( 'Update rehearsals cannot build a copy of the site', 'update-rehearsal' ), sprintf( __( 'The work folder %s is not writable. Point the update_rehearsal_work_dir filter at a folder PHP can write to.', 'update-rehearsal' ), $dir ), '' );
		}

		// Under the web root, an Apache rule is all that keeps the copy of the database from being fetched. Other servers ignore it.
		global $is_apache, $is_IIS;
		if ( Limits::work_dir_on_the_web( $dir ) && ! $is_apache && ! $is_IIS ) {
			return $this->result(
				'recommended',
				__( 'The folder where copies are built may be reachable from the web', 'update-rehearsal' ),
				/* translators: %s: folder path. */
				sprintf( __( 'Update Rehearsal builds a copy of your database and code in %s, and this server does not read the .htaccess file that keeps it private. Block that folder in your server settings, or point the update_rehearsal_work_dir filter at a folder outside the web root. Each copy is in a folder with a random name and is removed within the hour.', 'update-rehearsal' ), $dir ),
				''
			);
		}

		// Only a stored measurement: Site Health never waits for every plugin file to be read.
		$estimate = $this->estimate->get( false );
		if ( $estimate['pending'] ) {
			return $this->result( 'good', __( 'Updates can be rehearsed on a copy of this site', 'update-rehearsal' ), __( 'The size of the copy is measured the first time you open Update Rehearsal.', 'update-rehearsal' ), $action );
		}

		// Over the size limit is a limit of this plugin, not a problem with the site, so it is a note under the passed tests.
		if ( $estimate['over_limit'] ) {
			return $this->result( 'good', __( 'Update Rehearsal is set up, but this site is over its size limit', 'update-rehearsal' ), $estimate['message'], $action );
		}

		/* translators: 1: estimated size, 2: limit. */
		return $this->result( 'good', __( 'Updates can be rehearsed on a copy of this site', 'update-rehearsal' ), sprintf( __( 'A copy of this site is about %1$s once zipped, under the %2$s limit.', 'update-rehearsal' ), size_format( $estimate['total_bytes'], 1 ), size_format( $estimate['max_bytes'], 1 ) ), $action );
	}

	/**
	 * Whether a checkout rehearsal would have something to order.
	 *
	 * @return array
	 */
	public function run_checkout(): array {
		$products = function_exists( 'wc_get_products' ) ? wc_get_products(
			array(
				'status'       => 'publish',
				'type'         => 'simple',
				'stock_status' => 'instock',
				'limit'        => 1,
				'return'       => 'ids',
			)
		) : array();
		if ( $products ) {
			return $this->result( 'good', __( 'A checkout can be rehearsed on a copy of this site', 'update-rehearsal' ), __( 'The shop has an in-stock product the copy can order.', 'update-rehearsal' ), '' );
		}

		$result         = $this->result( 'recommended', __( 'A checkout rehearsal would have nothing to order', 'update-rehearsal' ), __( 'The shop has no published, in-stock simple product. Update Rehearsal orders one in the copy to check the checkout, so without one it skips that check.', 'update-rehearsal' ), '' );
		$result['test'] = 'update_rehearsal_checkout';

		return $result;
	}

	/**
	 * A Site Health result.
	 *
	 * @param string $status      good, recommended or critical.
	 * @param string $label       Heading.
	 * @param string $description Text.
	 * @param string $actions     HTML links.
	 * @return array
	 */
	private function result( string $status, string $label, string $description, string $actions ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Updates', 'update-rehearsal' ),
				'color' => 'good' === $status ? 'blue' : 'orange',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => $actions,
			'test'        => 'update_rehearsal',
		);
	}
}
