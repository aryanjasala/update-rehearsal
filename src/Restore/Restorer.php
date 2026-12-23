<?php
/**
 * Turns an UpdraftPlus set into the pieces of a rehearsal bundle.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Restore;

use AryanX\Axle\UpdateRehearsal\Bundle\Code;
use AryanX\Axle\UpdateRehearsal\Bundle\Database;
use AryanX\Axle\UpdateRehearsal\Bundle\Scrub;
use AryanX\Axle\UpdateRehearsal\Limits;
use AryanX\Axle\UpdateRehearsal\Rehearsals;
use AryanX\Axle\UpdateRehearsal\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The database is read twice: once to learn the tables and their sizes, once to
 * write the rows through the same rules as a copy of the live site. Code is
 * copied entry by entry from one zip into another, so nothing from the backup is
 * unpacked on this server.
 */
class Restorer {

	/**
	 * Core tables a site cannot open without.
	 */
	private const REQUIRED = array( 'options', 'posts', 'postmeta', 'users', 'usermeta', 'terms', 'term_taxonomy', 'term_relationships' );

	/**
	 * Saved settings.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Which tables go in without rows.
	 *
	 * @var Database
	 */
	private Database $database;

	/**
	 * The backup sets.
	 *
	 * @var Updraft
	 */
	private Updraft $updraft;

	/**
	 * Path of the archive being read.
	 *
	 * @var string
	 */
	private string $archive = '';

	/**
	 * That archive, open.
	 *
	 * @var \ZipArchive|null
	 */
	private ?\ZipArchive $zip = null;

	/**
	 * Sets up the restorer.
	 *
	 * @param Settings $settings Saved settings.
	 * @param Database $database Which tables go in without rows.
	 * @param Updraft  $updraft  The backup sets.
	 */
	public function __construct( Settings $settings, Database $database, Updraft $updraft ) {
		$this->settings = $settings;
		$this->database = $database;
		$this->updraft  = $updraft;
	}

	/**
	 * Who may rehearse a backup: it holds the whole site.
	 *
	 * @return string
	 */
	public static function capability(): string {
		/**
		 * Filters who can rehearse the restore of a backup, on top of the capability for rehearsals.
		 *
		 * @param string $capability Default manage_options.
		 */
		$capability = (string) apply_filters( 'update_rehearsal_restore_capability', 'manage_options' );

		return '' !== $capability ? $capability : 'manage_options';
	}

	/**
	 * The backup sets.
	 *
	 * @return array
	 */
	public function sets(): array {
		return $this->updraft->sets();
	}

