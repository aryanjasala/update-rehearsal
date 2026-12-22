<?php
/**
 * Limits, lists and addresses, each with a filter.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's hard-coded defaults, run through their filters and cleaned.
 */
final class Limits {

	public const MB = 1048576;

	public const REMOTE_URL = 'https://playground.wordpress.net/remote.html';

	public const PHP_VERSIONS = array( '7.4', '8.0', '8.1', '8.2', '8.3', '8.4', '8.5' );

	/**
	 * Drop-ins that would break the copy. db.php is always skipped: the copy runs its own SQLite drop-in.
	 */
	public const DROPINS_TO_SKIP = array( 'object-cache.php', 'advanced-cache.php', 'db.php' );

	/**
	 * Development leftovers, logs, secrets and backups never copied. A name matches a file or folder anywhere;
	 * a leading slash matches from the top of the plugin or theme folder only.
	 */
	public const SKIPPED_PATHS = array( '.git', '.svn', '.hg', '.github', '.wordpress-org', 'node_modules', '.DS_Store', '*.zip', '/tests', '/test', 'error_log', '*.log', '.env*', '*.sql', '*.bak', '*.sqlite', 'wp-config*.php', '.htpasswd' );

	/**
	 * How much of each kind of file is left once zipped, by extension. Text
	 * shrinks to about a quarter, images and archives hardly at all.
	 */
	public const PACK_RATIOS = array(
		'database' => 0.25,
		'default'  => 0.5,
		'php'      => 0.25,
		'js'       => 0.3,
		'mjs'      => 0.3,
		'css'      => 0.25,
		'scss'     => 0.25,
		'json'     => 0.2,
		'html'     => 0.25,
		'txt'      => 0.35,
		'md'       => 0.35,
		'svg'      => 0.3,
		'xml'      => 0.2,
		'po'       => 0.3,
		'pot'      => 0.3,
		'map'      => 0.3,
		'twig'     => 0.25,
		'lock'     => 0.25,
		'png'      => 1.0,
		'jpg'      => 1.0,
		'jpeg'     => 1.0,
		'gif'      => 1.0,
		'webp'     => 1.0,
		'avif'     => 1.0,
		'woff'     => 1.0,
		'woff2'    => 1.0,
		'zip'      => 1.0,
		'gz'       => 1.0,
		'mp3'      => 1.0,
		'mp4'      => 1.0,
		'webm'     => 1.0,
		'pdf'      => 0.9,
	);

	/**
	 * Largest bundle the plugin builds, in bytes.
	 *
	 * @return int
	 */
	public static function bundle_max_bytes(): int {
		/**
		 * Filters the size cap of a rehearsal bundle (database plus code), in bytes,
		 * measured on what is sent: the zipped parts, not the files on disk.
		 *
		 * @param int $bytes Default 100 MB. At least 1 MB.
		 */
		return max( self::MB, (int) apply_filters( 'update_rehearsal_bundle_max_bytes', 100 * self::MB ) );
	}

	/**
	 * Size above which a plugin's own table is left out (structure only) unless chosen.
	 *
	 * @return int
	 */
	public static function table_size_threshold(): int {
		/**
		 * Filters the size above which a table that is not a WordPress core table
		 * is copied without its rows, unless someone includes it.
		 *
		 * @param int $bytes Default 10 MB. 0 copies every table in full.
		 */
		$bytes = (int) apply_filters( 'update_rehearsal_table_size_threshold', 10 * self::MB );

		return $bytes > 0 ? $bytes : PHP_INT_MAX;
	}

	/**
	 * Rows read per query while exporting a table.
	 *
	 * @return int
	 */
	public static function rows_per_query(): int {
		/**
		 * Filters how many rows are read per query while the database is exported.
		 *
		 * @param int $rows Default 500. Between 10 and 10000.
		 */
		return max( 10, min( 10000, (int) apply_filters( 'update_rehearsal_rows_per_query', 500 ) ) );
	}

