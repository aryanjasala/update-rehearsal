<?php
/**
 * A shop in a SQLite database, big enough that a sample has to choose.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Bundle\Database;
use AryanX\Axle\UpdateRehearsal\Bundle\Sample;
use AryanX\Axle\UpdateRehearsal\Settings;
use AryanX\Axle\UpdateRehearsal\TestUrls;
use AryanX\Axle\UpdateRehearsal\Tests\Doubles\SqliteWpdb;
use Brain\Monkey\Functions;
use Mockery;

require_once dirname( __DIR__ ) . '/Doubles/SqliteWpdb.php';

defined( 'ARRAY_N' ) || define( 'ARRAY_N', 'ARRAY_N' );

/**
 * Builds the tables the sample reads.
 */
abstract class SampleFixture extends PluginTestCase {

	/**
	 * The database.
	 *
	 * @var SqliteWpdb
	 */
	protected $wpdb;

	protected function setUp(): void {
		parent::setUp();

		global $wpdb, $shortcode_tags;
		$wpdb           = new SqliteWpdb();
		$this->wpdb     = $wpdb;
		$shortcode_tags = array(
			'gallery'    => '__return_empty_string',
			'rare_code'  => '__return_empty_string',
			'other_code' => '__return_empty_string',
		);
		Functions\when( 'url_to_postid' )->alias(
			static function ( $url ) {
				return preg_match( '#/post-(\d+)/?$#', (string) $url, $match ) ? (int) $match[1] : 0;
			}
		);

		$wpdb->table( 'wp_posts', array( 'ID', 'post_type', 'post_status', 'post_parent', 'post_date', 'post_content', 'comment_count' ), array( 'ID' ) );
		$wpdb->table( 'wp_postmeta', array( 'meta_id', 'post_id', 'meta_key', 'meta_value' ), array( 'meta_id' ) );
		$wpdb->table( 'wp_comments', array( 'comment_ID', 'comment_post_ID', 'comment_author_email', 'comment_content' ), array( 'comment_ID' ) );
		$wpdb->table( 'wp_commentmeta', array( 'meta_id', 'comment_id', 'meta_key', 'meta_value' ), array( 'meta_id' ) );
		$wpdb->table( 'wp_term_relationships', array( 'object_id', 'term_taxonomy_id' ), array( 'object_id', 'term_taxonomy_id' ) );
		$wpdb->table( 'wp_options', array( 'option_id', 'option_name', 'option_value' ), array( 'option_id' ) );
	}

	/**
	 * Adds posts of one type, with IDs from $from on, oldest first.
	 */
	protected function posts( int $from, int $count, string $type = 'post', string $status = 'publish' ): void {
		for ( $id = $from; $id < $from + $count; $id++ ) {
			$this->post( $id, $type, array( 'post_status' => $status ) );
		}
	}

	protected function post( int $id, string $type = 'post', array $fields = array() ): void {
		$this->wpdb->insert_row(
			'wp_posts',
			$fields + array(
				'ID'            => $id,
				'post_type'     => $type,
				'post_status'   => 'publish',
				'post_parent'   => 0,
				'post_date'     => gmdate( 'Y-m-d H:i:s', 1700000000 + $id ),
				'post_content'  => 'Plain text.',
				'comment_count' => 0,
			)
		);
	}

	protected function meta( int $post, string $key, string $value ): void {
		static $id = 0;
		$this->wpdb->insert_row(
			'wp_postmeta',
			array(
				'meta_id'    => ++$id,
				'post_id'    => $post,
				'meta_key'   => $key,
				'meta_value' => $value,
			)
		);
	}

	protected function sample( array $paths = array( '/' ) ): Sample {
		$urls = Mockery::mock( TestUrls::class );
		$urls->shouldReceive( 'all' )->andReturn( array_map( static fn( $path ) => TestUrls::entry( $path, $path ), $paths ) );

		return new Sample( $urls );
	}

	protected function database(): Database {
		return new Database( new Settings() );
	}

	/**
	 * Runs the choice to its end.
	 *
	 * @return array{0: array, 1: array} The job state and the ID lists.
	 */
	protected function choose( ?Sample $sample = null, int $code_packed = 0 ): array {
		$sample = $sample ? $sample : $this->sample();
		$dir    = $this->tmp . '/job-' . bin2hex( random_bytes( 3 ) ) . '/';
		mkdir( $dir );
		$state = array();
		$steps = 0;
		while ( ! $sample->step( $state, $this->database()->plan(), $dir, microtime( true ) + 5, $code_packed ) ) {
			$this->assertLessThan( 1000, ++$steps );
		}

		return array( $state, Sample::read( $dir ) );
	}
}
