<?php
/**
 * Tests for choosing a sample and reading only those rows.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Bundle\Sample;
use AryanX\Axle\UpdateRehearsal\Limits;
use Brain\Monkey\Actions;
use Brain\Monkey\Filters;

/**
 * What goes in, the same list every time, shrinking, refusing, and the export.
 */
final class SampleTest extends SampleFixture {

	public function test_the_newest_posts_go_in_with_what_they_hang_on(): void {
		$this->posts( 1, 300 );
		$this->posts( 1000, 300, 'attachment', 'inherit' );
		$this->posts( 2000, 250, 'product' );
		$this->posts( 3000, 250, 'product_variation' );
		$this->wpdb->get_results( 'UPDATE wp_posts SET post_parent = 3 WHERE ID = 300' );
		$this->wpdb->get_results( 'UPDATE wp_posts SET post_parent = 2249 WHERE ID = 3001' );
		$this->wpdb->get_results( "UPDATE wp_posts SET post_content = '[gallery ids=\"1004,1005\"]' WHERE ID = 297" );
		$this->wpdb->get_results( "UPDATE wp_posts SET post_content = '<!-- wp:image {\"id\":1006} -->x<!-- /wp:image -->' WHERE ID = 296" );
		$this->meta( 299, '_thumbnail_id', '1001' );
		$this->meta( 298, '_product_image_gallery', '1002,1003' );

		list( , $ids ) = $this->choose();

		foreach ( array( 300, 251, 2249, 1299 ) as $id ) {
			$this->assertContains( $id, $ids['posts'], "newest $id" );
		}
		$this->assertNotContains( 200, $ids['posts'] );
		$this->assertContains( 3, $ids['posts'], 'the parent of a chosen post' );
		foreach ( array( 1001, 1002, 1003, 1004, 1005, 1006 ) as $id ) {
			$this->assertContains( $id, $ids['posts'], "image $id" );
		}
		$this->assertContains( 3001, $ids['posts'], 'a variation of a chosen product' );
		$this->assertSame( $ids['posts'], array_values( array_unique( $ids['posts'] ) ) );
	}

	public function test_the_same_site_gives_the_same_list_twice(): void {
		$this->posts( 1, 400 );

		$this->assertSame( $this->choose()[1], $this->choose()[1] );
	}

	public function test_pages_the_rehearsal_opens_and_the_shop_pages_go_in(): void {
		$this->posts( 1, 400 );
		$this->options['page_on_front']             = 7;
		$this->options['page_for_posts']            = 8;
		$this->options['woocommerce_shop_page_id']  = 9;
		$this->options['woocommerce_cart_page_id']  = 10;
		$this->options['woocommerce_checkout_page_id']  = 11;
		$this->options['woocommerce_myaccount_page_id'] = 12;

		list( , $ids ) = $this->choose( $this->sample( array( '/', '/post-5/', '/?p=6' ) ) );

		foreach ( array( 5, 6, 7, 8, 9, 10, 11, 12 ) as $id ) {
			$this->assertContains( $id, $ids['posts'] );
		}
		$this->assertNotContains( 13, $ids['posts'] );
	}

	public function test_templates_patterns_menus_and_small_types_go_in_whole(): void {
		$this->posts( 1, 300 );
		$this->posts( 1000, 260, 'wp_template' );
		$this->posts( 2000, 260, 'nav_menu_item' );
		$this->posts( 3000, 199, 'wpforms', 'draft' );
		$this->posts( 4000, 200, 'log_entry', 'private' );
		$this->posts( 5000, 3, 'revision', 'inherit' );
		$this->meta( 2000, '_menu_item_object_id', '2' );

		list( , $ids ) = $this->choose();

		$this->assertContains( 1000, $ids['posts'] );
		$this->assertContains( 2000, $ids['posts'] );
		$this->assertContains( 3000, $ids['posts'] );
		$this->assertContains( 3198, $ids['posts'] );
		$this->assertContains( 4199, $ids['posts'] );
		$this->assertNotContains( 4000, $ids['posts'] );
		$this->assertNotContains( 5000, $ids['posts'] );
		$this->assertContains( 2, $ids['posts'], 'the page a menu item points to' );
	}