	/**
	 * Seconds one bundle step may run.
	 *
	 * @return int
	 */
	public static function step_seconds(): int {
		/**
		 * Filters how long one request of the bundle build runs before it hands back.
		 *
		 * @param int $seconds Default 8. Between 1 and 60.
		 */
		return max( 1, min( 60, (int) apply_filters( 'update_rehearsal_step_seconds', 8 ) ) );
	}

	/**
	 * Seconds a finished or abandoned bundle stays on disk.
	 *
	 * @return int
	 */
	public static function bundle_lifetime(): int {
		/**
		 * Filters how long bundle files stay in the work folder before the clean-up removes them.
		 *
		 * @param int $seconds Default 1 hour. At least 5 minutes.
		 */
		return max( 300, (int) apply_filters( 'update_rehearsal_bundle_lifetime', HOUR_IN_SECONDS ) );
	}

	/**
	 * Most extra copies a rehearsal of several updates may start to find which one breaks it.
	 *
	 * @return int Zero turns the search off.
	 */
	public static function bisect_runs(): int {
		/**
		 * Filters how many extra copies the search for the update that breaks the
		 * site may start. Each one loads the whole bundle again, so it costs time.
		 *
		 * @param int $runs Default 8. Zero turns the search off, at most 20.
		 */
		return max( 0, min( 20, (int) apply_filters( 'update_rehearsal_bisect_runs', 8 ) ) );
	}

	/**
	 * Address of Playground's remote.html.
	 *
	 * @return string
	 */
	public static function playground_remote_url(): string {
		/**
		 * Filters the Playground remote.html the rehearsal boots, for a self-hosted Playground.
		 *
		 * @param string $url Default https://playground.wordpress.net/remote.html.
		 */
		$url = esc_url_raw( (string) apply_filters( 'update_rehearsal_playground_remote_url', self::REMOTE_URL ), array( 'https', 'http' ) );

		return '' !== $url ? $url : self::REMOTE_URL;
	}

	/**
	 * PHP versions offered for a PHP rehearsal.
	 *
	 * @return string[]
	 */
	public static function php_versions(): array {
		/**
		 * Filters the PHP versions offered for the copy. Playground runs 7.4 to 8.5.
		 *
		 * @param array $versions Major.minor versions, such as 8.4.
		 */
		$versions = (array) apply_filters( 'update_rehearsal_php_versions', self::PHP_VERSIONS );
		$clean    = array();
		foreach ( $versions as $version ) {
			if ( is_string( $version ) && preg_match( '/^\d\.\d$/', $version ) ) {
				$clean[] = (string) $version;
			}
		}

		return $clean ? array_values( array_unique( $clean ) ) : self::PHP_VERSIONS;
	}

	/**
	 * Drop-in file names that stay out of the copy.
	 *
	 * @return string[]
	 */
	public static function dropins_to_skip(): array {
		/**
		 * Filters the drop-ins left out of the copy. db.php is always left out.
		 *
		 * @param string[] $files File names in wp-content.
		 */
		$files   = (array) apply_filters( 'update_rehearsal_dropins_to_skip', self::DROPINS_TO_SKIP );
		$files   = array_filter( array_map( 'strval', array_filter( $files, 'is_scalar' ) ) );
		$files[] = 'db.php';

		return array_values( array_unique( array_map( 'basename', $files ) ) );
	}

	/**
	 * Files and folders never copied from plugins and themes.
	 *
	 * @return string[]
	 */
	public static function skipped_paths(): array {
		/**
		 * Filters the files and folders left out of plugin and theme folders. Each
		 * entry is a name or a shell pattern such as *.zip, matched wherever it
		 * appears; with a leading slash, such as /tests, it matches from the top
		 * of the plugin or theme folder only.
		 *
		 * @param string[] $patterns Default .git, .svn, .hg, .github, .wordpress-org, node_modules, .DS_Store, *.zip, /tests, /test, error_log, *.log, .env*, *.sql, *.bak, *.sqlite, wp-config*.php and .htpasswd.
		 */
		$names = (array) apply_filters( 'update_rehearsal_skipped_paths', self::SKIPPED_PATHS );

		return array_values( array_filter( array_map( 'strval', array_filter( $names, 'is_scalar' ) ) ) );
	}

