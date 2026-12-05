<?php
/**
 * Process-group lifecycle for standalone tests that spawn descendants.
 *
 * @package Intelligence\Tests
 */

/**
 * Owns all processes and temporary directories created by one test fixture.
 */
final class Intelligence_Test_Process_Group {
	private const TERMINATE_GRACE_SECONDS = 1.0;
	private const KILL_GRACE_SECONDS      = 1.0;

	private static int $owner_pid = 0;
	private static int $group_id  = 0;
	private static bool $cleaning = false;
	private static array $temporary_directories = array();

	/**
	 * Give the current test its own process group and install cleanup hooks.
	 */
	public static function claim(): bool {
		if ( self::$owner_pid > 0 ) {
			return self::$owner_pid === getmypid();
		}

		if (
			! function_exists( 'posix_getpgid' )
			|| ! function_exists( 'posix_setpgid' )
			|| ! function_exists( 'posix_kill' )
			|| ! function_exists( 'pcntl_async_signals' )
			|| ! function_exists( 'pcntl_signal' )
		) {
			return false;
		}

		$pid = getmypid();
		if ( posix_getpgid( $pid ) !== $pid && ! @posix_setpgid( $pid, $pid ) ) {
			return false;
		}
		if ( posix_getpgid( $pid ) !== $pid ) {
			return false;
		}

		self::$owner_pid = $pid;
		self::$group_id  = $pid;
		pcntl_async_signals( true );
		pcntl_signal( SIGINT, array( self::class, 'handle_signal' ) );
		pcntl_signal( SIGTERM, array( self::class, 'handle_signal' ) );
		register_shutdown_function( array( self::class, 'cleanup' ) );

		return true;
	}

	/**
	 * Register a test-owned temporary directory for shutdown removal.
	 */
	public static function register_temporary_directory( string $path ): void {
		$real_path = realpath( $path );
		$temp_root = realpath( sys_get_temp_dir() );
		if (
			false === $real_path
			|| false === $temp_root
			|| ! is_dir( $real_path )
			|| 0 !== strpos( $real_path, rtrim( $temp_root, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR )
		) {
			throw new InvalidArgumentException( 'Test cleanup only accepts existing directories below the system temporary directory.' );
		}

		self::$temporary_directories[ $real_path ] = true;
	}

	/**
	 * Stop the complete test process group and remove registered temp state.
	 */
	public static function cleanup(): void {
		if ( self::$cleaning || self::$owner_pid !== getmypid() ) {
			return;
		}
		self::$cleaning = true;

		if ( self::$group_id > 0 && posix_getpgid( self::$owner_pid ) === self::$group_id ) {
			pcntl_signal( SIGINT, SIG_IGN );
			pcntl_signal( SIGTERM, SIG_IGN );
			@posix_kill( -self::$group_id, SIGTERM );
			self::wait_for_group_members( self::TERMINATE_GRACE_SECONDS, false );
			self::wait_for_group_members( self::KILL_GRACE_SECONDS, true );
		}

		foreach ( array_keys( self::$temporary_directories ) as $path ) {
			self::remove_directory( $path );
		}
		self::$temporary_directories = array();
	}

	/**
	 * Run cleanup for an interrupt before preserving conventional signal status.
	 */
	public static function handle_signal( int $signal ): void {
		self::cleanup();
		exit( 128 + $signal );
	}

	/**
	 * Wait for group members, optionally escalating every survivor to SIGKILL.
	 */
	private static function wait_for_group_members( float $seconds, bool $kill ): void {
		$deadline = microtime( true ) + $seconds;
		do {
			$members = self::live_group_members();
			if ( empty( $members ) ) {
				return;
			}
			if ( $kill ) {
				foreach ( $members as $pid ) {
					@posix_kill( $pid, SIGKILL );
				}
			}
			usleep( 20000 );
		} while ( microtime( true ) < $deadline );
	}

	/**
	 * Return live, non-zombie members other than the fixture owner.
	 *
	 * @return int[]
	 */
	private static function live_group_members(): array {
		$output = shell_exec( 'ps -axo pid=,pgid=,stat=' );
		if ( ! is_string( $output ) ) {
			return array();
		}

		$members = array();
		foreach ( preg_split( '/\R/', trim( $output ) ) as $line ) {
			if ( ! preg_match( '/^\s*([0-9]+)\s+([0-9]+)\s+(\S+)/', $line, $matches ) ) {
				continue;
			}
			$pid = (int) $matches[1];
			if (
				self::$owner_pid === $pid
				|| self::$group_id !== (int) $matches[2]
				|| 'Z' === $matches[3][0]
				|| ! @posix_kill( $pid, 0 )
			) {
				continue;
			}
			$members[] = $pid;
		}

		return $members;
	}

	/**
	 * Remove one registered directory without following symlinks.
	 */
	private static function remove_directory( string $path ): void {
		if ( ! is_dir( $path ) ) {
			return;
		}

		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $iterator as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				@rmdir( $entry->getPathname() );
			} else {
				@unlink( $entry->getPathname() );
			}
		}
		@rmdir( $path );
	}
}
