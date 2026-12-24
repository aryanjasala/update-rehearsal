<?php
/**
 * Database export for the rehearsal copy.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Bundle;

use AryanX\Axle\UpdateRehearsal\Limits;
use AryanX\Axle\UpdateRehearsal\Rehearsals;
use AryanX\Axle\UpdateRehearsal\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the tables, decides which go into the copy in full and which as
 * structure only, and writes them as SQL, one statement per line.
 *
 * One statement per line keeps the importer in the copy simple: it reads a
 * line, runs it, and notes the error against the table it belongs to.
 */
class Database {

	/**
	 * WordPress core tables, without the prefix. These always go in full.
	 */
	public const CORE = array( 'posts', 'postmeta', 'options', 'users', 'usermeta', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships', 'comments', 'commentmeta', 'links' );

	/**
	 * Network tables a single-site copy of the main site does not use.
	 */
	private const NETWORK = array( 'blogs', 'blogmeta', 'site', 'sitemeta', 'signups', 'registration_log', 'blog_versions' );

	/**
	 * Name patterns of tables that hold sessions or logs: copied as structure only.
	 */
	private const NOISE = '/(?:^|_)(?:sessions?|logs?)$/i';

	/**
	 * Name patterns of form plugins' entry tables: copied as structure only, so a person's message is not in the copy.
	 * The structure stays, so the form checks still record an entry made inside the copy.
	 */
	private const ENTRIES = '/(?:^|_)(?:gf_entry(?:_meta|_notes)?|wpforms_entr(?:y|ies)(?:_fields|_meta)?|frm_items|frm_item_metas|fluentform_submissions|fluentform_entry_details|e_submissions(?:_values|_actions_log)?|cf7_?(?:entries|submissions)|nf3_(?:objects|object_meta))$/i';

	/**
	 * Largest INSERT statement, in bytes, before a new one starts.
	 */
	private const STATEMENT_BYTES = 1048576;

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * IDs of the posts left out of the copy, read once per request.
	 *
	 * @var array<int,bool>|null
	 */
	private ?array $left_out = null;

	/**
	 * Sets up the exporter.
	 *
	 * @param Settings $settings Saved settings.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * The site's tables with their size.
	 *
	 * @return array<string, array{rows: int, bytes: int, core: bool}>
	 */
	public function tables(): array {
		global $wpdb;

		$cached = wp_cache_get( 'tables', 'update_rehearsal' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table sizes, cached below.
		$status = $wpdb->get_results( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' ), ARRAY_A );
		$core   = $this->core_tables();
		$skip   = '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:\d+_|(?:' . implode( '|', self::NETWORK ) . ')$)/';
		$tables = array();
		foreach ( (array) $status as $row ) {
			$name = (string) ( $row['Name'] ?? '' );
			if ( '' === $name || ( is_multisite() && preg_match( $skip, $name ) ) ) {
				continue;
			}
			$tables[ $name ] = array(
				'rows'  => (int) ( $row['Rows'] ?? 0 ),
				'bytes' => (int) ( $row['Data_length'] ?? 0 ) + (int) ( $row['Index_length'] ?? 0 ),
				'core'  => in_array( $name, $core, true ),
			);
		}

		wp_cache_set( 'tables', $tables, 'update_rehearsal', 5 * MINUTE_IN_SECONDS );

		return $tables;
	}

	/**
	 * Core table names with this site's prefix. Users live under the network prefix.
	 *
	 * @return string[]
	 */
	public function core_tables(): array {
		global $wpdb;

		$names = array();
		foreach ( self::CORE as $table ) {
			$names[] = ( in_array( $table, array( 'users', 'usermeta' ), true ) ? $wpdb->base_prefix : $wpdb->prefix ) . $table;
		}

		return $names;
	}

	/**
	 * Tables copied as structure only, with the reason.
	 *
	 * @param array<string, array{rows: int, bytes: int, core: bool}>|null $tables Tables, or null for this site's.
	 * @return array<string, string> Table => size, pattern, chosen or filter.
	 */
	public function excluded_tables( ?array $tables = null ): array {
		$tables    = null === $tables ? $this->tables() : $tables;
		$threshold = Limits::table_size_threshold();
		$included  = (array) $this->settings->get( 'include_tables' );
		$chosen    = (array) $this->settings->get( 'skip_tables' );
		$excluded  = array();

		foreach ( $tables as $name => $table ) {
			if ( $table['core'] ) {
				continue;
			}
			// A table someone chose to leave out stays out, even when it is also ticked to copy in full.
			if ( in_array( $name, $chosen, true ) ) {
				$excluded[ $name ] = 'chosen';
			} elseif ( in_array( $name, $included, true ) ) {
				continue;
			} elseif ( $table['bytes'] > $threshold ) {
				$excluded[ $name ] = 'size';
			} elseif ( preg_match( self::NOISE, $name ) || preg_match( self::ENTRIES, $name ) ) {
				$excluded[ $name ] = 'pattern';
			}
		}

		/**
		 * Filters the tables copied without their rows (structure only).
		 *
		 * Core tables always go in full, whatever this returns.
		 *
		 * @param string[] $names  Table names.
		 * @param array    $tables Every table: name => rows, bytes, core.
		 */
		$names = apply_filters( 'update_rehearsal_excluded_tables', array_keys( $excluded ), $tables );
		$clean = array();
		foreach ( Settings::table_names( (array) $names ) as $name ) {
			if ( isset( $tables[ $name ] ) && ! $tables[ $name ]['core'] ) {
				$clean[ $name ] = $excluded[ $name ] ?? 'filter';
			}
		}

		return $clean;
	}

	/**
	 * The export plan: every table, in full or structure only.
	 *
	 * @return array<string, array{mode: string, reason: string, rows: int, bytes: int, core: bool}>
	 */
	public function plan(): array {
		$tables   = $this->tables();
		$excluded = $this->excluded_tables( $tables );
		$plan     = array();
		foreach ( $tables as $name => $table ) {
			$plan[ $name ] = array(
				'mode'   => isset( $excluded[ $name ] ) ? 'structure' : 'full',
				'reason' => $excluded[ $name ] ?? '',
			) + $table;
		}

		return $plan;
	}

	/**
	 * The DROP and CREATE statements of a table, one per line.
	 *
	 * @param string $table Table name.
	 * @return string SQL with a trailing newline.
	 */
	public function create_statements( string $table ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Export reads the live schema; nothing changes.
		$row    = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
		$create = is_array( $row ) ? (string) ( $row[1] ?? '' ) : '';

		return '-- table: ' . $table . "\n"
			. 'DROP TABLE IF EXISTS ' . self::quote_name( $table ) . ";\n"
			. ( '' !== $create ? self::one_line( $create ) . ";\n" : '' );
	}

	/**
	 * The numeric single-column primary key of a table, for keyset paging.
	 *
	 * @param string $table Table name.
	 * @return string Column name, or '' to page by offset.
	 */
	public function primary_key( string $table ): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Export reads the live schema.
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ), ARRAY_A );
		if ( ! is_array( $keys ) || 1 !== count( $keys ) ) {
			return '';
		}
		$column = (string) ( $keys[0]['Column_name'] ?? '' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Export reads the live schema.
		$info = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like( $column ) ), ARRAY_A );

