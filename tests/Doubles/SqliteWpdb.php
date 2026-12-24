<?php
/**
 * A $wpdb that runs its queries on a real SQLite database, so that WHERE, IN,
 * ORDER BY and paging behave as they do on the site.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

// phpcs:ignoreFile

namespace AryanX\Axle\UpdateRehearsal\Tests\Doubles;

require_once __DIR__ . '/wordpress.php';

class SqliteWpdb extends FakeWpdb {
	/** @var \PDO */
	private $pdo;
	/** @var array<string, string[]> Table => primary key columns. */
	private $keys = array();
	/** @var string When a query matches this pattern it fails, like a lost table. */
	public $fail = '';
	/** @var array<string, int> Table => size SHOW TABLE STATUS reports for one row. */
	public $row_bytes = array();

	public function __construct() {
		$this->pdo = new \PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
	}

	/**
	 * Creates a table. Columns ending in _id, ID, or named as keys are integers.
	 *
	 * @param string   $name    Table.
	 * @param string[] $columns Columns.
	 * @param string[] $keys    Primary key columns.
	 */
	public function table( string $name, array $columns, array $keys ): void {
		$defs = array();
		foreach ( $columns as $column ) {
			$defs[] = '`' . $column . '` ' . ( preg_match( '/(^ID$|_id$|^id$|_ID$|_parent$|_count$)/', $column ) ? 'INTEGER DEFAULT 0' : "TEXT DEFAULT ''" );
		}
		if ( $keys ) {
			$defs[] = 'PRIMARY KEY (`' . implode( '`,`', $keys ) . '`)';
		}
		$this->pdo->exec( 'CREATE TABLE `' . $name . '` (' . implode( ',', $defs ) . ')' );
		$this->keys[ $name ] = $keys;
	}

	public function insert_row( string $table, array $row ): void {
		$holders = implode( ',', array_fill( 0, count( $row ), '?' ) );
		$this->pdo->prepare( 'INSERT INTO `' . $table . '` (`' . implode( '`,`', array_keys( $row ) ) . '`) VALUES (' . $holders . ')' )->execute( array_values( $row ) );
	}

	private function run( string $sql ): array {
		$this->queries[]  = $sql;
		$this->last_error = '';
		if ( '' !== $this->fail && preg_match( $this->fail, $sql ) ) {
			$this->last_error = 'Table is marked as crashed';
			return array();
		}
		if ( 0 === strpos( $sql, 'SHOW TABLE STATUS' ) ) {
			$rows = array();
			foreach ( array_keys( $this->keys ) as $name ) {
				$count  = (int) $this->pdo->query( 'SELECT COUNT(*) FROM `' . $name . '`' )->fetchColumn();
				$rows[] = array(
					'Name'         => $name,
					'Rows'         => $count,
					'Data_length'  => $count * ( $this->row_bytes[ $name ] ?? 100 ),
					'Index_length' => 0,
				);
			}
			return $rows;
		}
		if ( preg_match( '/^SHOW KEYS FROM `([^`]+)`/', $sql, $match ) ) {
			return array_map( static fn( $column ) => array( 'Column_name' => $column ), $this->keys[ $match[1] ] ?? array() );
		}
		if ( preg_match( '/^SHOW COLUMNS FROM `([^`]+)`(?: LIKE \'(.*)\')?/', $sql, $match ) ) {
			$rows = array();
			foreach ( $this->pdo->query( 'PRAGMA table_info(`' . $match[1] . '`)' )->fetchAll( \PDO::FETCH_ASSOC ) as $column ) {
				if ( ! isset( $match[2] ) || stripslashes( stripslashes( $match[2] ) ) === $column['name'] ) {
					$rows[] = array(
						'Field' => $column['name'],
						'Type'  => 'INTEGER' === $column['type'] ? 'bigint(20)' : 'longtext',
					);
				}
			}
			return $rows;
		}
		try {
			return $this->pdo->query( $sql )->fetchAll( \PDO::FETCH_ASSOC );
		} catch ( \PDOException $e ) {
			$this->last_error = $e->getMessage();
			return array();
		}
	}

	public function get_results( $sql, $output = null ) {
		return $this->run( $sql );
	}

	public function get_row( $sql, $output = null ) {
		$rows = $this->run( $sql );
		return $rows ? ( ARRAY_N === $output ? array_values( $rows[0] ) : $rows[0] ) : null;
	}

	public function get_col( $sql ) {
		return array_map( static fn( $row ) => reset( $row ), $this->run( $sql ) );
	}

	public function get_var( $sql ) {
		$rows = $this->run( $sql );
		return $rows ? reset( $rows[0] ) : null;
	}
}
