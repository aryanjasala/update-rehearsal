<?php
/**
 * Which posts, comments and orders go into a sample copy.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Bundle;

use AryanX\Axle\UpdateRehearsal\Limits;
use AryanX\Axle\UpdateRehearsal\Rehearsals;
use AryanX\Axle\UpdateRehearsal\TestUrls;

defined( 'ABSPATH' ) || exit;

/**
 * A site too big to copy whole can be rehearsed with part of its content.
 *
 * The part is chosen once, as lists of IDs, and the export reads only rows
 * with those IDs. A query that fails stops the rehearsal: a sample that is
 * quietly smaller than it says would test less than the report claims.
 */
class Sample {

	/**
	 * File in the bundle folder with the chosen IDs. Never sent to the browser.
	 */
	public const FILE = 'sample.json';

	/**
	 * The smallest number per post type and status before a sample is given up.
	 */
	public const MIN_SIZE = 10;

	/**
	 * IDs per query.
	 */
	public const BATCH = 200;

	private const LISTS = array( 'posts', 'comments', 'orders', 'items' );

	private const FULL_TYPES = array( 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'nav_menu_item', 'wp_block', 'custom_css', 'wp_font_family', 'wp_font_face' );

	/**
	 * A post type with fewer posts than this goes in whole.
	 */
	private const SMALL_TYPE = 200;

	private const ORDER_TYPES = array( 'shop_order', 'shop_order_refund', 'shop_order_placehold', 'shop_subscription' );

	/**
	 * Most block and shortcode names the content scan keeps a post for.
	 */
	private const MAX_NAMES = 2000;

	/**
	 * Pages to check.
	 *
	 * @var TestUrls
	 */
	private TestUrls $urls;

	/**
	 * Sets up the choice.
	 *
	 * @param TestUrls $urls Pages to check.
	 */
	public function __construct( TestUrls $urls ) {
		$this->urls = $urls;
	}

	/**
	 * How many of the newest posts per type and status go in, and of the newest orders.
	 *
	 * @return int
	 */
	public static function size(): int {
		/**
		 * Filters how many of the newest posts of each type and status, and of the
		 * newest orders, a sample starts with. A sample too big for the copy is
		 * halved, down to 10.
		 *
		 * @param int $size Default 50. Between 10 and 500.
		 */
		return max( self::MIN_SIZE, min( 500, (int) apply_filters( 'update_rehearsal_sample_size', 50 ) ) );
	}

	/**
	 * The export plan of a sample: sampled tables are copied by ID, even the big ones.
	 *
	 * A table someone left out, or one a pattern or filter keeps empty, stays empty.
	 *
	 * @param array $plan From Database::plan().
	 * @return array The plan, with 'sample' => column and list on sampled tables.
	 * @throws \RuntimeException When a sampled table cannot be read by its ID column.
	 */
	public static function plan( array $plan ): array {
		global $wpdb;

		$tables = array(
			'posts'              => array( 'ID', 'posts' ),
			'postmeta'           => array( 'post_id', 'posts' ),
			'term_relationships' => array( 'object_id', 'posts' ),
			'comments'           => array( 'comment_ID', 'comments' ),
			'commentmeta'        => array( 'comment_id', 'comments' ),
			'wc_orders'          => array( 'id', 'orders' ),
		);
		foreach ( array( 'wc_orders_meta', 'wc_order_addresses', 'wc_order_operational_data', 'wc_order_stats', 'wc_order_product_lookup', 'wc_order_tax_lookup', 'wc_order_coupon_lookup', 'woocommerce_order_items', 'woocommerce_downloadable_product_permissions' ) as $table ) {
			$tables[ $table ] = array( 'order_id', 'orders' );
		}
		$tables['woocommerce_order_itemmeta']   = array( 'order_item_id', 'items' );
		$tables['wc_product_meta_lookup']       = array( 'product_id', 'posts' );
		$tables['wc_product_attributes_lookup'] = array( 'product_id', 'posts' );

		/**
		 * Filters the tables a sample reads by ID instead of copying whole.
		 *
		 * @param array $tables Table name without the prefix => array( column, list ). The list is posts, comments, orders or items (order items).
		 */
		$tables = (array) apply_filters( 'update_rehearsal_sample_tables', $tables );

		foreach ( $tables as $suffix => $by ) {
			$name = $wpdb->prefix . $suffix;
			if ( ! isset( $plan[ $name ] ) ) {
				continue;
			}
			if ( 'structure' === $plan[ $name ]['mode'] && 'size' !== $plan[ $name ]['reason'] ) {
				continue;
			}
			$column = is_array( $by ) ? (string) ( $by[0] ?? '' ) : '';
			$list   = is_array( $by ) ? (string) ( $by[1] ?? '' ) : '';
			if ( ! in_array( $list, self::LISTS, true ) || ! in_array( $column, array_column( self::rows( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $name ) ), 'Field' ), true ) ) {
				/* translators: %s: table name. */
				throw new \RuntimeException( esc_html( sprintf( __( 'The sample cannot be applied to the table %s, so nothing was rehearsed. Check the update_rehearsal_sample_tables filter.', 'update-rehearsal' ), $name ) ) );
			}
			$plan[ $name ]['mode']   = 'full';
			$plan[ $name ]['reason'] = '';
			$plan[ $name ]['sample'] = array(
				'column' => $column,
				'list'   => $list,
			);
		}

