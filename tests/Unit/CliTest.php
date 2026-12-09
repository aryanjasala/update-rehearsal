<?php
/**
 * Tests for the WP-CLI command's flags.
 *
 * @package AryanX\Axle\UpdateRehearsal
 */

namespace AryanX\Axle\UpdateRehearsal\Tests\Unit;

/**
 * The command takes no flag that WP-CLI keeps for itself.
 */
final class CliTest extends \PHPUnit\Framework\TestCase {

	public function test_no_command_declares_a_flag_wp_cli_keeps_for_itself(): void {
		// WP-CLI's global parameters: it takes these flags itself, never passes them to a command, and warns on every run when one is declared.
		$global  = array( 'path', 'url', 'ssh', 'ssh-args', 'http', 'blog', 'user', 'skip-plugins', 'skip-themes', 'skip-packages', 'require', 'exec', 'context', 'color', 'debug', 'prompt', 'quiet', 'allow-root', 'alias', 'assume-https' );
		$clashes = array();
		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/src/Cli/*.php' ) as $file ) {
			preg_match_all( '/^\s*\*\s\[?--(?:no-)?([a-z][a-z0-9-]*)/m', (string) file_get_contents( (string) $file ), $flags );
			foreach ( array_intersect( $flags[1], $global ) as $flag ) {
				$clashes[] = basename( (string) $file ) . ': --' . $flag;
			}
		}

		$this->assertSame( array(), $clashes );
	}
}
