<?php
/**
 * `wp update-rehearsal` commands.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Cli;

use AryanX\Axle\UpdateRehearsal\Bundle\Builder;
use AryanX\Axle\UpdateRehearsal\Bundle\Estimate;
use AryanX\Axle\UpdateRehearsal\Checks;
use AryanX\Axle\UpdateRehearsal\Rehearsals;
use AryanX\Axle\UpdateRehearsal\Restore\Restorer;
use AryanX\Axle\UpdateRehearsal\Queue;
use AryanX\Axle\UpdateRehearsal\Settings;
use AryanX\Axle\UpdateRehearsal\Updates;
use AryanX\Axle\UpdateRehearsal\Watcher;

defined( 'ABSPATH' ) || exit;

/**
 * Size estimate, bundles for @wp-playground/cli, pending updates, past reports and settings.
 *
 * Running a rehearsal itself needs a browser: the copy runs in WordPress
 * Playground. A bundle from `wp update-rehearsal bundle` can run in
 *
 * @wp-playground/cli instead, for CI.
 */
final class Command {

	/**
	 * Rehearsal queue.
	 *
	 * @var Queue|null
	 */
	private ?Queue $queue;

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Size estimate.
	 *
	 * @var Estimate
	 */
	private Estimate $estimate;

	/**
	 * Bundle builder.
	 *
	 * @var Builder
	 */
	private Builder $builder;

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
	 * Backup sets.
	 *
	 * @var Restorer|null
	 */
	private ?Restorer $restorer;

	/**
	 * Sets up the command.
	 *
	 * @param Settings   $settings   Saved settings.
	 * @param Estimate   $estimate   Size estimate.
	 * @param Builder    $builder    Bundle builder.
	 * @param Updates    $updates    Pending updates.
	 * @param Rehearsals $rehearsals Stored reports.
	 * @param Restorer   $restorer   Backup sets.
	 * @param Queue|null $queue      Rehearsal queue.
	 */
	public function __construct( Settings $settings, Estimate $estimate, Builder $builder, Updates $updates, Rehearsals $rehearsals, ?Restorer $restorer = null, ?Queue $queue = null ) {
		$this->queue      = $queue;
		$this->restorer   = $restorer;
		$this->settings   = $settings;
		$this->estimate   = $estimate;
		$this->builder    = $builder;
		$this->updates    = $updates;
		$this->rehearsals = $rehearsals;
	}

