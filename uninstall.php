<?php
/**
 * Removes Update Rehearsal's reports, options, scheduled job and work folder.
 *
 * @package UpdateRehearsal
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/**
 * Removes Update Rehearsal data from the current site.
 */
function update_rehearsal_uninstall_site(): void {
	do {
		$update_rehearsal_ids = get_posts(
			array(
				'post_type'      => 'upd_rehearsal',
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => 100,
				'no_found_rows'  => true,
			)
		);
		foreach ( $update_rehearsal_ids as $update_rehearsal_id ) {
			wp_delete_post( (int) $update_rehearsal_id, true );
		}
	} while ( $update_rehearsal_ids );

	delete_option( 'update_rehearsal_settings' );
	delete_option( 'update_rehearsal_latest' );
	delete_option( 'update_rehearsal_seen' );
	delete_option( 'update_rehearsal_queue' );
	delete_transient( 'update_rehearsal_scan' );
	delete_option( 'update_rehearsal_bundle_ledger' );
	delete_metadata( 'user', 0, 'update_rehearsal_steps_dismissed', '', true );
	wp_unschedule_hook( 'update_rehearsal_cleanup' );
}

/**
 * Removes a folder with everything in it.
 *
 * @param string $path Folder or file.
 */
function update_rehearsal_uninstall_remove( string $path ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		wp_delete_file( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( (array) scandir( $path ) as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			update_rehearsal_uninstall_remove( $path . '/' . $entry );
		}
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPressVIPMinimum.Functions.RestrictedFunctions.directory_rmdir -- Removing the plugin's own temp folder.
	rmdir( $path );
}

/**
 * Removes the work folder, wherever the update_rehearsal_work_dir filter pointed it, for the current site.
 */
function update_rehearsal_uninstall_folders(): void {
	$update_rehearsal_uploads = wp_upload_dir( null, false );
	$update_rehearsal_base    = ! empty( $update_rehearsal_uploads['basedir'] ) ? $update_rehearsal_uploads['basedir'] : get_temp_dir();
	$update_rehearsal_default = trailingslashit( $update_rehearsal_base ) . 'update-rehearsal/';
	$update_rehearsal_dirs    = array(
		apply_filters( 'update_rehearsal_work_dir', $update_rehearsal_default ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- The plugin's own documented filter.
		$update_rehearsal_default,
		get_temp_dir() . 'update-rehearsal/', // Where versions before 1.2 built bundles.
	);
	foreach ( array_unique( $update_rehearsal_dirs ) as $update_rehearsal_dir ) {
		if ( is_string( $update_rehearsal_dir ) && '' !== $update_rehearsal_dir && false !== strpos( $update_rehearsal_dir, 'update-rehearsal' ) ) {
			update_rehearsal_uninstall_remove( untrailingslashit( $update_rehearsal_dir ) );
		}
	}
}

// Any site can hold data: the plugin also runs on a subsite when WP-CLI is pointed at one.
if ( is_multisite() ) {
	$update_rehearsal_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);
	foreach ( $update_rehearsal_sites as $update_rehearsal_site ) {
		switch_to_blog( (int) $update_rehearsal_site );
		update_rehearsal_uninstall_site();
		update_rehearsal_uninstall_folders();
		restore_current_blog();
	}
} else {
	update_rehearsal_uninstall_site();
	update_rehearsal_uninstall_folders();
}