		return $plan;
	}

	/**
	 * A quick guess at what a sample would hold, for the screen. Reads counts only.
	 *
	 * @param array $plan        From Database::plan().
	 * @param int   $code_packed Zipped size of the code.
	 * @param int   $max         Size limit of the copy.
	 * @return array{posts: int, posts_total: int, orders: int, orders_total: int, bytes: int}|null Null when no sample would fit.
	 */
	public static function estimate( array $plan, int $code_packed, int $max ): ?array {
		try {
			$plan   = self::plan( $plan );
			$types  = self::types();
			$orders = self::order_counts( $plan, $types );
			$full   = self::full_types( $types );
			$total  = 0;
			foreach ( $types as $type => $statuses ) {
				$total += in_array( $type, self::ORDER_TYPES, true ) ? 0 : array_sum( $statuses );
			}

			$size = self::size();
			while ( true ) {
				$posts = 0;
				foreach ( $types as $type => $statuses ) {
					if ( in_array( $type, self::ORDER_TYPES, true ) ) {
						continue;
					}
					foreach ( $statuses as $count ) {
						$posts += in_array( $type, $full, true ) ? $count : min( $size, $count );
					}
				}
				$chosen = min( $size, $orders );
				$share  = array(
					'posts'    => $total ? $posts / $total : 0,
					'comments' => $total ? $posts / $total : 0,
					'orders'   => $orders ? $chosen / $orders : 0,
					'items'    => $orders ? $chosen / $orders : 0,
				);
				$data   = 0;
				foreach ( $plan as $table ) {
					if ( 'full' === $table['mode'] ) {
						$data += $table['bytes'] * ( isset( $table['sample'] ) ? $share[ $table['sample']['list'] ] : 1 );
					}
				}
				$bytes = $code_packed + (int) round( $data * Limits::pack_ratios()['database'] );
				if ( $bytes <= $max && $total > 0 ) {
					return array(
						'posts'        => $posts,
						'posts_total'  => $total,
						'orders'       => $chosen,
						'orders_total' => $orders,
						'bytes'        => $bytes,
					);
				}
				if ( $size <= self::MIN_SIZE ) {
					return null;
				}
				$size = max( self::MIN_SIZE, intdiv( $size, 2 ) );
			}
		} catch ( \RuntimeException $e ) {
			return null;
		}
	}

	/**
	 * Runs the next part of the choice. The content scan stops at the deadline
	 * and carries on in the next call.
	 *
	 * @param array  $state       Kept between calls; 'counts' is set when done.
	 * @param array  $plan        From Database::plan().
	 * @param string $dir         Bundle folder the lists are written to.
	 * @param float  $deadline    When to stop scanning.
	 * @param int    $code_packed Zipped size of the code.
	 * @return bool Whether the lists are written.
	 * @throws \RuntimeException When the sample cannot be chosen or is still too big.
	 */
	public function step( array &$state, array $plan, string $dir, float $deadline, int $code_packed ): bool {
		if ( empty( $state['scanned'] ) ) {
			$this->scan( $state, $deadline );
			if ( empty( $state['scanned'] ) || microtime( true ) >= $deadline ) {
				return false;
			}
		}

		$plan = self::plan( $plan );
		$max  = Limits::bundle_max_bytes();
		$size = self::size();
		while ( true ) {
			list( $ids, $counts ) = $this->choose( $plan, $size, (array) ( $state['found'] ?? array() ) );
			$tables               = $this->measure( $plan, $ids );
			$bytes                = $code_packed + array_sum( $tables );
			if ( $bytes <= $max ) {
				break;
			}
			if ( $size <= self::MIN_SIZE ) {
				arsort( $tables );
				$names = array();
				foreach ( array_slice( $tables, 0, 8, true ) as $name => $packed ) {
					$names[] = sprintf( '%s (%s)', $name, size_format( $packed, 1 ) );
				}
				/* translators: 1: estimated size, 2: size limit, 3: tables with their zipped sizes. */
				throw new \RuntimeException( esc_html( sprintf( __( 'This site is too big to rehearse, even as a sample: about %1$s once zipped, and the limit is %2$s. Zipped size per table: %3$s.', 'update-rehearsal' ), size_format( $bytes, 1 ), size_format( $max, 1 ), implode( ', ', $names ) ) ) );
			}
			$size = max( self::MIN_SIZE, intdiv( $size, 2 ) );
		}

		if ( $counts['posts_total'] > 0 && 0 === $counts['posts'] ) {
			throw new \RuntimeException( esc_html__( 'The sample came out empty, so nothing was rehearsed.', 'update-rehearsal' ) );
		}
		if ( false === Files::write( $dir . self::FILE, (string) wp_json_encode( $ids ) ) ) {
			throw new \RuntimeException( esc_html__( 'Could not write the sample list in the work folder.', 'update-rehearsal' ) );
		}
		$state['counts'] = $counts;
		unset( $state['found'] );

		/**
		 * Fires when the content of a sample copy has been chosen.
		 *
		 * @param array $counts posts, posts_total, orders, orders_total, comments, comments_total and size.
		 */
		do_action( 'update_rehearsal_sample_chosen', $counts );

		return true;
	}

	/**
	 * The chosen IDs.
	 *
	 * @param string $dir Bundle folder.
	 * @return array{posts: int[], comments: int[], orders: int[], items: int[]}
	 * @throws \RuntimeException When the list is missing or damaged: never an empty sample instead.
	 */
	public static function read( string $dir ): array {
		$ids = is_readable( $dir . self::FILE ) ? json_decode( Files::read( $dir . self::FILE ), true ) : null;
		foreach ( self::LISTS as $list ) {
			if ( ! is_array( $ids[ $list ] ?? null ) ) {
				throw new \RuntimeException( esc_html__( 'The sample list is missing from the work folder, so nothing was rehearsed.', 'update-rehearsal' ) );
			}
		}

		return $ids;
	}

	/**
	 * Keeps the newest post for every block and shortcode in the content.
	 *
	 * @param array $state    Kept between calls.
	 * @param float $deadline When to stop; one batch always runs.
	 */
	private function scan( array &$state, float $deadline ): void {
		global $wpdb, $shortcode_tags;

		$skip  = array_merge( array( 'revision', Rehearsals::POST_TYPE ), self::ORDER_TYPES, Limits::excluded_post_types() );
		$found = (array) ( $state['found'] ?? array() );
		$below = (int) ( $state['below'] ?? PHP_INT_MAX );
		do {
			$args  = array_merge( array( $wpdb->prefix . 'posts', $below ), $skip, array( '%<!-- wp:%', '%[%', self::BATCH ) );
			$posts = self::rows( $wpdb->prepare( 'SELECT ID, post_content FROM %i WHERE ID < %d AND post_type NOT IN (' . self::holders( $skip, '%s' ) . ") AND post_status NOT IN ('trash','auto-draft') AND (post_content LIKE %s OR post_content LIKE %s) ORDER BY ID DESC LIMIT %d", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The placeholders are built from the type list.
			foreach ( $posts as $post ) {
				$below   = (int) $post['ID'];
				$content = (string) $post['post_content'];
				$names   = array();
				if ( preg_match_all( '/<!--\s+wp:([a-z][a-z0-9_\/-]*)/', $content, $blocks ) ) {
					foreach ( $blocks[1] as $block ) {
						$names[] = 'block:' . $block;
					}
				}
				if ( preg_match_all( '/\[([^\[\]\s\/<>"\'=]+)(?=[\s\]\/])/', $content, $tags ) ) {
					foreach ( $tags[1] as $tag ) {
						if ( isset( $shortcode_tags[ $tag ] ) ) {
							$names[] = 'code:' . $tag;
						}
					}
				}
				foreach ( $names as $name ) {
					if ( ! isset( $found[ $name ] ) && count( $found ) < self::MAX_NAMES ) {
						$found[ $name ] = $below;
					}
				}
			}
			if ( count( $posts ) < self::BATCH ) {
				$state['scanned'] = true;
				break;
			}
		} while ( microtime( true ) < $deadline );
		$state['found'] = $found;
		$state['below'] = $below;
	}

	/**
	 * The lists for one size.
	 *
	 * @param array $plan  Sample plan.
	 * @param int   $size  Newest per type and status.
	 * @param array $found Posts the content scan kept.
	 * @return array{0: array, 1: array} Lists and counts.
	 */
	private function choose( array $plan, int $size, array $found ): array {
		global $wpdb;

		$posts_table = $wpdb->prefix . 'posts';
		$types       = self::types();
		$full        = self::full_types( $types );
		$posts       = array();
		$orders      = array();
		$add         = static function ( array &$set, array $ids ): array {
			$new = array();
			foreach ( $ids as $id ) {
				$id = (int) $id;
				if ( $id > 0 && ! isset( $set[ $id ] ) ) {
					$set[ $id ] = true;
					$new[]      = $id;
				}
			}
			return $new;
		};

		$hpos = isset( $plan[ $wpdb->prefix . 'wc_orders' ] ) ? $wpdb->prefix . 'wc_orders' : '';
		foreach ( $types as $type => $statuses ) {
			if ( 'shop_order' === $type || 'shop_subscription' === $type ) {
				$add( $orders, self::column( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft') ORDER BY post_date DESC, ID DESC LIMIT %d", $posts_table, $type, $size ) ) );
			} elseif ( in_array( $type, self::ORDER_TYPES, true ) ) {
				continue;
			} elseif ( in_array( $type, $full, true ) ) {
				$add( $posts, self::column( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = %s AND post_status NOT IN ('trash','auto-draft')", $posts_table, $type ) ) );
			} else {
				foreach ( array_keys( $statuses ) as $status ) {
					$add( $posts, self::column( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND post_status = %s ORDER BY post_date DESC, ID DESC LIMIT %d', $posts_table, $type, $status, $size ) ) );
				}
			}
		}
		if ( '' !== $hpos ) {
			foreach ( self::column( $wpdb->prepare( 'SELECT DISTINCT type FROM %i', $hpos ) ) as $type ) {
				if ( 'shop_order_refund' !== $type ) {
					$add( $orders, self::column( $wpdb->prepare( 'SELECT id FROM %i WHERE type = %s ORDER BY date_created_gmt DESC, id DESC LIMIT %d', $hpos, $type, $size ) ) );
				}
			}
		}

		// Refunds of the chosen orders.
		$parents = array_keys( $orders );
		$add( $orders, $this->by_ids( 'SELECT ID FROM %i WHERE post_type = %s AND post_parent IN ', array( $posts_table, 'shop_order_refund' ), $parents ) );
		if ( '' !== $hpos ) {
			$add( $orders, $this->by_ids( 'SELECT id FROM %i WHERE parent_order_id IN ', array( $hpos ), $parents ) );
		}

		$items    = array();
		$products = array();
		$lines    = $wpdb->prefix . 'woocommerce_order_items';
		if ( isset( $plan[ $lines ] ) ) {
			$add( $items, $this->by_ids( 'SELECT order_item_id FROM %i WHERE order_id IN ', array( $lines ), array_keys( $orders ) ) );
		}
		$lines = $wpdb->prefix . 'woocommerce_order_itemmeta';
		if ( isset( $plan[ $lines ] ) ) {
			$products = $this->by_ids( "SELECT meta_value FROM %i WHERE meta_key IN ('_product_id','_variation_id') AND order_item_id IN ", array( $lines ), array_keys( $items ) );
		}

		$add( $posts, $this->page_ids() );
		$add( $posts, $products );
		$add( $posts, array_values( $found ) );
		$add( $posts, self::column( $wpdb->prepare( "SELECT MAX(post_id) FROM %i WHERE meta_key = %s AND meta_value <> 'default' GROUP BY meta_value", $wpdb->prefix . 'postmeta', '_wp_page_template' ) ) );

		/**
		 * Filters extra post IDs a sample copy must hold.
		 *
		 * @param int[] $ids Default none.
		 */
		$add( $posts, (array) apply_filters( 'update_rehearsal_sample_post_ids', array() ) );

		// Orders that are posts, and the placeholders WooCommerce keeps for the others.
		$add( $posts, array_keys( $orders ) );

		// What the chosen posts hang on: parents, images, galleries, menu targets and variations.
		$next = array_keys( $posts );
		while ( $next ) {
			$more = array();
			foreach ( array_chunk( $next, self::BATCH ) as $batch ) {
				foreach ( self::rows( $wpdb->prepare( 'SELECT post_parent, post_content FROM %i WHERE ID IN (' . self::holders( $batch ) . ')', array_merge( array( $posts_table ), $batch ) ) ) as $post ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per ID.
					$more[] = (int) $post['post_parent'];
					$more   = array_merge( $more, self::content_ids( (string) $post['post_content'] ) );
				}
			}
			foreach ( $this->by_ids( "SELECT meta_value FROM %i WHERE meta_key IN ('_thumbnail_id','_product_image_gallery','_menu_item_object_id') AND post_id IN ", array( $wpdb->prefix . 'postmeta' ), $next ) as $value ) {
				$more = array_merge( $more, explode( ',', (string) $value ) );
			}
			$more = array_merge( $more, $this->by_ids( 'SELECT ID FROM %i WHERE post_type = %s AND post_parent IN ', array( $posts_table, 'product_variation' ), $next ) );
			$next = $add( $posts, $more );
		}

		$comments = array();
		$ids      = array_keys( $posts );
		foreach ( array_chunk( $ids, self::BATCH ) as $batch ) {
			$commented = self::column( $wpdb->prepare( 'SELECT ID FROM %i WHERE comment_count > 0 AND ID IN (' . self::holders( $batch ) . ')', array_merge( array( $posts_table ), $batch ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per ID.
			foreach ( $commented as $post ) {
				$add( $comments, self::column( $wpdb->prepare( 'SELECT comment_ID FROM %i WHERE comment_post_ID = %d ORDER BY comment_ID DESC LIMIT %d', $wpdb->prefix . 'comments', $post, $size ) ) );
			}
		}
		$add( $comments, $this->by_ids( 'SELECT comment_ID FROM %i WHERE comment_post_ID IN ', array( $wpdb->prefix . 'comments' ), array_keys( $orders ) ) );

		$lists = array(
			'posts'    => $ids,
			'comments' => array_keys( $comments ),
			'orders'   => array_keys( $orders ),
			'items'    => array_keys( $items ),
		);
		foreach ( $lists as &$list ) {
			sort( $list );
		}
		unset( $list );

		$not = array_merge( array( 'revision', Rehearsals::POST_TYPE ), self::ORDER_TYPES, Limits::excluded_post_types() );
		$in  = 0;
		foreach ( array_chunk( $lists['posts'], self::BATCH ) as $batch ) {
			$in += (int) ( self::column( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type NOT IN (' . self::holders( $not, '%s' ) . ') AND ID IN (' . self::holders( $batch ) . ')', array_merge( array( $posts_table ), $not, $batch ) ) )[0] ?? 0 ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The placeholders are built from the lists.
		}
		$total = 0;
		foreach ( $types as $type => $statuses ) {
			$total += in_array( $type, self::ORDER_TYPES, true ) ? 0 : array_sum( $statuses );
		}
		$chosen = 0;
		if ( '' !== $hpos ) {
			$chosen = (int) ( $this->by_ids( 'SELECT COUNT(*) FROM %i WHERE type = %s AND id IN ', array( $hpos, 'shop_order' ), $lists['orders'], true )[0] ?? 0 );
		}
		$chosen = max( $chosen, (int) ( $this->by_ids( 'SELECT COUNT(*) FROM %i WHERE post_type = %s AND ID IN ', array( $posts_table, 'shop_order' ), $lists['orders'], true )[0] ?? 0 ) );

		return array(
			$lists,
			array(
				'posts'          => $in,
				'posts_total'    => $total,
				'orders'         => $chosen,
				'orders_total'   => self::order_counts( $plan, $types ),
				'comments'       => count( $lists['comments'] ),
				'comments_total' => (int) ( self::column( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $wpdb->prefix . 'comments' ) )[0] ?? 0 ),
				'size'           => $size,
			),
		);
	}

	/**
	 * How big each table of the copy is once zipped, with these lists.
	 *
	 * @param array $plan Sample plan.
	 * @param array $ids  Lists.
	 * @return array<string, int> Table => bytes.
	 */
	private function measure( array $plan, array $ids ): array {
		$ratio = Limits::pack_ratios()['database'];
		$sizes = array();
		foreach ( $plan as $name => $table ) {
			if ( 'full' !== $table['mode'] ) {
				continue;
			}
			$bytes = $table['bytes'];
			if ( isset( $table['sample'] ) ) {
				$rows  = array_sum( $this->by_ids( 'SELECT COUNT(*) FROM %i WHERE %i IN ', array( $name, $table['sample']['column'] ), $ids[ $table['sample']['list'] ] ) );
				$bytes = (int) min( $bytes, $rows * $bytes / max( 1, $table['rows'] ) );
			}
			$sizes[ $name ] = (int) round( $bytes * $ratio );
		}

		return $sizes;
	}

	/**
	 * Posts per type and status, without the types that never go in.
	 *
	 * @return array<string, array<string, int>>
	 */
	private static function types(): array {
		global $wpdb;

		$skip  = array_merge( array( 'revision', Rehearsals::POST_TYPE ), Limits::excluded_post_types() );
		$types = array();
		foreach ( self::rows( $wpdb->prepare( 'SELECT post_type, post_status, COUNT(*) AS total FROM %i GROUP BY post_type, post_status ORDER BY post_type, post_status', $wpdb->prefix . 'posts' ) ) as $row ) {
			if ( ! in_array( $row['post_type'], $skip, true ) && ! in_array( $row['post_status'], array( 'trash', 'auto-draft' ), true ) ) {
				$types[ (string) $row['post_type'] ][ (string) $row['post_status'] ] = (int) $row['total'];
			}
		}

		return $types;
	}

	/**
	 * Post types that go in whole.
	 *
	 * @param array $types From types().
	 * @return string[]
	 */
	private static function full_types( array $types ): array {
		/**
		 * Filters the post types a sample copies whole, whatever their number.
		 * Types with fewer than 200 posts go in whole as well.
		 *
		 * @param string[] $types Default templates, template parts, global styles, navigation, menu items, synced patterns, custom CSS and fonts.
		 */
		$full = array_map( 'strval', (array) apply_filters( 'update_rehearsal_sample_full_types', self::FULL_TYPES ) );
		foreach ( $types as $type => $statuses ) {
			if ( array_sum( $statuses ) < self::SMALL_TYPE ) {
				$full[] = (string) $type;
			}
		}

		return $full;
	}

	/**
	 * How many orders the site has, in whichever storage holds more.
	 *
	 * @param array $plan  Plan.
	 * @param array $types From types().
	 * @return int
	 */
	private static function order_counts( array $plan, array $types ): int {
		global $wpdb;

		$count = (int) array_sum( $types['shop_order'] ?? array() );
		$hpos  = $wpdb->prefix . 'wc_orders';
		if ( isset( $plan[ $hpos ] ) ) {
			$count = max( $count, (int) ( self::column( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE type = %s', $hpos, 'shop_order' ) )[0] ?? 0 ) );
		}

		return $count;
	}

	/**
	 * Posts behind the pages the rehearsal opens, and the pages a site is built around.
	 *
	 * @return int[]
	 */
	private function page_ids(): array {
		$ids = array();
		foreach ( array( 'page_on_front', 'page_for_posts', 'wp_page_for_privacy_policy', 'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id' ) as $option ) {
			$ids[] = (int) get_option( $option );
		}
		foreach ( $this->urls->all() as $url ) {
			$path = (string) $url['path'];
			if ( preg_match( '/[?&](?:p|page_id|post)=(\d+)/', $path, $match ) ) {
				$ids[] = (int) $match[1];
			} elseif ( '/' !== $path && empty( $url['admin'] ) ) {
				$ids[] = (int) url_to_postid( home_url( $path ) ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.url_to_postid_url_to_postid -- A handful of URLs, once per bundle.
			}
		}

		return $ids;
	}

	/**
	 * Media and patterns the content of a post points to by ID.
	 *
	 * @param string $content Post content.
	 * @return string[]
	 */
	private static function content_ids( string $content ): array {
		$ids = array();
		if ( preg_match_all( '/\[(?:gallery|playlist)\b[^\]]*?\b(?:ids|include)\s*=\s*["\']?([\d,\s]+)/', $content, $matches ) ) {
			foreach ( $matches[1] as $list ) {
				$ids = array_merge( $ids, explode( ',', $list ) );
			}
		}
		if ( preg_match_all( '/<!--\s+wp:(?:image|cover|media-text|video|audio|file|block)\s+\{[^{}]*?"(?:id|mediaId|ref)":\s*(\d+)/', $content, $matches ) ) {
			$ids = array_merge( $ids, $matches[1] );
		}

		return array_map( 'trim', $ids );
	}

	/**
	 * Runs a query once per batch of IDs and joins the first column.
	 *
	 * @param string $sql   Query ending before the list of IDs, with its own placeholders.
	 * @param array  $args  Values of those placeholders.
	 * @param int[]  $ids   IDs.
	 * @param bool   $count Whether the column is a count to add up.
	 * @return array
	 */
	private function by_ids( string $sql, array $args, array $ids, bool $count = false ): array {
		global $wpdb;

		$found = array();
		foreach ( array_chunk( $ids, self::BATCH ) as $batch ) {
			$found = array_merge( $found, self::column( $wpdb->prepare( $sql . '(' . self::holders( $batch ) . ')', array_merge( $args, $batch ) ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- One placeholder per ID.
		}

		return $count ? array( array_sum( $found ) ) : $found;
	}

	/**
	 * A list of placeholders.
	 *
	 * @param array  $values One per value.
	 * @param string $type   %d or %s.
	 * @return string
	 */
	private static function holders( array $values, string $type = '%d' ): string {
		return implode( ',', array_fill( 0, count( $values ), $type ) );
	}

	/**
	 * Rows of a query that has to work.
	 *
	 * @param string $sql Prepared query.
	 * @return array[]
	 * @throws \RuntimeException When the query fails.
	 */
	private static function rows( string $sql ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by the caller; the choice is made once per bundle.
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( '' !== (string) $wpdb->last_error ) {
			/* translators: %s: database error. */
			throw new \RuntimeException( esc_html( sprintf( __( 'Could not choose the sample, so nothing was rehearsed. A database query failed: %s', 'update-rehearsal' ), $wpdb->last_error ) ) );
		}

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * The first column of a query that has to work.
	 *
	 * @param string $sql Prepared query.
	 * @return array
	 */
	private static function column( string $sql ): array {
		return array_map(
			static function ( $row ) {
				return current( (array) $row );
			},
			self::rows( $sql )
		);
	}
}