	/**
	 * Whether Composer packages installed only for development stay out of the copy.
	 *
	 * @return bool
	 */
	public static function skip_dev_packages(): bool {
		/**
		 * Filters whether the copy leaves out Composer packages a plugin or theme
		 * installed for development only (the dev-package-names in its
		 * vendor/composer/installed.json), such as PHPUnit or PHPCS in a
		 * checkout. Files their autoloader loads at start are kept.
		 *
		 * @param bool $skip Default true.
		 */
		return (bool) apply_filters( 'update_rehearsal_skip_dev_packages', true );
	}

	/**
	 * How much of each kind of file is left once zipped, for the size estimate.
	 *
	 * @return array<string, float> Extension (or database, default) => share left, 0.01 to 1.
	 */
	public static function pack_ratios(): array {
		/**
		 * Filters how much of each kind of file the estimate expects to be left
		 * once zipped. Keys are lower-case file extensions, plus database (the
		 * tables) and default (any other file). 0.25 means a quarter of the size.
		 *
		 * @param array $ratios Extension => share left. Default: text about 0.25, images and archives 1.
		 */
		$ratios = (array) apply_filters( 'update_rehearsal_pack_ratios', self::PACK_RATIOS );
		$clean  = array();
		foreach ( $ratios as $key => $ratio ) {
			if ( is_numeric( $ratio ) ) {
				$clean[ strtolower( (string) $key ) ] = max( 0.01, min( 1.0, (float) $ratio ) );
			}
		}

		return $clean + array(
			'database' => self::PACK_RATIOS['database'],
			'default'  => self::PACK_RATIOS['default'],
		);
	}