	public function test_an_old_post_with_a_rare_block_shortcode_or_template_goes_in(): void {
		$this->posts( 1, 900 );
		$this->wpdb->get_results( "UPDATE wp_posts SET post_content = 'a <!-- wp:kitchen/rare {\"x\":1} /--> b' WHERE ID = 4" );
		$this->wpdb->get_results( "UPDATE wp_posts SET post_content = 'a [rare_code size=2] b' WHERE ID = 5" );
		$this->wpdb->get_results( "UPDATE wp_posts SET post_content = 'a [other_code] b [not_a_shortcode] c' WHERE ID = 6" );
		$this->meta( 7, '_wp_page_template', 'templates/wide.php' );

		list( , $ids ) = $this->choose();

		foreach ( array( 4, 5, 6, 7 ) as $id ) {
			$this->assertContains( $id, $ids['posts'] );
		}
		$this->assertNotContains( 8, $ids['posts'] );
	}

	public function test_the_content_scan_carries_on_over_several_steps(): void {
		$this->posts( 1, 900 );
		$this->wpdb->get_results( "UPDATE wp_posts SET post_content = '<!-- wp:kitchen/rare /-->' WHERE ID < 900" );
		$this->wpdb->get_results( "UPDATE wp_posts SET post_content = '<!-- wp:kitchen/oldest /-->' WHERE ID = 1" );
		$dir = $this->tmp . '/steps/';
		mkdir( $dir );
		$state = array();
		$steps = 0;
		while ( ! $this->sample()->step( $state, $this->database()->plan(), $dir, 0.0, 0 ) ) {
			$this->assertLessThan( 100, ++$steps );
		}

		$this->assertGreaterThan( 2, $steps );
		$this->assertContains( 1, Sample::read( $dir )['posts'] );
	}

	public function test_comments_come_with_their_posts_and_are_capped_per_post(): void {
		$this->posts( 1, 300 );
		$this->wpdb->get_results( 'UPDATE wp_posts SET comment_count = 80 WHERE ID IN (300, 1)' );
		for ( $i = 1; $i <= 80; $i++ ) {
			$this->wpdb->insert_row( 'wp_comments', array( 'comment_ID' => $i, 'comment_post_ID' => 300 ) );
			$this->wpdb->insert_row( 'wp_comments', array( 'comment_ID' => 500 + $i, 'comment_post_ID' => 1 ) );
		}

		list( $state, $ids ) = $this->choose();

		$this->assertSame( range( 31, 80 ), $ids['comments'] );
		$this->assertSame( 50, $state['counts']['comments'] );
		$this->assertSame( 160, $state['counts']['comments_total'] );
	}

	public function test_newest_orders_go_in_with_their_items_and_products(): void {
		$this->posts( 1, 300, 'product' );
		$this->wpdb->table( 'wp_wc_orders', array( 'id', 'parent_order_id', 'type', 'date_created_gmt' ), array( 'id' ) );
		$this->wpdb->table( 'wp_woocommerce_order_items', array( 'order_item_id', 'order_id' ), array( 'order_item_id' ) );
		$this->wpdb->table( 'wp_woocommerce_order_itemmeta', array( 'meta_id', 'order_item_id', 'meta_key', 'meta_value' ), array( 'meta_id' ) );
		for ( $id = 5000; $id < 5200; $id++ ) {
			$this->wpdb->insert_row( 'wp_wc_orders', array( 'id' => $id, 'type' => 'shop_order', 'date_created_gmt' => gmdate( 'Y-m-d H:i:s', 1700000000 + $id ) ) );
			$this->wpdb->insert_row( 'wp_woocommerce_order_items', array( 'order_item_id' => $id + 10000, 'order_id' => $id ) );
		}
		$this->wpdb->insert_row( 'wp_wc_orders', array( 'id' => 9000, 'type' => 'shop_order_refund', 'parent_order_id' => 5199, 'date_created_gmt' => '2000-01-01 00:00:00' ) );
		$this->wpdb->insert_row( 'wp_woocommerce_order_itemmeta', array( 'meta_id' => 1, 'order_item_id' => 15199, 'meta_key' => '_product_id', 'meta_value' => '3' ) );

		list( $state, $ids ) = $this->choose();

		$this->assertContains( 5199, $ids['orders'] );
		$this->assertContains( 5150, $ids['orders'] );
		$this->assertNotContains( 5149, $ids['orders'] );
		$this->assertContains( 9000, $ids['orders'], 'a refund of a chosen order' );
		$this->assertContains( 15199, $ids['items'] );
		$this->assertNotContains( 15149, $ids['items'] );
		$this->assertContains( 3, $ids['posts'], 'a product a chosen order holds' );
		$this->assertSame( 50, $state['counts']['orders'] );
		$this->assertSame( 200, $state['counts']['orders_total'] );
	}

