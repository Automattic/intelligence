<?php
/**
 * Data Machine integration contract bootstrap remains independent of siblings.
 *
 * Run with: php tests/profiles/datamachine-integration-contract-bootstrap-smoke.php
 *
 * @package Intelligence\Tests
 */

declare(strict_types=1);

function contract_bootstrap_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	echo "  [PASS] {$message}\n";
}

function contract_bootstrap_run( string $script, array $environment ): array {
	$process = proc_open(
		array( PHP_BINARY, $script ),
		array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
		$pipes,
		null,
		$environment
	);
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Could not start the integration contract script.' );
	}

	$output = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );

	return array( proc_close( $process ), $output );
}

$root    = dirname( __DIR__, 2 );
$sandbox = sys_get_temp_dir() . '/intelligence-datamachine-contract-' . bin2hex( random_bytes( 8 ) );

try {
	mkdir( $sandbox . '/intelligence/tests/profiles', 0777, true );
	mkdir( $sandbox . '/intelligence/inc', 0777, true );
	mkdir( $sandbox . '/intelligence/inc/cli', 0777, true );
	mkdir( $sandbox . '/intelligence/inc/wiki', 0777, true );
	mkdir( $sandbox . '/data-machine/inc/Engine/Bundle', 0777, true );

	copy( $root . '/tests/profiles/datamachine-integration-contract-smoke.php', $sandbox . '/intelligence/tests/profiles/datamachine-integration-contract-smoke.php' );
	copy( $root . '/inc/class-intelligence-agent-config-projection-policy.php', $sandbox . '/intelligence/inc/class-intelligence-agent-config-projection-policy.php' );
	copy( $root . '/inc/cli/class-intelligence-wiki-brain-command.php', $sandbox . '/intelligence/inc/cli/class-intelligence-wiki-brain-command.php' );
	copy( $root . '/inc/wiki/class-intelligence-wiki-brains.php', $sandbox . '/intelligence/inc/wiki/class-intelligence-wiki-brains.php' );
	copy( $root . '/inc/wiki/class-intelligence-wiki-review-items.php', $sandbox . '/intelligence/inc/wiki/class-intelligence-wiki-review-items.php' );
	file_put_contents( $sandbox . '/data-machine/inc/Engine/Bundle/AgentConfigArtifactProjector.php', "<?php\nnamespace DataMachine\\Engine\\Bundle;\nfinal class AgentConfigArtifactProjector {}\n" );

	$script = $sandbox . '/intelligence/tests/profiles/datamachine-integration-contract-smoke.php';
	list( $status, $output ) = contract_bootstrap_run( $script, array() );
	contract_bootstrap_assert( 0 === $status, 'An incompatible sibling checkout cannot alter the standalone contract result' );
	contract_bootstrap_assert( str_contains( $output, '[SKIP] DATA_MACHINE_PATH is not configured' ), 'The standalone contract has a deterministic unconfigured result' );

	list( $status, $output ) = contract_bootstrap_run( $script, array( 'DATA_MACHINE_PATH' => $sandbox . '/missing-data-machine' ) );
	contract_bootstrap_assert( 1 === $status, 'An invalid explicit Data Machine dependency is rejected' );
	contract_bootstrap_assert( str_contains( $output, 'must point to a valid Data Machine source root' ), 'Invalid explicit dependency errors explain the required source root' );

	mkdir( $sandbox . '/fixture/inc/Engine/Bundle', 0777, true );
	mkdir( $sandbox . '/fixture/inc/Cli', 0777, true );
	file_put_contents(
		$sandbox . '/fixture/inc/Engine/Bundle/AgentConfigArtifactProjector.php',
		<<<'PHP'
<?php
namespace DataMachine\Engine\Bundle;
final class AgentConfigArtifactProjector {
	public static function tracked_payload( array $config ): array { unset( $config['intelligence']['context_servers'], $config['intelligence']['auth_refs'] ); return $config; }
	public static function backup_payload( array $config ): array { return $config; }
	public static function preserve_local_paths( array $incoming, array $local ): array { $incoming['intelligence']['context_servers'] = $local['intelligence']['context_servers']; $incoming['intelligence']['auth_refs'] = $local['intelligence']['auth_refs']; return $incoming; }
}
PHP
	);

	list( $status, $output ) = contract_bootstrap_run( $script, array( 'DATA_MACHINE_PATH' => $sandbox . '/fixture' ) );
	if ( 0 !== $status ) {
		fwrite( STDERR, $output );
	}
	contract_bootstrap_assert( 0 === $status, 'An explicit valid Data Machine dependency runs the integration contract' );
	contract_bootstrap_assert( str_contains( $output, 'All Intelligence Data Machine integration contracts passed.' ), 'The controlled dependency exercises the projection contract' );
} finally {
	$paths = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $sandbox, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $paths as $path ) {
		$path->isDir() ? rmdir( $path->getPathname() ) : unlink( $path->getPathname() );
	}
	rmdir( $sandbox );
}

echo "Data Machine integration contract bootstrap profile passed.\n";