	/**
	 * Seconds a code size measurement is reused before the next one.
	 *
	 * @return int
	 */
	public static function estimate_lifetime(): int {
		/**
		 * Filters how long the measured size of the plugin and theme code is kept.
		 * It is also cleared when plugins or themes are installed, updated,
		 * turned on or off, and when the settings change.
		 *
		 * @param int $seconds Default 1 day. At least 1 minute.
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'update_rehearsal_estimate_lifetime', DAY_IN_SECONDS ) );
	}

	/**
	 * Option name patterns (SQL LIKE) whose rows stay out of the copy.
	 *
	 * @return string[]
	 */
	public static function excluded_options(): array {
		/**
		 * Filters the options left out of the copy, as SQL LIKE patterns.
		 * The plugin's own options stay out whatever this returns.
		 *
		 * @param string[] $patterns Default transients and site transients.
		 */
		$patterns   = (array) apply_filters( 'update_rehearsal_excluded_options', array( '\_transient\_%', '\_site\_transient\_%' ) );
		$patterns   = array_values( array_filter( array_map( 'strval', array_filter( $patterns, 'is_scalar' ) ) ) );
		$patterns[] = 'update\_rehearsal\_%';

		return array_values( array_unique( $patterns ) );
	}

	/**
	 * Post types whose posts and meta stay out of the copy, because each post is a person's message.
	 *
	 * @return string[]
	 */
	public static function excluded_post_types(): array {
		/**
		 * Filters the post types left out of the copy, with their meta. The defaults are
		 * the messages Flamingo stores for Contact Form 7, one post per message or contact.
		 * Return an empty array to copy them.
		 *
		 * @param string[] $types Default flamingo_inbound, flamingo_outbound and flamingo_contact.
		 */
		$types = (array) apply_filters( 'update_rehearsal_excluded_post_types', array( 'flamingo_inbound', 'flamingo_outbound', 'flamingo_contact' ) );

		return array_values( array_unique( array_filter( array_map( 'strval', array_filter( $types, 'is_scalar' ) ) ) ) );
	}

	/**
	 * PHP error messages that never count against an update.
	 *
	 * @return string[]
	 */
	public static function ignored_errors(): array {
		/**
		 * Filters errors that never count against an update. Each entry is plain
		 * text found in the message or file path, or a regular expression
		 * between slashes, such as "/^Deprecated: .* in .*my-theme/".
		 *
		 * @param string[] $patterns Default: notices WordPress Playground itself causes.
		 */
		$patterns = (array) apply_filters(
			'update_rehearsal_ignored_errors',
			array(
				// Playground's WordPress build has no minified theme style files.
				'Unable to read the "path" key',
				'/wordpress/wp-content/db.php',
				'/wordpress/wp-content/mu-plugins/0-update-rehearsal.php',
				'sqlite-database-integration',
			)
		);

		return array_values( array_filter( array_map( 'strval', array_filter( $patterns, 'is_scalar' ) ) ) );
	}

	/**
	 * Regular expressions whose matches are removed from HTML before before and after are compared.
	 *
	 * @return string[]
	 */
	public static function normalise_html(): array {
		/**
		 * Filters the patterns removed from each page before the before and after
		 * HTML are compared. JavaScript regular expression sources, applied with
		 * the g and i flags.
		 *
		 * @param string[] $patterns Default: nonces, cache-busting versions, times and random IDs.
		 */
		$patterns = (array) apply_filters(
			'update_rehearsal_normalise_html',
			array(
				'(?:_wpnonce|_ajax_nonce|nonce)(["\']?\s*[:=]\s*["\']?)[a-f0-9]{10}',
				'[?&](?:ver|v|version|time|t)=[\w.-]+',
				'<input[^>]+name=["\'](?:_wpnonce|_wp_http_referer)["\'][^>]*>',
				'\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:[+-]\d{2}:?\d{2}|Z)?',
				'wp-(?:container|elements|duotone)-[\w-]*[a-f0-9]{8,}',
				'<!--[^>]*?(?:generated|queries|seconds|cache)[^>]*?-->',
			)
		);

		return array_values( array_filter( array_map( 'strval', array_filter( $patterns, 'is_scalar' ) ) ) );
	}

	/**
	 * Folder where bundles are built when nothing else is set: update-rehearsal/ in the uploads folder.
	 *
	 * @return string With a trailing slash. The system temp folder only when the uploads folder is unusable.
	 */
	public static function default_work_dir(): string {
		$base = self::uploads_dir();

		return '' !== $base ? $base . 'update-rehearsal/' : get_temp_dir() . 'update-rehearsal/';
	}

	/**
	 * Folder where bundles are built.
	 *
	 * @return string With a trailing slash.
	 */
	public static function work_dir(): string {
		$default = self::default_work_dir();

		/**
		 * Filters the folder where bundles are built. Each bundle gets a folder with a
		 * random name inside it, removed after the rehearsal or within the hour.
		 *
		 * A folder inside the WordPress folder or wp-content, other than the uploads
		 * folder, is ignored: a web server could hand its files out. Use a folder
		 * outside the web root.
		 *
		 * @param string $dir Default update-rehearsal/ in the uploads folder.
		 */
		$dir     = trailingslashit( (string) apply_filters( 'update_rehearsal_work_dir', $default ) );
		$uploads = self::uploads_dir();
		if ( '/' === $dir || ( self::on_the_web( $dir ) && ( '' === $uploads || 0 !== strpos( wp_normalize_path( $dir ), $uploads ) ) ) ) {
			return $default;
		}

		return $dir;
	}

	/**
	 * Whether the work folder is reachable by a web request, so the access rules are all that guard it.
	 *
	 * @param string|null $dir Folder, or null for the work folder.
	 * @return bool
	 */
	public static function work_dir_on_the_web( ?string $dir = null ): bool {
		return self::on_the_web( null === $dir ? self::work_dir() : $dir );
	}

	/**
	 * The uploads folder of the main site.
	 *
	 * @return string With a trailing slash, or '' when it is not usable.
	 */
	private static function uploads_dir(): string {
		$uploads = wp_upload_dir( null, false );

		return empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ? trailingslashit( wp_normalize_path( (string) $uploads['basedir'] ) ) : '';
	}

	/**
	 * Whether a folder is inside the WordPress folder or wp-content.
	 *
	 * @param string $dir Folder.
	 * @return bool
	 */
	private static function on_the_web( string $dir ): bool {
		$dir = trailingslashit( wp_normalize_path( $dir ) );
		foreach ( array( ABSPATH, WP_CONTENT_DIR ) as $root ) {
			if ( 0 === strpos( $dir, trailingslashit( wp_normalize_path( $root ) ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * How many WordPress.org results a search shows.
	 *
	 * @return int
	 */
	public static function search_results(): int {
		/**
		 * Filters how many plugins a WordPress.org search shows on the Add a plugin pane.
		 *
		 * @param int $count Default 8. Between 1 and 30.
		 */
		return max( 1, min( 30, (int) apply_filters( 'update_rehearsal_search_results', 8 ) ) );
	}

	/**
	 * Largest zip file that can be chosen in the browser to rehearse adding it.
	 *
	 * @return int Bytes.
	 */
	public static function upload_max_bytes(): int {
		/**
		 * Filters the size limit of a plugin zip chosen in the browser. The file
		 * stays in the browser and the copy, so it does not count against the bundle limit.
		 *
		 * @param int $bytes Default 25 MB. At least 1 MB.
		 */
		return max( self::MB, (int) apply_filters( 'update_rehearsal_upload_max_bytes', 25 * self::MB ) );
	}

	/**
	 * How many front-end files a rehearsal of adding a plugin measures.
	 *
	 * @return int
	 */
	public static function asset_limit(): int {
		/**
		 * Filters how many new scripts and stylesheets a rehearsal of adding a
		 * plugin requests to measure their size. The rest are listed without a size.
		 *
		 * @param int $limit Default 40. Between 1 and 200.
		 */
		return max( 1, min( 200, (int) apply_filters( 'update_rehearsal_asset_limit', 40 ) ) );
	}

	/**
	 * How many past rehearsals the Rehearse tab lists.
	 *
	 * @return int
	 */
	public static function recent_limit(): int {
		/**
		 * Filters how many recent rehearsals the Rehearse tab lists, with a Run again link.
		 *
		 * @param int $limit Default 10. Between 1 and 50.
		 */
		return max( 1, min( 50, (int) apply_filters( 'update_rehearsal_recent_limit', 10 ) ) );
	}

	/**
	 * What leaving a table out of the copy hides, by name.
	 *
	 * @param string $table Table name.
	 * @return string One sentence.
	 */
	public static function table_note( string $table ): string {
		$notes = array(
			'/(?:^|_)(?:sessions?)$/i'          => __( 'Logged-in sessions and carts are empty in the copy.', 'update-rehearsal' ),
			'/(?:^|_)(?:logs?|log_\w+)$/i'      => __( 'Log screens show nothing in the copy.', 'update-rehearsal' ),
			'/(?:analytics|stats|statistics|visits|hits|events|tracking)/i' => __( 'Reports and counters that read it show zero in the copy.', 'update-rehearsal' ),
			'/(?:actionscheduler|queue|jobs)/i' => __( 'Scheduled and queued jobs are missing in the copy.', 'update-rehearsal' ),
		);

		/**
		 * Filters the notes that say what leaving a table out hides, as
		 * pattern (a regular expression matched against the table name) => sentence.
		 *
		 * @param string[] $notes Default notes for sessions, logs, analytics and job queues.
		 * @param string   $table The table.
		 */
		$notes = (array) apply_filters( 'update_rehearsal_table_notes', $notes, $table );
		foreach ( $notes as $pattern => $note ) {
			if ( is_string( $pattern ) && 1 === @preg_match( $pattern, $table ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A filtered pattern may be invalid.
				return (string) $note;
			}
		}

		return __( 'Pages that read this table show no data from it in the copy.', 'update-rehearsal' );
	}
}
