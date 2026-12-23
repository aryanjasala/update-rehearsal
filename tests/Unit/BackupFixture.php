<?php
/**
 * Writes a small UpdraftPlus backup set for tests.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

/**
 * The same file names and SQL layout UpdraftPlus writes.
 */
final class BackupFixture {

	public const NONCE = '0123456789ab';
	public const BASE  = 'backup_2026-12-20-0300_My_Site_0123456789ab-';

	/**
	 * The database dump.
	 */
	public static function sql(): string {
		$sql = "# WordPress MySQL database backup\n# WordPress Version: 6.9.1, running on PHP 8.3.2 (nginx), MySQL 8.0\n"
			. "# Home URL: https://old.test\n# Uploads URL: https://old.test/wp-content/uploads\n# Table prefix: bk_\n# Site info: multisite=0\n# Site info: end\n\n"
			. "/*!40101 SET NAMES utf8mb4 */;\n";
		$tables = array(
			'options'            => '`option_id` bigint(20) NOT NULL,`option_name` varchar(191),`option_value` longtext,`autoload` varchar(20)',
			'users'              => '`ID` bigint(20),`user_login` varchar(60),`user_pass` varchar(255),`user_email` varchar(100),`user_activation_key` varchar(255)',
			'usermeta'           => '`umeta_id` bigint(20),`user_id` bigint(20),`meta_key` varchar(255),`meta_value` longtext',
			'posts'              => '`ID` bigint(20),`post_type` varchar(20),`post_title` text',
			'postmeta'           => '`meta_id` bigint(20),`post_id` bigint(20),`meta_key` varchar(255),`meta_value` longtext',
			'terms'              => '`term_id` bigint(20),`name` varchar(200)',
			'term_taxonomy'      => '`term_taxonomy_id` bigint(20),`term_id` bigint(20)',
			'term_relationships' => '`object_id` bigint(20),`term_taxonomy_id` bigint(20)',
			'gf_entry'           => '`id` bigint(20),`ip` varchar(40)',
		);
		$rows = array(
			'options'  => "(1, 'siteurl', 'https://old.test', 'yes'),\n (2, 'active_plugins', 'a:2:{i:0;s:13:\"shop/shop.php\";i:1;s:13:\"gone/gone.php\";}', 'yes'),\n (3, 'template', 'plain', 'yes'),\n (4, 'stylesheet', 'plain', 'yes'),\n (5, '_transient_x', 'y', 'no'),\n (6, 'stripe_secret_key', 'sk_live_abc', 'no'),\n (7, 'mailer', 'a:2:{s:8:\"password\";s:6:\"hunter\";s:4:\"host\";s:4:\"mail\";}', 'no'),\n (8, 'note', 'semi; colon, \\'quote\\' and \\\\ slash\\nnext', 'no')",
			'users'    => "(1, 'aa', 'hashhash', 'real@person.test', '')",
			'usermeta' => "(1, 1, 'session_tokens', 'tok'),\n (2, 1, 'billing_phone', '999'),\n (3, 1, 'bk_capabilities', 'a:0:{}')",
			'posts'    => "(1, 'post', 'Hello'),\n (2, 'flamingo_inbound', 'private message')",
			'postmeta' => "(1, 1, 'k', 'v'),\n (2, 2, '_from_email', 'sender@person.test')",
			'gf_entry' => "(1, '10.0.0.1')",
		);
		foreach ( $tables as $name => $columns ) {
			$sql .= "\n# Delete any existing table `bk_$name`\n\nDROP TABLE IF EXISTS `bk_$name`;\n\n# Table structure of table `bk_$name`\n\nCREATE TABLE `bk_$name` (\n  " . str_replace( ',`', ",\n  `", $columns ) . "\n) ENGINE=InnoDB;\n";
			if ( isset( $rows[ $name ] ) ) {
				$sql .= " \nINSERT INTO `bk_$name` VALUES " . $rows[ $name ] . ";\n";
			}
		}

		return $sql . "\n/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;\n";
	}

	/**
	 * Entries of each archive.
	 */
	public static function archives(): array {
		return array(
			'plugins' => array(
				'plugins/shop/shop.php'       => "<?php\n/**\n * Plugin Name: Shop\n * Version: 3.1\n */",
				'plugins/shop/.env'           => 'KEY=1',
				'plugins/shop/tests/a.php'    => '<?php',
				'plugins/shop/error_log'      => 'boom',
			),
			'themes'  => array( 'themes/plain/style.css' => "/*\nTheme Name: Plain\nVersion: 1.4\n*/" ),
			'others'  => array(
				'mu-plugins/must.php' => '<?php',
				'object-cache.php'    => '<?php',
				'languages/a.mo'      => 'x',
			),
			'uploads' => array( 'uploads/2026/a.jpg' => 'jpg' ),
		);
	}

	/**
	 * Writes the set into a folder.
	 *
	 * @param string $dir      Folder.
	 * @param array  $archives Entries per entity; null for the default ones.
	 * @param string $sql      Dump, or null for the default one.
	 */
	public static function write( string $dir, ?array $archives = null, ?string $sql = null ): void {
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		file_put_contents( $dir . '/' . self::BASE . 'db.gz', gzencode( $sql ?? self::sql() ) );
		foreach ( $archives ?? self::archives() as $entity => $entries ) {
			$zip = new \ZipArchive();
			$zip->open( $dir . '/' . self::BASE . $entity . '.zip', \ZipArchive::CREATE | \ZipArchive::OVERWRITE );
			foreach ( $entries as $name => $data ) {
				$zip->addFromString( $name, $data );
			}
			$zip->close();
		}
	}
}