	/**
	 * Shows how big a copy of this site would be, table by table.
	 *
	 * ## OPTIONS
	 *
	 * [--fresh]
	 * : Measure the plugin and theme code again instead of using the stored size.
	 *
	 * [--format=<format>]
	 * : table lists the tables, json and yaml give the whole estimate.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - csv
	 *   - json
	 *   - yaml
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp update-rehearsal estimate
	 *     wp update-rehearsal estimate --fresh --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function estimate( array $args, array $assoc_args ): void {
		$estimate = $this->estimate->get( true, ! empty( $assoc_args['fresh'] ) );
		$format   = (string) ( $assoc_args['format'] ?? 'table' );
		if ( in_array( $format, array( 'json', 'yaml' ), true ) ) {
			\WP_CLI\Utils\format_items( $format, array( $estimate ), array_keys( $estimate ) );
			return;
		}

		$rows = array();
		foreach ( $estimate['tables'] as $table ) {
			$rows[] = array(
				'table' => $table['name'],
				'rows'  => $table['rows'],
				'size'  => size_format( $table['bytes'], 1 ),
				'copy'  => 'full' === $table['mode'] ? 'full' : 'structure only (' . $table['reason'] . ')',
			);
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'table', 'rows', 'size', 'copy' ) );

		$line = sprintf( 'Database %s and code %s on disk, about %s once zipped. Limit %s.', size_format( $estimate['database_bytes'], 1 ), size_format( $estimate['code_bytes'], 1 ), size_format( $estimate['total_bytes'], 1 ), size_format( $estimate['max_bytes'], 1 ) );
		if ( 'table' === $format ) {
			if ( $estimate['over_limit'] ) {
				\WP_CLI::warning( $line . ' ' . $estimate['message'] );
				if ( ! empty( $estimate['sample'] ) ) {
					\WP_CLI::log( sprintf( 'A sample: about %1$s of %2$s posts and %3$s of %4$s orders, %5$s once zipped. Build it with `wp update-rehearsal bundle --sample`.', number_format_i18n( $estimate['sample']['posts'] ), number_format_i18n( $estimate['sample']['posts_total'] ), number_format_i18n( $estimate['sample']['orders'] ), number_format_i18n( $estimate['sample']['orders_total'] ), size_format( $estimate['sample']['bytes'], 1 ) ) );
				}
			} else {
				\WP_CLI::log( $line );
			}
			if ( ! empty( $estimate['skipped_file'] ) ) {
				\WP_CLI::log( sprintf( 'Biggest file left out: %s (%s).', $estimate['skipped_file']['name'], size_format( $estimate['skipped_file']['bytes'], 1 ) ) );
			}
		}
	}

	/**
	 * Writes a bundle zip: the database, code, update packages and a Blueprint
	 * that loads them into @wp-playground/cli.
	 *
	 * ## OPTIONS
	 *
	 * [--output=<file>]
	 * : Zip file to write.
	 * ---
	 * default: update-rehearsal-bundle.zip
	 * ---
	 *
	 * [--updates=<keys>]
	 * : Updates to include: all, none, or keys from `wp update-rehearsal updates`, comma-separated. Default all, or none when --add, --remove or --delete is given.
	 *
	 * [--add=<slugs>]
	 * : Rehearse adding plugins from WordPress.org: slugs, comma-separated. Then no updates are included unless you ask with --updates.
	 *
	 * [--remove=<plugins>]
	 * : Rehearse deactivating plugins: plugin files such as akismet/akismet.php, or folders such as akismet, comma-separated.
	 *
	 * [--delete=<plugins>]
	 * : Rehearse deactivating and deleting plugins, written like --remove.
	 *
	 * [--backup=<id>]
	 * : Build the bundle from an UpdraftPlus backup instead of this site, to rehearse restoring it. IDs: `wp update-rehearsal backups`. The other item options are ignored.
	 *
	 * [--sample]
	 * : When the site is over the size limit, copy a sample of the content instead of refusing. Under the limit everything is copied.
	 *
	 * [--php=<version>]
	 * : PHP version the Blueprint asks for, such as 8.4. Default: the version this site runs.
	 *
	 * ## EXAMPLES
	 *
	 *     wp update-rehearsal bundle --add=hello-dolly --output=bundle.zip
	 *     wp update-rehearsal bundle --delete=akismet/akismet.php --output=bundle.zip
	 *     wp update-rehearsal bundle --output=bundle.zip
	 *     unzip -q bundle.zip -d bundle
	 *     npx @wp-playground/cli@latest server --mount=./bundle:/urh --blueprint=./bundle/blueprint.json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function bundle( array $args, array $assoc_args ): void {
		$output  = (string) ( $assoc_args['output'] ?? 'update-rehearsal-bundle.zip' );
		$adds    = $this->list_option( $assoc_args, 'add' );
		$removes = $this->list_option( $assoc_args, 'remove' );
		$deletes = $this->list_option( $assoc_args, 'delete' );
		$ops     = $adds || $removes || $deletes;
		$updates = (string) ( $assoc_args['updates'] ?? ( $ops ? 'none' : 'all' ) );
		if ( 'all' === $updates ) {
			$keys = array_column( $this->updates->pending(), 'key' );
		} elseif ( 'none' === $updates ) {
			$keys = array();
		} else {
			$keys = array_filter( array_map( 'trim', explode( ',', $updates ) ) );
		}
		foreach ( $adds as $slug ) {
			$keys[] = 'install:' . sanitize_key( $slug );
		}
		foreach ( $removes as $plugin ) {
			$keys[] = 'deactivate:' . $this->plugin_file( $plugin );
		}
		foreach ( $deletes as $plugin ) {
			$keys[] = 'delete:' . $this->plugin_file( $plugin );
		}

		$backup = (string) ( $assoc_args['backup'] ?? '' );

		$manifest = $this->builder->build(
			array(
				'items'  => '' === $backup ? $keys : array(),
				'php'    => (string) ( $assoc_args['php'] ?? '' ),
				'user'   => get_current_user_id(),
				'backup' => $backup,
				'sample' => ! empty( $assoc_args['sample'] ),
			),
			$output,
			static function ( array $progress ): void {
				\WP_CLI::debug( $progress['message'], 'update-rehearsal' );
			}
		);
		if ( is_wp_error( $manifest ) ) {
			\WP_CLI::error( $manifest->get_error_message() );
		}

		$titles = array();
		foreach ( (array) ( $manifest['updates'] ?? array() ) as $item ) {
			$titles[] = 'update' === \AryanX\Axle\UpdateRehearsal\Operations::kind_of_type( (string) $item['type'] ) ? $item['name'] . ' ' . $item['to'] : \AryanX\Axle\UpdateRehearsal\Report::item_title( $item );
		}
		if ( ! empty( $manifest['sample'] ) ) {
			\WP_CLI::warning( \AryanX\Axle\UpdateRehearsal\Report::sample_line( $manifest['sample'] ) . ' A pass on this bundle is not a pass on the whole site.' );
		}
		\WP_CLI::success(
			sprintf(
				'Wrote %s (%s). Updates: %s.',
				$output,
				size_format( (int) filesize( $output ), 1 ),
				$titles ? implode( ', ', $titles ) : 'none'
			)
		);
	}

	/**
	 * Searches WordPress.org for a plugin to rehearse adding.
	 *
	 * ## OPTIONS
	 *
	 * <term>
	 * : Name or slug.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or ids.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp update-rehearsal search "hello dolly"
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function search( array $args, array $assoc_args ): void {
		$found = $this->updates->operations()->search( (string) ( $args[0] ?? '' ) );
		if ( is_wp_error( $found ) ) {
			\WP_CLI::error( $found->get_error_message() );
		}
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_column( $found, 'slug' ) ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $found, array( 'slug', 'name', 'version', 'installs', 'installed' ) );
	}

	/**
	 * A comma-separated option as a list.
	 *
	 * @param array  $assoc_args Named arguments.
	 * @param string $name       Option name.
	 * @return string[]
	 */
	private function list_option( array $assoc_args, string $name ): array {
		return array_values( array_filter( array_map( 'trim', explode( ',', (string) ( $assoc_args[ $name ] ?? '' ) ) ) ) );
	}