	public function test_newest_orders_go_in_where_orders_are_posts(): void {
		$this->posts( 1, 10 );
		$this->posts( 1000, 300, 'shop_order', 'wc-completed' );

		list( $state, $ids ) = $this->choose();

		$this->assertContains( 1299, $ids['orders'] );
		$this->assertContains( 1299, $ids['posts'] );
		$this->assertNotContains( 1249, $ids['posts'] );
		$this->assertSame( 50, $state['counts']['orders'] );
		$this->assertSame( 300, $state['counts']['orders_total'] );
		$this->assertSame( 10, $state['counts']['posts'], 'orders are counted apart from posts' );
	}

	public function test_a_sample_too_big_is_halved_until_it_fits(): void {
		$this->posts( 1, 300 );
		$this->wpdb->row_bytes = array( 'wp_posts' => 400000 );
		Filters\expectApplied( 'update_rehearsal_bundle_max_bytes' )->andReturn( 3 * Limits::MB );

		list( $state, $ids ) = $this->choose();

		// 50 posts are 4.8 MB zipped, 25 are 2.4 MB.
		$this->assertSame( 25, $state['counts']['size'] );
		$this->assertCount( 25, $ids['posts'] );
		$this->assertSame( 300, $state['counts']['posts_total'] );
	}