	/**
	 * Checks a set and lists the files to copy from its archives.
	 *
	 * @param string $id Set ID.
	 * @return array{state: array, files: array}|\WP_Error
	 */
	public function prepare( string $id ) {
		$set = $this->updraft->sets()[ $id ] ?? null;
		if ( null === $set ) {
			return new \WP_Error( 'update_rehearsal_no_backup', __( 'That backup is not in the UpdraftPlus folder any more.', 'update-rehearsal' ), array( 'status' => 404 ) );
		}
		if ( '' !== $set['problem'] ) {
			return new \WP_Error( 'update_rehearsal_backup_unusable', $set['problem'], array( 'status' => 400 ) );
		}
		if ( is_multisite() ) {
			return new \WP_Error( 'update_rehearsal_backup_multisite', __( 'Backups of a network cannot be rehearsed yet.', 'update-rehearsal' ), array( 'status' => 400 ) );
		}

		$header = self::header( $set['files']['db'][0] );
		if ( $header['multisite'] ) {
			return new \WP_Error( 'update_rehearsal_backup_multisite', __( 'Backups of a network cannot be rehearsed yet.', 'update-rehearsal' ), array( 'status' => 400 ) );
		}

		$skip     = Limits::skipped_paths();
		$dropins  = Limits::dropins_to_skip();
		$files    = array();
		$bytes    = 0;
		$uploaded = 0;
		$max      = self::max_code_bytes();
		foreach ( array( 'plugins', 'themes', 'others', 'uploads' ) as $entity ) {
			foreach ( $set['files'][ $entity ] ?? array() as $path ) {
				$zip = self::open( $path );
				if ( null === $zip ) {
					/* translators: %s: file name. */
					return new \WP_Error( 'update_rehearsal_backup_damaged', sprintf( __( 'The backup file %s does not open. It is damaged or incomplete.', 'update-rehearsal' ), basename( $path ) ), array( 'status' => 400 ) );
				}
				if ( 'uploads' === $entity ) {
					// Opened to prove it can be; the copy shows pictures from the live site.
					$uploaded += $zip->count();
					$zip->close();
					continue;
				}
				$count = $zip->count();
				for ( $i = 0; $i < $count; $i++ ) {
					$stat = $zip->statIndex( $i, \ZipArchive::FL_UNCHANGED );
					$name = (string) ( $stat['name'] ?? '' );
					if ( ! self::safe_name( $name ) ) {
						$zip->close();
						/* translators: %s: file name. */
						return new \WP_Error( 'update_rehearsal_backup_unsafe', sprintf( __( 'The backup file %s names files outside its own folder, so it was not opened. Do not restore it.', 'update-rehearsal' ), basename( $path ) ), array( 'status' => 400 ) );
					}
					$entry = self::destination( $entity, $name, $skip, $dropins );
					if ( '' === $entry ) {
						continue;
					}
					$bytes += (int) $stat['size'];
					if ( $bytes > $max || count( $files ) >= 100000 ) {
						$zip->close();
						/* translators: %s: size limit. */
						return new \WP_Error( 'update_rehearsal_backup_too_big', sprintf( __( 'The plugins and themes in this backup are too big to rehearse. The limit is %s or 100,000 files, set by the update_rehearsal_backup_max_code_bytes filter.', 'update-rehearsal' ), size_format( $max ) ), array( 'status' => 413 ) );
					}
					$files[] = array( $path, $entry, (int) $stat['size'], $i );
				}
				$zip->close();
			}
		}

		return array(
			'state' => array(
				'id'       => $id,
				'date'     => $set['date'],
				'db'       => $set['files']['db'][0],
				'header'   => $header,
				'offset'   => 0,
				'tables'   => array(),
				'left_out' => array(),
				'options'  => array(),
				'current'  => '',
				'plugins'  => array(),
				'themes'   => array(),
				'damaged'  => 0,
				'uploaded' => $uploaded,
			),
			'files' => $files,
		);
	}

	/**
	 * First pass over the database: tables, sizes, the options the manifest needs.
	 *
	 * @param array $job      Job, changed in place.
	 * @param float $deadline When to stop.
	 * @throws \RuntimeException When the database cannot be used.
	 */
	public function scan( array &$job, float $deadline ): void {
		$state  = &$job['backup'];
		$prefix = $state['header']['prefix'];
		$reader = $this->reader( $state );
		do {
			$statement = $reader->next();
			if ( null === $statement ) {
				$this->plan( $job );
				return;
			}
			$this->check_size( $reader->offset() );
			if ( preg_match( '/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`((?:[^`\x00-\x1f]|``)+)`/i', $statement, $found ) ) {
				if ( 0 === strpos( $found[1], $prefix ) ) {
					$state['tables'][ $found[1] ] = array(
						'columns' => Sql::columns( $statement ),
						'bytes'   => 0,
					);
				}
			} elseif ( preg_match( '/^INSERT[^`]+`((?:[^`]|``)+)`/i', $statement, $found ) && isset( $state['tables'][ $found[1] ] ) ) {
				$state['tables'][ $found[1] ]['bytes'] += strlen( $statement );
				if ( $prefix . 'options' === $found[1] || $prefix . 'posts' === $found[1] ) {
					$this->note( $state, $statement );
				}
			}
		} while ( microtime( true ) < $deadline );
		$state['offset'] = $reader->offset();
	}

	/**
	 * Second pass: SQL for the copy, up to a size or a deadline.
	 *
	 * @param array $job      Job, changed in place; phase moves to code at the end.
	 * @param float $deadline When to stop.
	 * @param int   $max      SQL bytes after which to stop.
	 * @return string One statement per line.
	 */
	public function rows( array &$job, float $deadline, int $max ): string {
		$state  = &$job['backup'];
		$reader = $this->reader( $state );
		$sql    = '';
		$modes  = array_column( $job['tables'], 'mode', 'name' );
		do {
			$statement = $reader->next();
			if ( null === $statement ) {
				$job['phase'] = 'code';
				break;
			}
			if ( preg_match( '/^CREATE TABLE\s+(?:IF NOT EXISTS\s+)?`((?:[^`\x00-\x1f]|``)+)`/i', $statement, $found ) ) {
				if ( isset( $modes[ $found[1] ] ) ) {
					$sql .= '-- table: ' . $found[1] . "\n"
						. 'DROP TABLE IF EXISTS ' . Database::quote_name( $found[1] ) . ";\n"
						. Database::one_line( $statement ) . ";\n";

					$state['current'] = $found[1];
				}
			} elseif ( preg_match( '/^INSERT[^`]+`((?:[^`]|``)+)`/i', $statement, $found ) && 'full' === ( $modes[ $found[1] ] ?? '' ) ) {
				// Rows belong under their table's marker, which is where errors are counted.
				if ( $state['current'] !== $found[1] ) {
					$sql             .= '-- table: ' . $found[1] . "\n";
					$state['current'] = $found[1];
				}
				$sql .= $this->inserts( $state, $statement );
			}
					$length = strlen( $sql );
		} while ( microtime( true ) < $deadline && $length < $max );
		$state['offset'] = $reader->offset();

		return $sql;
	}