	/**
	 * An installed plugin's file from a file or a folder name.
	 *
	 * @param string $plugin akismet/akismet.php or akismet.
	 * @return string
	 */
	private function plugin_file( string $plugin ): string {
		foreach ( $this->updates->operations()->installed() as $installed ) {
			if ( $installed['file'] === $plugin || $installed['slug'] === $plugin ) {
				return $installed['file'];
			}
		}

		return $plugin;
	}

	/**
	 * Lists the pending plugin, theme and core updates, with their latest rehearsal.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp update-rehearsal updates
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function updates( array $args, array $assoc_args ): void {
		$rows = array();
		$seen = get_option( Watcher::OPTION, array() );
		foreach ( $this->updates->pending() as $item ) {
			$latest = $this->rehearsals->latest( $item['key'], $item['to'] );
			$first  = is_array( $seen ) && isset( $seen[ $item['key'] ]['to'], $seen[ $item['key'] ]['time'] ) && (string) $seen[ $item['key'] ]['to'] === $item['to'] ? (int) $seen[ $item['key'] ]['time'] : 0;
			$rows[] = array(
				'key'        => $item['key'],
				'name'       => $item['name'],
				'from'       => $item['from'],
				'to'         => $item['to'],
				'first_seen' => $first ? gmdate( 'Y-m-d H:i:s', $first ) : '',
				'rehearsed'  => $latest ? gmdate( 'Y-m-d H:i:s', $latest['time'] ) : '',
				'verdict'    => $latest ? $latest['verdict'] . ( ! empty( $latest['sample'] ) ? ' (sample)' : '' ) : '',
				'rehearsal'  => $latest ? $latest['id'] : '',
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'key', 'name', 'from', 'to', 'first_seen', 'rehearsed', 'verdict', 'rehearsal' ) );
	}

	/**
	 * Lists the checkout and forms a rehearsal can try on the copy.
	 *
	 * The copy places the test order and sends each form in the browser, so this
	 * only lists what is on offer. Nothing is submitted by this command.
	 *
	 * The capabilities of the user in WP-CLI's global --user decide what is
	 * listed. Without it, nothing is listed.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp update-rehearsal checks --user=admin
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function checks( array $args, array $assoc_args ): void {
		$rows = array();
		if ( Checks::has_checkout() && Checks::can_checkout() ) {
			$rows[] = array(
				'key'    => 'checkout',
				'name'   => 'Place a test order',
				'plugin' => 'WooCommerce',
			);
		}
		foreach ( Checks::forms() as $form ) {
			$rows[] = array(
				'key'    => $form['key'],
				'name'   => $form['name'],
				'plugin' => $form['plugin_name'],
			);
		}
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $rows, array( 'key', 'name', 'plugin' ) );
	}

	/**
	 * Lists past rehearsals, newest first.
	 *
	 * ## OPTIONS
	 *
	 * [--verdict=<verdict>]
	 * : green, amber, red, failed or stopped.
	 *
	 * [--per-page=<n>]
	 * : Rehearsals per page.
	 * ---
	 * default: 20
	 * ---
	 *
	 * [--page=<n>]
	 * : Page.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--kind=<kind>]
	 * : update, add or remove.
	 *
	 * [--fields=<fields>]
	 * : Comma-separated fields. Default id,date,title,verdict,user. Also: kind, status, pages, problems, error.
	 *
	 * [--format=<format>]
	 * : table, csv, json, yaml, ids or count.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp update-rehearsal list --verdict=red
	 *
	 * @subcommand list
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list_rehearsals( array $args, array $assoc_args ): void {
		$found = $this->rehearsals->list(
			array(
				'verdict'  => (string) ( $assoc_args['verdict'] ?? '' ),
				'kind'     => (string) ( $assoc_args['kind'] ?? '' ),
				'per_page' => (int) ( $assoc_args['per-page'] ?? 20 ),
				'page'     => (int) ( $assoc_args['page'] ?? 1 ),
			)
		);

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_column( $found['items'], 'id' ) ) );
			return;
		}
		$fields = isset( $assoc_args['fields'] ) ? array_map( 'trim', explode( ',', (string) $assoc_args['fields'] ) ) : array( 'id', 'date', 'title', 'verdict', 'user' );
		\WP_CLI\Utils\format_items( $format, $found['items'], $fields );
	}

	/**
	 * Shows one rehearsal: the verdict, the reasons, and each page before and after.
	 *
	 * ## OPTIONS
	 *
	 * <id>
	 * : Rehearsal ID from `wp update-rehearsal list`.
	 *
	 * [--format=<format>]
	 * : table, json or yaml. json and yaml give the full report.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp update-rehearsal show 42
	 *     wp update-rehearsal show 42 --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function show( array $args, array $assoc_args ): void {
		$item = $this->rehearsals->get( (int) ( $args[0] ?? 0 ) );
		if ( ! $item ) {
			\WP_CLI::error( 'That rehearsal does not exist.' );
		}

		$format = (string) ( $assoc_args['format'] ?? 'table' );
		if ( 'table' !== $format ) {
			\WP_CLI::print_value( $item, array( 'format' => $format ) );
			return;
		}

		$report = (array) $item['report'];
		\WP_CLI::log( sprintf( '%s: %s (%s, %s)', $item['title'], strtoupper( '' !== $item['verdict'] ? $item['verdict'] : 'failed' ), $item['date'], $item['user'] ) );
		if ( ! empty( $report['sample'] ) ) {
			\WP_CLI::log( \AryanX\Axle\UpdateRehearsal\Report::sample_line( (array) $report['sample'] ) );
		}
		foreach ( (array) ( $report['reasons'] ?? array() ) as $reason ) {
			\WP_CLI::log( '- ' . $reason );
		}
		if ( ! empty( $report['error'] ) ) {
			\WP_CLI::log( 'Error: ' . $report['error'] );
		}

		$rows = array();
		foreach ( (array) ( $report['urls'] ?? array() ) as $url ) {
			$rows[] = array(
				'page'       => $url['path'],
				'before'     => $url['before']['status'] . ' ' . $url['before']['ms'] . 'ms',
				'after'      => $url['after']['status'] . ' ' . $url['after']['ms'] . 'ms',
				'new_errors' => $url['errors'],
				'changed'    => ! empty( $url['diff']['changed'] ) ? 'yes' : 'no',
				'verdict'    => $url['verdict'],
			);
		}
		if ( $rows ) {
			\WP_CLI\Utils\format_items( 'table', $rows, array( 'page', 'before', 'after', 'new_errors', 'changed', 'verdict' ) );
		}

		$errors = array();
		foreach ( (array) ( $report['errors'] ?? array() ) as $error ) {
			$errors[] = array(
				'source'  => $error['source']['name'],
				'level'   => $error['level'],
				'message' => $error['message'],
				'count'   => $error['count'],
			);
		}
		if ( $errors ) {
			\WP_CLI\Utils\format_items( 'table', $errors, array( 'source', 'level', 'message', 'count' ) );
		}
	}

	/**
	 * Shows or changes the settings.
	 *
	 * ## OPTIONS
	 *
	 * [--scrub-users=<on|off>]
	 * : Replace user emails and password hashes in the copy.
	 *
	 * [--inactive-plugins=<on|off>]
	 * : Copy inactive plugins too.
	 *
	 * [--include-tables=<tables>]
	 * : Comma-separated tables to copy in full even when they are big or look like logs. Empty to clear.
	 *
	 * [--skip-tables=<tables>]
	 * : Comma-separated tables to leave out of the copy by choice (copied without their rows). Empty to clear.
	 *
	 * [--role-checks=<on|off>]
	 * : Also check the dashboard and posts list as an editor, and My account as a customer when WooCommerce is active.
	 *
	 * [--steps=<steps>]
	 * : Steps to run in the copy, separated by semicolons: a path, a role and a path such as editor:/wp-admin/edit.php, or search:coffee. Empty to clear.
	 *
	 * [--extra-urls=<paths>]
	 * : Comma-separated extra pages to check, such as /shop/,/contact/. Empty to clear.
	 *
	 * [--retention-days=<n>]
	 * : Days reports are kept.
	 *
	 * [--queue-updates=<on|off>]
	 * : Queue new updates, to start when someone next opens Update Rehearsal.
	 *
	 * [--format=<format>]
	 * : table, json or yaml.
	 * ---
	 * default: table
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp update-rehearsal settings --include-tables=wp_wc_orders --extra-urls=/shop/,/cart/
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function settings( array $args, array $assoc_args ): void {
		$changes = array();
		foreach ( array(
			'scrub-users'      => 'scrub_users',
			'inactive-plugins' => 'include_inactive',
			'queue-updates'    => 'queue_updates',
		) as $flag => $key ) {
			if ( isset( $assoc_args[ $flag ] ) ) {
				$changes[ $key ] = in_array( strtolower( (string) $assoc_args[ $flag ] ), array( 'on', '1', 'yes', 'true' ), true );
			}
		}
		if ( isset( $assoc_args['include-tables'] ) ) {
			$changes['include_tables'] = Settings::table_names( explode( ',', (string) $assoc_args['include-tables'] ) );
		}
		if ( isset( $assoc_args['skip-tables'] ) ) {
			$changes['skip_tables'] = Settings::table_names( explode( ',', (string) $assoc_args['skip-tables'] ) );
		}
		if ( isset( $assoc_args['role-checks'] ) ) {
			$changes['role_checks'] = in_array( strtolower( (string) $assoc_args['role-checks'] ), array( 'on', '1', 'yes', 'true' ), true );
		}
		if ( isset( $assoc_args['steps'] ) ) {
			$changes['check_steps'] = Settings::steps( explode( ';', (string) $assoc_args['steps'] ) );
		}
		if ( isset( $assoc_args['extra-urls'] ) ) {
			$changes['extra_urls'] = Settings::paths( explode( ',', (string) $assoc_args['extra-urls'] ) );
		}
		if ( isset( $assoc_args['retention-days'] ) ) {
			$changes['retention_days'] = max( 1, (int) $assoc_args['retention-days'] );
		}
		if ( $changes ) {
			$this->settings->save( $changes );
			wp_cache_delete( 'tables', 'update_rehearsal' );
			\WP_CLI::success( 'Settings saved.' );
		}

		$all = $this->settings->all();
		$row = array(
			'scrub_users'      => $all['scrub_users'] ? 'on' : 'off',
			'inactive_plugins' => $all['include_inactive'] ? 'on' : 'off',
			'include_tables'   => implode( ',', $all['include_tables'] ),
			'skip_tables'      => implode( ',', $all['skip_tables'] ),
			'role_checks'      => $all['role_checks'] ? 'on' : 'off',
			'steps'            => implode( ';', $all['check_steps'] ),
			'extra_urls'       => implode( ',', $all['extra_urls'] ),
			'retention_days'   => $all['retention_days'],
			'queue_updates'    => $all['queue_updates'] ? 'on' : 'off',
		);
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), array( $row ), array_keys( $row ) );
	}
	/**
	 * Lists or cancels the rehearsal queued for the next visit to Update Rehearsal.
	 *
	 * ## OPTIONS
	 *
	 * [--cancel]
	 * : Cancel everything queued.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - count
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function queue( array $args, array $assoc_args ): void {
		if ( ! empty( $assoc_args['cancel'] ) ) {
			$removed = $this->queue ? $this->queue->cancel() : array();
			\WP_CLI::success( sprintf( '%d queued updates cancelled.', count( $removed ) ) );
			return;
		}
		$items = $this->queue ? $this->queue->items() : array();
		\WP_CLI\Utils\format_items( (string) ( $assoc_args['format'] ?? 'table' ), $items, array( 'key', 'name', 'to' ) );
	}

	/**
	 * Lists the UpdraftPlus backup sets that can be rehearsed with `bundle --backup=<id>`.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 *   - csv
	 *   - yaml
	 *   - ids
	 *   - count
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function backups( array $args, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$sets   = $this->restorer ? array_values( $this->restorer->sets() ) : array();
		$rows   = array_map(
			static function ( array $set ): array {
				return array(
					'id'      => $set['id'],
					'date'    => $set['date'],
					'size'    => size_format( $set['bytes'], 1 ),
					'problem' => $set['problem'],
				);
			},
			$sets
		);
		if ( 'ids' === $format ) {
			\WP_CLI::line( implode( ' ', array_column( $rows, 'id' ) ) );
			return;
		}
		\WP_CLI\Utils\format_items( $format, $rows, array( 'id', 'date', 'size', 'problem' ) );
	}
}