	public function test_a_sample_too_big_at_ten_is_refused_with_the_sizes(): void {
		$this->posts( 1, 300 );
		$this->wpdb->row_bytes = array( 'wp_posts' => 4000000 );
		Filters\expectApplied( 'update_rehearsal_bundle_max_bytes' )->andReturn( Limits::MB );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'wp_posts (9.5 MB)' );
		$this->choose();
	}

	public function test_a_query_that_fails_stops_the_choice(): void {
		$this->posts( 1, 300 );
		$this->wpdb->fail = '/ORDER BY post_date/';

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'sample' );
		$this->choose();
	}

	public function test_a_missing_list_is_an_error_not_an_empty_sample(): void {
		$this->expectException( \RuntimeException::class );
		Sample::read( $this->tmp . '/nowhere/' );
	}

	public function test_filters_and_the_action(): void {
		$this->posts( 1, 900 );
		Filters\expectApplied( 'update_rehearsal_sample_size' )->andReturn( 1 );
		Filters\expectApplied( 'update_rehearsal_sample_post_ids' )->andReturn( array( 2, '3', -1 ) );
		Filters\expectApplied( 'update_rehearsal_sample_full_types' )->andReturn( array() );
		Actions\expectDone( 'update_rehearsal_sample_chosen' )->once();

		list( $state, $ids ) = $this->choose();

		$this->assertSame( 10, $state['counts']['size'], 'clamped to 10' );
		$this->assertContains( 2, $ids['posts'] );
		$this->assertContains( 3, $ids['posts'] );
		$this->assertCount( 12, $ids['posts'] );
	}

	public function test_sampled_tables_are_copied_although_they_are_big_unless_someone_left_them_out(): void {
		$this->posts( 1, 300 );
		$this->wpdb->table( 'wp_wc_orders', array( 'id', 'parent_order_id', 'type', 'date_created_gmt' ), array( 'id' ) );
		$this->wpdb->table( 'wp_wc_orders_meta', array( 'id', 'order_id' ), array( 'id' ) );
		$this->wpdb->table( 'wp_big_thing', array( 'id' ), array( 'id' ) );
		$this->wpdb->insert_row( 'wp_wc_orders', array( 'id' => 1 ) );
		$this->wpdb->insert_row( 'wp_wc_orders_meta', array( 'id' => 1, 'order_id' => 1 ) );
		$this->wpdb->insert_row( 'wp_big_thing', array( 'id' => 1 ) );
		$this->wpdb->row_bytes             = array(
			'wp_wc_orders'      => 50 * Limits::MB,
			'wp_wc_orders_meta' => 50 * Limits::MB,
			'wp_big_thing'      => 50 * Limits::MB,
		);
		$this->options['update_rehearsal_settings'] = array( 'skip_tables' => array( 'wp_wc_orders_meta' ) );

		$plan = Sample::plan( $this->database()->plan() );

		$this->assertSame( 'full', $plan['wp_wc_orders']['mode'] );
		$this->assertSame( 'id', $plan['wp_wc_orders']['sample']['column'] );
		$this->assertSame( 'structure', $plan['wp_wc_orders_meta']['mode'] );
		$this->assertSame( 'structure', $plan['wp_big_thing']['mode'], 'a plugin table stays as it was' );
		$this->assertSame( 'ID', $plan['wp_posts']['sample']['column'] );
		$this->assertArrayNotHasKey( 'sample', $plan['wp_options'] );
	}

	public function test_a_filtered_table_the_sample_cannot_apply_is_refused(): void {
		$this->posts( 1, 3 );
		Filters\expectApplied( 'update_rehearsal_sample_tables' )->andReturn( array( 'postmeta' => array( 'no_such_column', 'posts' ) ) );

		$this->expectException( \RuntimeException::class );
		Sample::plan( $this->database()->plan() );
	}

	public function test_the_export_reads_only_the_chosen_rows_in_batches(): void {
		$this->posts( 1, 700 );
		foreach ( array( 1, 2, 300, 650, 651 ) as $post ) {
			for ( $i = 0; $i < 9; $i++ ) {
				$this->meta( $post, 'k' . $i, 'value-of-' . $post );
			}
		}
		$list = array_merge( range( 1, 1 ), range( 100, 400 ), array( 650 ) );

		$database = $this->database();
		$cursor   = $database->sample_cursor( 'wp_postmeta', 'post_id' );
		$sql      = '';
		$rows     = 0;
		while ( null !== $cursor ) {
			$chunk  = $database->export_rows( 'wp_postmeta', $cursor, 4, $list );
			$sql   .= $chunk['sql'];
			$rows  += $chunk['rows'];
			$cursor = $chunk['cursor'];
		}

		$this->assertSame( 27, $rows );
		$this->assertStringContainsString( 'value-of-650', $sql );
		$this->assertStringNotContainsString( 'value-of-651', $sql );
		$this->assertStringNotContainsString( "value-of-2'", $sql );
		foreach ( $this->wpdb->queries as $query ) {
			if ( 0 === strpos( $query, 'SELECT * FROM' ) ) {
				$this->assertStringContainsString( '`post_id` IN (', $query, 'no row is read to be dropped' );
			}
		}

		$single = $database->sample_cursor( 'wp_posts', 'ID' );
		$count  = 0;
		while ( null !== $single ) {
			$chunk  = $database->export_rows( 'wp_posts', $single, 7, $list );
			$count += $chunk['rows'];
			$single = $chunk['cursor'];
		}
		$this->assertSame( count( $list ), $count );
	}

	public function test_sampled_rows_are_scrubbed(): void {
		$this->wpdb->insert_row( 'wp_comments', array( 'comment_ID' => 4, 'comment_post_ID' => 1, 'comment_author_email' => 'real@person.test' ) );
		$database = $this->database();

		$chunk = $database->export_rows( 'wp_comments', $database->sample_cursor( 'wp_comments', 'comment_ID' ), 50, array( 4 ) );

		$this->assertStringNotContainsString( 'real@person.test', $chunk['sql'] );
		$this->assertStringContainsString( 'comment-4@example.invalid', $chunk['sql'] );
	}

	public function test_a_table_that_cannot_be_read_stops_the_export(): void {
		$this->posts( 1, 3 );
		$database         = $this->database();
		$cursor           = $database->sample_cursor( 'wp_posts', 'ID' );
		$this->wpdb->fail = '/SELECT \* FROM `wp_posts`/';

		$this->expectException( \RuntimeException::class );
		$database->export_rows( 'wp_posts', $cursor, 50, array( 1, 2 ) );
	}
}