	/**
	 * One file of the backup, ready for a bundle part.
	 *
	 * @param array $file Archive, name in the bundle, size, index.
	 * @return string|null Null when the entry does not read back as it was stored.
	 * @throws \RuntimeException When the archive itself is gone.
	 */
	public function file( array $file ): ?string {
		list( $archive, , $size, $index ) = $file;

		// One archive stays open: opening it reads its whole list of entries.
		if ( $archive !== $this->archive ) {
			$zip = self::open( $archive );
			if ( null === $zip ) {
				/* translators: %s: file name. */
				throw new \RuntimeException( esc_html( sprintf( __( 'The backup file %s went away while the copy was built. UpdraftPlus may have removed an old backup. Start again.', 'update-rehearsal' ), basename( $archive ) ) ) );
			}
			$this->archive = $archive;
			$this->zip     = $zip;
		}
		$stat = $this->zip->statIndex( $index );
		$data = $this->zip->getFromIndex( $index );

		return is_string( $data ) && is_array( $stat ) && strlen( $data ) === (int) $size && crc32( $data ) === (int) $stat['crc'] ? $data : null;
	}

	/**
	 * Opens an archive to read it.
	 *
	 * @param string $path File.
	 * @return \ZipArchive|null
	 */
	private static function open( string $path ): ?\ZipArchive {
		$zip = new \ZipArchive();
		// libzip removes an empty file when it closes it, and this folder is only ever read.
		return is_file( $path ) && filesize( $path ) > 0 && true === $zip->open( $path ) ? $zip : null;
	}

	/**
	 * Notes a plugin's or theme's header as its main file goes by.
	 *
	 * @param array  $state Backup state, changed in place.
	 * @param string $entry Name in the bundle.
	 * @param string $data  Contents.
	 */
	public function read_header( array &$state, string $entry, string $data ): void {
		if ( preg_match( '#^wp-content/plugins/(?:([^/]+)/)?([^/]+\.php)$#', $entry, $found ) ) {
			$name = self::field( $data, 'Plugin Name' );
			if ( '' !== $name ) {
				$file                      = ( '' !== $found[1] ? $found[1] . '/' : '' ) . $found[2];
				$state['plugins'][ $file ] = array(
					'name'    => $name,
					'version' => self::field( $data, 'Version' ),
				);
			}
		} elseif ( preg_match( '#^wp-content/themes/([^/]+)/style\.css$#', $entry, $found ) ) {
			$state['themes'][ $found[1] ] = array(
				'name'    => self::field( $data, 'Theme Name' ),
				'version' => self::field( $data, 'Version' ),
			);
		}
	}