		return is_array( $info ) && preg_match( '/int/i', (string) ( $info['Type'] ?? '' ) ) ? $column : '';
	}

	/**
	 * Every column of a table's primary key, in key order.
	 *
	 * @param string $table Table name.
	 * @return string[] Column names, or an empty list when the table has no primary key.
	 */
	public function key_columns( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Export reads the live schema.
		$keys = $wpdb->get_results( $wpdb->prepare( 'SHOW KEYS FROM %i WHERE Key_name = %s', $table, 'PRIMARY' ), ARRAY_A );
		if ( ! is_array( $keys ) ) {
			return array();
		}
		$columns = array();
		foreach ( $keys as $key ) {
			$name = (string) ( $key['Column_name'] ?? '' );
			if ( '' !== $name ) {
				$columns[] = $name;
			}
		}

		return $columns;
	}

	/**
	 * Where the first read of a table starts, so every later read is stable.
	 *
	 * One numeric key pages by that key. A composite key pages by all of its columns,
	 * in order. A table without a key pages by offset over every column, in order.
	 *
	 * @param string $table Table name.
	 * @return array{key?: string, after?: int, keys?: string[], offset?: int}
	 */
	public function start_cursor( string $table ): array {
		$key = $this->primary_key( $table );
		if ( '' !== $key ) {
			return array(
				'key'   => $key,
				'after' => PHP_INT_MIN,
			);
		}
		$columns = $this->key_columns( $table );
		if ( count( $columns ) > 1 ) {
			return array( 'keys' => $columns );
		}

		return array( 'offset' => 0 );
	}

	/**
	 * Where the first read of a sampled table starts: only the rows whose column holds one of the chosen IDs.
	 *
	 * The order starts with that column, so the database reads the chosen rows through its index.
	 *
	 * @param string $table  Table name.
	 * @param string $column Column with the ID.
	 * @return array{match: string, at: int, keys: string[]}
	 */
	public function sample_cursor( string $table, string $column ): array {
		$keys = $this->key_columns( $table );

		return array(
			'match' => $column,
			'at'    => 0,
			'keys'  => $keys ? array_values( array_unique( array_merge( array( $column ), $keys ) ) ) : array(),
		);
	}

	/**
	 * Exports the next rows of a table.
	 *
	 * @param string $table  Table name.
	 * @param array  $cursor Where the last call stopped: key (column), after (value) or offset.
	 * @param int    $limit  Rows to read.
	 * @param int[]  $ids    The chosen IDs, for a cursor from sample_cursor().
	 * @return array{sql: string, rows: int, cursor: array|null} cursor is null when the table is done.
	 */
	public function export_rows( string $table, array $cursor, int $limit, array $ids = array() ): array {
		global $wpdb;

		if ( isset( $cursor['match'] ) ) {
			return $this->export_sample_rows( $table, $cursor, $limit, $ids );
		}

		$key  = (string) ( $cursor['key'] ?? '' );
		$keys = array_values( array_filter( array_map( 'strval', (array) ( $cursor['keys'] ?? array() ) ) ) );
		if ( array() !== $keys ) {
			$rows = $this->composite_rows( $table, $keys, (array) ( $cursor['after'] ?? array() ), $limit );
		} elseif ( '' !== $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Export reads rows in batches.
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE %i > %d ORDER BY %i ASC LIMIT %d', $table, $key, (int) ( $cursor['after'] ?? 0 ), $key, $limit ), ARRAY_A );
		} else {
			$rows = $this->offset_rows( $table, (int) ( $cursor['offset'] ?? 0 ), $limit );
		}
		$rows = is_array( $rows ) ? $rows : array();

		$next = null;
		if ( count( $rows ) >= $limit ) {
			$last = end( $rows );
			$next = array() !== $keys
				? array(
					'keys'  => $keys,
					'after' => array_map(
						static function ( string $column ) use ( $last ): string {
							return (string) $last[ $column ];
						},
						$keys
					),
				)
				: ( '' !== $key
				? array(
					'key'   => $key,
					'after' => (int) end( $rows )[ $key ],
				)
				: array( 'offset' => (int) ( $cursor['offset'] ?? 0 ) + count( $rows ) ) );
		}

		return $this->chunk( $table, $rows, $next );
	}

	/**
	 * The statements for rows just read, filtered and scrubbed.
	 *
	 * @param string     $table Table name.
	 * @param array      $rows  Rows read.
	 * @param array|null $next  Cursor of the next read.
	 * @return array{sql: string, rows: int, cursor: array|null}
	 */
	private function chunk( string $table, array $rows, ?array $next ): array {
		$scrub = $this->settings->scrub_users();
		$kept  = array();
		foreach ( $rows as $row ) {
			if ( $this->keep( $table, $row ) ) {
				$kept[] = $scrub ? $this->scrub( $table, $row ) : $row;
			}
		}

		return array(
			'sql'    => self::inserts( $table, $kept ),
			'rows'   => count( $kept ),
			'cursor' => $next,
		);
	}

	/**
	 * The next rows of a sampled table, for one batch of IDs at a time.
	 *
	 * @param string $table  Table name.
	 * @param array  $cursor From sample_cursor() or the last call.
	 * @param int    $limit  Rows to read.
	 * @param int[]  $ids    The chosen IDs.
	 * @return array{sql: string, rows: int, cursor: array|null}
	 * @throws \RuntimeException When the rows cannot be read.
	 */
	private function export_sample_rows( string $table, array $cursor, int $limit, array $ids ): array {
		global $wpdb;

		$at    = (int) ( $cursor['at'] ?? 0 );
		$batch = array_slice( $ids, $at, Sample::BATCH );
		if ( ! $batch ) {
			return $this->chunk( $table, array(), null );
		}

		$keys  = array_values( array_map( 'strval', (array) ( $cursor['keys'] ?? array() ) ) );
		$after = array_values( array_map( 'strval', (array) ( $cursor['after'] ?? array() ) ) );
		$sql   = 'SELECT * FROM %i WHERE %i IN (' . implode( ',', array_fill( 0, count( $batch ), '%d' ) ) . ')';
		$args  = array_merge( array( $table, (string) $cursor['match'] ), $batch );
		$order = $keys ? $keys : $this->columns( $table );
		if ( $keys && count( $after ) === count( $keys ) ) {
			$holders = implode( ',', array_fill( 0, count( $keys ), '%i' ) );
			$sql    .= ' AND (' . $holders . ') > (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')';
			$args    = array_merge( $args, $keys, $after );
		}
		if ( $order ) {
			$sql .= ' ORDER BY ' . implode( ',', array_fill( 0, count( $order ), '%i' ) );
			$args = array_merge( $args, $order );
		}
		$sql   .= ' LIMIT %d, %d';
		$offset = $keys ? 0 : (int) ( $cursor['offset'] ?? 0 );
		$args   = array_merge( $args, array( $offset, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Export reads rows in batches; the placeholders are built from the ID batch and key columns.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
		if ( ! is_array( $rows ) || '' !== (string) $wpdb->last_error ) {
			/* translators: 1: table name, 2: database error. */
			throw new \RuntimeException( esc_html( sprintf( __( 'Could not read the sample from %1$s, so nothing was rehearsed: %2$s', 'update-rehearsal' ), $table, $wpdb->last_error ) ) );
		}

		$next = $cursor;
		unset( $next['after'], $next['offset'] );
		if ( count( $rows ) >= $limit ) {
			if ( $keys ) {
				$last          = end( $rows );
				$next['after'] = array_map(
					static function ( string $column ) use ( $last ): string {
						return (string) $last[ $column ];
					},
					$keys
				);
			} else {
				$next['offset'] = $offset + count( $rows );
			}
		} else {
			$next['at'] = $at + Sample::BATCH;
			if ( $next['at'] >= count( $ids ) ) {
				$next = null;
			}
		}

		return $this->chunk( $table, $rows, $next );
	}

	/**
	 * A table's column names.
	 *
	 * @param string $table Table name.
	 * @return string[]
	 */
	private function columns( string $table ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Export reads the live schema.
		$info  = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		$names = array();
		foreach ( is_array( $info ) ? $info : array() as $column ) {
			if ( '' !== (string) ( $column['Field'] ?? '' ) ) {
				$names[] = (string) $column['Field'];
			}
		}

		return $names;
	}

	/**
	 * Reads the next rows of a table with a composite key, after the last key seen.
	 *
	 * @param string   $table Table name.
	 * @param string[] $keys  Key columns, in key order.
	 * @param array    $after Values of the last key read, one per column; empty for the first read.
	 * @param int      $limit Rows to read.
	 * @return array|null
	 */
	private function composite_rows( string $table, array $keys, array $after, int $limit ): ?array {
		global $wpdb;

		$holders = implode( ',', array_fill( 0, count( $keys ), '%i' ) );
		$sql     = 'SELECT * FROM %i';
		$args    = array( $table );
		if ( count( $after ) === count( $keys ) ) {
			$sql .= ' WHERE (' . $holders . ') > (' . implode( ',', array_fill( 0, count( $keys ), '%s' ) ) . ')';
			$args = array_merge( $args, $keys, array_map( 'strval', array_values( $after ) ) );
		}
		$sql .= ' ORDER BY ' . $holders . ' LIMIT %d';
		$args = array_merge( $args, $keys, array( $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Export reads rows in batches; the placeholders are built from the key columns.
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	/**
	 * Reads the next rows of a table by offset, in a fixed order so no row moves between reads.
	 *
	 * @param string $table  Table name.
	 * @param int    $offset Rows to skip.
	 * @param int    $limit  Rows to read.
	 * @return array|null
	 */
	private function offset_rows( string $table, int $offset, int $limit ): ?array {
		global $wpdb;

		$names = $this->columns( $table );
		$sql   = 'SELECT * FROM %i';
		$args  = array( $table );
		if ( array() !== $names ) {
			$sql .= ' ORDER BY ' . implode( ',', array_fill( 0, count( $names ), '%i' ) );
			$args = array_merge( $args, $names );
		}
		$sql .= ' LIMIT %d, %d';
		$args = array_merge( $args, array( $offset, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Export reads rows in batches; the placeholders are built from the column names.
		return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
	}

	/**
	 * Replaces personal data that the copy does not need.
	 *
	 * @param string $table Table name.
	 * @param array  $row   Row.
	 * @return array
	 */
	public function scrub( string $table, array $row ): array {
		return Scrub::row( $table, $row );
	}

	/**
	 * Whether a row goes into the copy: transients, sessions and this plugin's own data stay out.
	 *
	 * @param string $table Table name.
	 * @param array  $row   Row.
	 * @return bool
	 */
	public function keep( string $table, array $row ): bool {
		global $wpdb;

		switch ( $table ) {
			case $wpdb->prefix . 'options':
				$name = (string) ( $row['option_name'] ?? '' );
				foreach ( Limits::excluded_options() as $pattern ) {
					if ( self::like( $pattern, $name ) ) {
						return false;
					}
				}
				return true;
			case $wpdb->base_prefix . 'usermeta':
				return 'session_tokens' !== ( $row['meta_key'] ?? '' ) && ! ( $this->settings->scrub_users() && Scrub::drops( $table, $row ) );
			case $wpdb->prefix . 'posts':
				return Rehearsals::POST_TYPE !== ( $row['post_type'] ?? '' ) && ! in_array( (string) ( $row['post_type'] ?? '' ), Limits::excluded_post_types(), true );
			case $wpdb->prefix . 'postmeta':
				return 0 !== strpos( (string) ( $row['meta_key'] ?? '' ), '_update_rehearsal_' ) && ! isset( $this->left_out()[ (int) ( $row['post_id'] ?? 0 ) ] );
			default:
				return true;
		}
	}

	/**
	 * IDs of the posts whose type stays out of the copy, so their meta goes with them.
	 *
	 * @return array<int,bool>
	 */
	private function left_out(): array {
		global $wpdb;

		if ( null === $this->left_out ) {
			$this->left_out = array();
			$types          = Limits::excluded_post_types();
			if ( array() !== $types ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Export reads rows in batches; the placeholders are built from the type list.
				$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type IN (' . implode( ',', array_fill( 0, count( $types ), '%s' ) ) . ')', array_merge( array( $wpdb->prefix . 'posts' ), $types ) ) );
				foreach ( is_array( $ids ) ? $ids : array() as $id ) {
					$this->left_out[ (int) $id ] = true;
				}
			}
		}

		return $this->left_out;
	}

	/**
	 * Whether a value matches an SQL LIKE pattern, case-insensitively like MySQL.
	 *
	 * @param string $pattern Pattern: % for any text, _ for one character, backslash to escape.
	 * @param string $value   Value.
	 * @return bool
	 */
	public static function like( string $pattern, string $value ): bool {
		$regex  = '';
		$length = strlen( $pattern );
		for ( $i = 0; $i < $length; $i++ ) {
			$char = $pattern[ $i ];
			if ( '\\' === $char && $i + 1 < $length ) {
				$regex .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $char ) {
				$regex .= '.*';
			} elseif ( '_' === $char ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $char, '/' );
			}
		}

		return (bool) preg_match( '/^' . $regex . '$/is', $value );
	}

	/**
	 * INSERT statements for rows, one per line, each under about 1 MB.
	 *
	 * @param string $table Table name.
	 * @param array  $rows  Rows as column => value.
	 * @return string
	 */
	public static function inserts( string $table, array $rows ): string {
		if ( ! $rows ) {
			return '';
		}

		$columns = '(' . implode( ',', array_map( array( self::class, 'quote_name' ), array_keys( (array) reset( $rows ) ) ) ) . ')';
		$head    = 'INSERT INTO ' . self::quote_name( $table ) . ' ' . $columns . ' VALUES ';
		$sql     = '';
		$values  = array();
		$length  = 0;
		foreach ( $rows as $row ) {
			$value = '(' . implode( ',', array_map( array( self::class, 'escape' ), array_values( (array) $row ) ) ) . ')';
			if ( $values && $length + strlen( $value ) > self::STATEMENT_BYTES ) {
				$sql   .= $head . implode( ',', $values ) . ";\n";
				$values = array();
				$length = 0;
			}
			$values[] = $value;
			$length  += strlen( $value ) + 1;
		}

		return $sql . $head . implode( ',', $values ) . ";\n";
	}

	/**
	 * A value as a MySQL literal.
	 *
	 * @param mixed $value Value from the database.
	 * @return string
	 */
	public static function escape( $value ): string {
		if ( null === $value ) {
			return 'NULL';
		}

		return "'" . strtr(
			(string) $value,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		) . "'";
	}

	/**
	 * A table or column name in backticks.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function quote_name( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * A multi-line statement on one line.
	 *
	 * @param string $sql Statement.
	 * @return string
	 */
	public static function one_line( string $sql ): string {
		return trim( (string) preg_replace( '/\s*[\r\n]+\s*/', ' ', $sql ) );
	}
}
