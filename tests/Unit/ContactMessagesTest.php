<?php
/**
 * Tests for contact form messages that stay out of the copy.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

use AryanX\Axle\UpdateRehearsal\Bundle\Database;
use AryanX\Axle\UpdateRehearsal\Limits;
use AryanX\Axle\UpdateRehearsal\Settings;
use Brain\Monkey\Filters;

/**
 * Flamingo stores each message as a post, so the post and its meta are dropped.
 */
final class ContactMessagesTest extends PluginTestCase {

	private function database(): Database {
		return new Database( new Settings() );
	}

	public function test_flamingo_post_types_are_left_out_by_default(): void {
		$this->assertSame( array( 'flamingo_inbound', 'flamingo_outbound', 'flamingo_contact' ), Limits::excluded_post_types() );
		$this->assertFalse( $this->database()->keep( 'wp_posts', array( 'post_type' => 'flamingo_inbound' ) ) );
		$this->assertFalse( $this->database()->keep( 'wp_posts', array( 'post_type' => 'flamingo_contact' ) ) );
		$this->assertTrue( $this->database()->keep( 'wp_posts', array( 'post_type' => 'page' ) ) );
	}

	public function test_meta_of_a_left_out_post_goes_with_it(): void {
		$this->wpdb->on( '/SELECT ID FROM `wp_posts` WHERE post_type IN/', array( '41', '42' ) );
		$database = $this->database();

		$this->assertFalse( $database->keep( 'wp_postmeta', array( 'post_id' => '41', 'meta_key' => '_from_email' ) ) );
		$this->assertFalse( $database->keep( 'wp_postmeta', array( 'post_id' => '42', 'meta_key' => '_fields' ) ) );
		$this->assertTrue( $database->keep( 'wp_postmeta', array( 'post_id' => '7', 'meta_key' => '_edit_lock' ) ) );
	}

	public function test_the_filter_can_copy_them_again(): void {
		Filters\expectApplied( 'update_rehearsal_excluded_post_types' )->andReturn( array() );

		$this->assertSame( array(), Limits::excluded_post_types() );
		$this->assertTrue( $this->database()->keep( 'wp_posts', array( 'post_type' => 'flamingo_inbound' ) ) );
		$this->assertTrue( $this->database()->keep( 'wp_postmeta', array( 'post_id' => '41', 'meta_key' => '_from_email' ) ) );
	}

	public function test_the_filter_can_add_a_type(): void {
		Filters\expectApplied( 'update_rehearsal_excluded_post_types' )->andReturn( array( 'shop_enquiry', '', 'shop_enquiry' ) );

		$this->assertSame( array( 'shop_enquiry' ), Limits::excluded_post_types() );
	}
}