	/**
	 * What the manifest says about the backup instead of the live site.
	 *
	 * @param array $job      Finished job.
	 * @param array $manifest Manifest of the live site.
	 * @return array
	 */
	public function manifest( array $job, array $manifest ): array {
		$state   = $job['backup'];
		$header  = $state['header'];
		$active  = Serialized::strings( (string) ( $state['options']['active_plugins'] ?? '' ) );
		$missing = array();
		$plugins = array();
		foreach ( $active as $file ) {
			if ( ! isset( $state['plugins'][ $file ] ) && $manifest['self'] !== $file ) {
				$missing[] = array(
					'type' => 'plugin',
					'name' => $file,
				);
			}
		}
		foreach ( $state['plugins'] as $file => $data ) {
			$plugins[] = array(
				'file'    => $file,
				'slug'    => Code::folder( $file ),
				'name'    => $data['name'],
				'version' => $data['version'],
				'active'  => in_array( $file, $active, true ),
			);
		}
		$theme  = array(
			'stylesheet' => (string) ( $state['options']['stylesheet'] ?? '' ),
			'template'   => (string) ( $state['options']['template'] ?? '' ),
		);
		$themes = array();
		foreach ( array_unique( array_filter( $theme ) ) as $slug ) {
			if ( ! isset( $state['themes'][ $slug ] ) ) {
				$missing[] = array(
					'type' => 'theme',
					'name' => $slug,
				);
				continue;
			}
			$themes[] = array( 'slug' => $slug ) + $state['themes'][ $slug ];
		}

		$notes = array(
			array(
				'id'     => 'uploads',
				'label'  => __( 'Uploaded files', 'update-rehearsal' ),
				'detail' => $state['uploaded']
					? __( 'The uploads files of the backup open, but their contents are not loaded or checked. The copy shows pictures from the live site.', 'update-rehearsal' )
					: __( 'This backup set holds no uploaded files.', 'update-rehearsal' ),
			),
		);
		if ( $state['damaged'] ) {
			$notes[]   = array(
				'id'     => 'damaged',
				'label'  => __( 'Damaged files', 'update-rehearsal' ),
				/* translators: %s: number of files. */
				'detail' => sprintf( __( '%s files in the backup do not read back as they were stored.', 'update-rehearsal' ), number_format_i18n( $state['damaged'] ) ),
			);
			$missing[] = array(
				'type' => 'files',
				'name' => (string) $state['damaged'],
			);
		}

		return array_merge(
			$manifest,
			array(
				'kind'        => 'restore',
				'wp'          => $header['wp'],
				'wp_branch'   => implode( '.', array_slice( explode( '.', $header['wp'] ), 0, 2 ) ),
				'php'         => $job['php'],
				'php_full'    => $job['php'],
				'php_target'  => $job['php'],
				'site'        => array(
					'name'         => $manifest['site']['name'],
					'home'         => $header['home'],
					'siteurl'      => $header['home'],
					'uploads_url'  => $manifest['site']['uploads_url'],
					'table_prefix' => $header['prefix'],
				),
				'theme'       => $theme,
				'themes'      => $themes,
				'plugins'     => $plugins,
				'missing'     => $missing,
				'not_covered' => array_merge( $notes, $manifest['not_covered'] ),
			)
		);
	}

	/**
	 * Where a zip entry goes in the copy, or '' to leave it out.
	 *
	 * UpdraftPlus stores plugins/… and themes/…, and for "others" paths from the top of wp-content.
	 *
	 * @param string   $entity  plugins, themes or others.
	 * @param string   $name    Entry name, already checked with safe_name().
	 * @param string[] $skip    Skip patterns.
	 * @param string[] $dropins Drop-ins to leave out.
	 * @return string
	 */
	private static function destination( string $entity, string $name, array $skip, array $dropins ): string {
		if ( '/' === substr( $name, -1 ) ) {
			return '';
		}
		$parts = explode( '/', $name );
		if ( 'others' === $entity ) {
			$mu     = count( $parts ) > 1 && 'mu-plugins' === $parts[0];
			$dropin = 1 === count( $parts ) && '.php' === substr( $name, -4 ) && 'index.php' !== $name && ! in_array( $name, $dropins, true );
			if ( ! $mu && ! $dropin ) {
				return '';
			}
		} elseif ( count( $parts ) < 2 || $parts[0] !== $entity ) {
			return '';
		}
		// Skip patterns count from the top of each plugin or theme folder.
		$inside = array_slice( $parts, 'others' === $entity ? ( count( $parts ) > 1 ? 1 : 0 ) : min( 2, count( $parts ) - 1 ) );
		$path   = '';
		foreach ( $inside as $part ) {
			$path = ltrim( $path . '/' . $part, '/' );
			if ( Code::skipped( $path, $part, $skip ) ) {
				return '';
			}
		}

		return 'wp-content/' . $name;
	}

	/**
	 * Whether an entry name stays inside the folder it is unpacked into.
	 *
	 * @param string $name Entry name.
	 * @return bool
	 */
	public static function safe_name( string $name ): bool {
		return '' !== $name
			&& '/' !== $name[0]
			&& false === strpos( $name, '\\' )
			&& ! preg_match( '/[\x00-\x1f]|^[a-zA-Z]:|(?:^|\/)\.\.(?:\/|$)/', $name );
	}

	/**
	 * A "Field: value" line of a plugin or theme header.
	 *
	 * @param string $data  File contents.
	 * @param string $field Field.
	 * @return string
	 */
	private static function field( string $data, string $field ): string {
		return preg_match( '/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':(.*)$/mi', substr( $data, 0, 8192 ), $found ) ? sanitize_text_field( (string) preg_replace( '/\s*(?:\*\/|\?>).*/', '', $found[1] ) ) : '';
	}

	/**
	 * Versions, address and table prefix from the top of a dump.
	 *
	 * @param string $path Gzipped dump.
	 * @return array{wp: string, php: string, home: string, prefix: string, multisite: bool}
	 */
	private static function header( string $path ): array {
		$handle = function_exists( 'gzopen' ) ? gzopen( $path, 'rb' ) : false;
		$head   = $handle ? (string) gzread( $handle, 8192 ) : '';
		if ( $handle ) {
			gzclose( $handle );
		}
		$read = static fn( string $pattern ): string => preg_match( $pattern, $head, $found ) ? $found[1] : '';

		return array(
			'multisite' => '1' === $read( '/^# Site info: multisite=([01])/m' ),
			'wp'        => $read( '/^# WordPress Version: (\d+\.\d+(?:\.\d+)?)/m' ),
			'php'       => $read( '/^# WordPress Version: .*running on PHP (\d+\.\d+)/m' ),
			'home'      => esc_url_raw( $read( '#^\# Home URL: (https?://\S+)#m' ) ),
			'prefix'    => $read( '/^# Table prefix: ([A-Za-z0-9_]+)\s*$/m' ),
		);
	}

	/**
	 * Keeps what the manifest and the post meta rules need from options and posts rows.
	 *
	 * @param array  $state     Backup state, changed in place.
	 * @param string $statement INSERT.
	 */
	private function note( array &$state, string $statement ): void {
		$parsed = Sql::insert( $statement );
		if ( null === $parsed ) {
			return;
		}
		foreach ( self::named( $state, $parsed ) as $row ) {
			if ( $state['header']['prefix'] . 'options' === $parsed['table'] ) {
				$name = (string) ( $row['option_name'] ?? '' );
				if ( in_array( $name, array( 'active_plugins', 'stylesheet', 'template' ), true ) ) {
					$state['options'][ $name ] = (string) ( $row['option_value'] ?? '' );
				}
			} elseif ( self::stays_out( (string) ( $row['post_type'] ?? '' ) ) ) {
				$state['left_out'][ (int) ( $row['ID'] ?? 0 ) ] = true;
			}
		}
	}

	/**
	 * Rows with their column names.
	 *
	 * @param array $state  Backup state.
	 * @param array $parsed From Sql::insert().
	 * @return array[]
	 * @throws \RuntimeException When a row does not fit its table.
	 */
	private static function named( array $state, array $parsed ): array {
		$columns = $parsed['columns'] ? $parsed['columns'] : $state['tables'][ $parsed['table'] ]['columns'];
		$rows    = array();
		foreach ( $parsed['rows'] as $values ) {
			if ( count( $values ) !== count( $columns ) ) {
				/* translators: %s: table name. */
				throw new \RuntimeException( esc_html( sprintf( __( 'The rows of the table %s do not match its columns, so the backup would not restore.', 'update-rehearsal' ), $parsed['table'] ) ) );
			}
			$rows[] = array_combine( $columns, $values );
		}

		return $rows;
	}

	/**
	 * Whether posts of a type stay out of a copy.
	 *
	 * @param string $type Post type.
	 * @return bool
	 */
	private static function stays_out( string $type ): bool {
		return Rehearsals::POST_TYPE === $type || in_array( $type, Limits::excluded_post_types(), true );
	}

	/**
	 * An INSERT of the backup, without the rows that stay out and with personal data replaced.
	 *
	 * @param array  $state     Backup state.
	 * @param string $statement INSERT.
	 * @return string
	 */
	private function inserts( array $state, string $statement ): string {
		$parsed = Sql::insert( $statement );
		if ( null === $parsed ) {
			return '';
		}
		$prefix  = $state['header']['prefix'];
		$table   = $parsed['table'];
		$scrub   = $this->settings->scrub_users();
		$options = Limits::excluded_options();
		$kept    = array();
		foreach ( self::named( $state, $parsed ) as $row ) {
			if ( $prefix . 'options' === $table ) {
				foreach ( $options as $pattern ) {
					if ( Database::like( $pattern, (string) ( $row['option_name'] ?? '' ) ) ) {
						continue 2;
					}
				}
			} elseif ( $prefix . 'usermeta' === $table ) {
				$key = (string) ( $row['meta_key'] ?? '' );
				if ( 'session_tokens' === $key || ( $scrub && '_application_passwords' === $key ) ) {
					continue;
				}
			} elseif ( $prefix . 'posts' === $table && self::stays_out( (string) ( $row['post_type'] ?? '' ) ) ) {
				continue;
			} elseif ( $prefix . 'postmeta' === $table && ( isset( $state['left_out'][ (int) ( $row['post_id'] ?? 0 ) ] ) || 0 === strpos( (string) ( $row['meta_key'] ?? '' ), '_update_rehearsal_' ) ) ) {
				continue;
			}
			$kept[] = $scrub ? Scrub::row( $table, $row, $prefix ) : $row;
		}

		return Database::inserts( $table, $kept );
	}

	/**
	 * After the first pass: is the database whole, and which tables go without rows.
	 *
	 * @param array $job Job, changed in place.
	 * @throws \RuntimeException When a core table is missing.
	 */
	private function plan( array &$job ): void {
		$prefix = $job['backup']['header']['prefix'];
		$found  = array();
		foreach ( self::REQUIRED as $table ) {
			if ( ! isset( $job['backup']['tables'][ $prefix . $table ] ) ) {
				$found[] = $prefix . $table;
			}
		}
		if ( $found ) {
			/* translators: %s: table names. */
			throw new \RuntimeException( esc_html( sprintf( __( 'The database of the backup is missing %s, so the site would not come back from it.', 'update-rehearsal' ), implode( ', ', $found ) ) ) );
		}

		$core   = array_map( static fn( string $table ): string => $prefix . $table, Database::CORE );
		$tables = array();
		foreach ( $job['backup']['tables'] as $name => $table ) {
			$tables[ $name ] = array(
				'rows'  => 0,
				'bytes' => $table['bytes'],
				'core'  => in_array( $name, $core, true ),
			);
		}
		$excluded = $this->database->excluded_tables( $tables );
		foreach ( array_keys( $tables ) as $name ) {
			$job['tables'][] = array(
				'name' => (string) $name,
				'mode' => isset( $excluded[ $name ] ) ? 'structure' : 'full',
			);
		}
		$job['backup']['offset'] = 0;
		$job['phase']            = 'database';
	}

	/**
	 * A reader at the job's place in the dump.
	 *
	 * @param array $state Backup state.
	 * @return Statements
	 * @throws \RuntimeException When the dump has no header.
	 */
	private function reader( array $state ): Statements {
		if ( '' === $state['header']['prefix'] || '' === $state['header']['wp'] ) {
			throw new \RuntimeException( esc_html__( 'The database file does not start like an UpdraftPlus backup of a WordPress site.', 'update-rehearsal' ) );
		}

		/**
		 * Filters the longest single statement read from a backup's database.
		 *
		 * @param int $bytes Default 16 MB. Between 1 and 64 MB.
		 */
		$max = (int) apply_filters( 'update_rehearsal_backup_max_statement_bytes', 16 * Limits::MB );

		return new Statements( $state['db'], (int) $state['offset'], max( Limits::MB, min( 64 * Limits::MB, $max ) ) );
	}

	/**
	 * Stops a database that unpacks past the limit.
	 *
	 * @param int $bytes Unpacked bytes read.
	 * @throws \RuntimeException Past the limit.
	 */
	private function check_size( int $bytes ): void {
		/**
		 * Filters the largest unpacked database a backup rehearsal reads.
		 *
		 * @param int $bytes Default 512 MB. At least 1 MB.
		 */
		$max = max( Limits::MB, (int) apply_filters( 'update_rehearsal_backup_max_sql_bytes', 512 * Limits::MB ) );
		if ( $bytes > $max ) {
			/* translators: %s: size limit. */
			throw new \RuntimeException( esc_html( sprintf( __( 'The database of the backup is bigger than %s unpacked, which is too big to rehearse. The limit is set by the update_rehearsal_backup_max_sql_bytes filter.', 'update-rehearsal' ), size_format( $max ) ) ) );
		}
	}

	/**
	 * Most bytes of code read from the archives.
	 *
	 * @return int
	 */
	private static function max_code_bytes(): int {
		/**
		 * Filters how much plugin and theme code, unpacked, a backup rehearsal reads.
		 *
		 * @param int $bytes Default 1 GB. At least 1 MB.
		 */
		return max( Limits::MB, (int) apply_filters( 'update_rehearsal_backup_max_code_bytes', 1024 * Limits::MB ) );
	}
}
