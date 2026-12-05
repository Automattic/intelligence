<?php
/**
 * Deterministic coverage for exact URL search through the read lane.
 *
 * Run: php tests/search/exact-url-read-fast-path-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

function wp_strip_all_tags( string $text ): string {
	return strip_tags( $text );
}

function apply_filters( string $hook, $value ) {
	if ( 'intelligence_search_result' === $hook && ! empty( $value['results'][0]['meta']['exact_reference'] ) ) {
		$value['stats']['docs:blog'] = array( 'count' => 1 );
		$value['providers'][] = array(
			'provider'     => 'docs:blog',
			'label'        => 'Docs:blog',
			'capabilities' => array(
				'backing_provider' => 'docs',
				'logical_source'   => 'blog',
			),
		);
	}
	return $value;
}

class Intelligence_Search_Window {
	public static function resolve( array $opts ): array { return array(); }
	public static function filter( array $results, array $window ): array { return $results; }
	public static function is_active( array $window ): bool { return false; }
}

class Intelligence_Search_Operator_Translator {
	public static function normalize( array $operators ): array { return $operators; }
}

class Intelligence_Search_Local {
	public static function wiki( string $query, int $per_source, array $window ): array { return array(); }
	public static function memory( string $query, int $per_source, string $agent_slug ): array { return array(); }
}

class Intelligence_Search_Abilities {
	public static function discover(): array { return array(); }
	public static function search( string $query, array $opts ): array { return array( 'results' => array(), 'stats' => array() ); }
}

class Intelligence_Search_Remote {
	public static int $calls = 0;
	public static function search( string $query, array $opts, array $foreground = array() ): array {
		++self::$calls;
		return array( 'foreground' => array_map( static fn( callable $task ): array => $task(), $foreground ), 'results' => array( array( 'source_type' => 'remote', 'id' => 'secondary', 'title' => 'Secondary URL citation', 'read_ref' => 'remote:secondary', 'score' => 0.8 ) ), 'stats' => array() );
	}
}

class Intelligence_Read_Ref_Parser {
	public static function looks_like_url( string $value ): bool { return str_starts_with( $value, 'https://' ); }
	public static function is_local_url( string $value ): bool { return str_starts_with( $value, 'https://site.test/' ); }
}

class Intelligence_Read {
	public static int $calls = 0;
	public static array $last_opts = array();
	public static bool $resolve = true;
	public static bool $preview = false;
	public static function run( array $opts ): array {
		++self::$calls;
		self::$last_opts = $opts;
		if ( ! self::$resolve ) {
			return array( 'success' => false, 'ref' => $opts['ref'], 'resolved' => array(), 'error' => 'No resolver matched.' );
		}
		$source = ! empty( $opts['source'] )
			? (string) $opts['source']
			: ( Intelligence_Read_Ref_Parser::is_local_url( $opts['ref'] ) ? 'wiki' : 'docs' );
		$source_label = 'docs' === $source ? 'Blog' : ucfirst( $source );
		$result = array(
			'success' => true,
			'ref'     => $opts['ref'],
			'resolved' => array( 'source' => $source, 'source_label' => $source_label, 'id' => 'canonical', 'url' => $opts['ref'], 'via' => Intelligence_Read_Envelope::VIA_URL_MATCH ),
			'title'   => 'Canonical document',
			'body'    => 'Canonical body.',
		);
		if ( self::$preview ) {
			$result['metadata']['_intelligence_read_hydration']['preview_only'] = true;
		}
		return $result;
	}
}

require_once __DIR__ . '/../../inc/search/class-intelligence-search-result.php';
require_once __DIR__ . '/../../inc/class-intelligence-provider-diagnostics.php';
require_once __DIR__ . '/../../inc/read/class-intelligence-read-envelope.php';
require_once __DIR__ . '/../../inc/search/class-intelligence-search.php';

$failures = array();
$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( ! $condition ) {
		$failures[] = $message;
	}
};
$url = 'https://docs.example.test/canonical';

$result = Intelligence_Search::run( $url );
$assert( 1 === Intelligence_Read::$calls, 'resolvable URL uses the read lane' );
$assert( 0 === Intelligence_Search_Remote::$calls, 'resolvable URL skips broad federation' );
$assert( $url === ( $result['results'][0]['read_ref'] ?? '' ), 'exact result has a hydratable URL read_ref' );
$assert( true === ( $result['results'][0]['meta']['exact_reference'] ?? false ), 'exact result keeps the ordinary schema with exact metadata' );
$assert( 'docs' === ( $result['results'][0]['source_type'] ?? '' ) && 'Blog' === ( $result['results'][0]['source_label'] ?? '' ), 'exact result preserves human Blog labeling with docs provenance' );
$assert( 1 === ( $result['stats']['blog']['count'] ?? 0 ) && ! isset( $result['stats']['docs:blog'] ), 'exact result uses the logical source as its stats key' );
$provider = array_column( (array) ( $result['providers'] ?? array() ), null, 'provider' )['blog'] ?? array();
$assert( 'Blog' === ( $provider['label'] ?? '' ) && 'docs' === ( $provider['capabilities']['backing_provider'] ?? '' ), 'provider projection retains the Blog source and docs backing provenance' );
$assert( ! isset( $result['stats']['docs:blog'] ) && ! isset( array_column( (array) ( $result['providers'] ?? array() ), null, 'provider' )['docs:blog'] ), 'final public envelope removes the duplicate backing-plus-label pseudo-provider' );
$assert( 'exact_reference_resolved' === ( $result['diagnostics'][0]['code'] ?? '' ), 'successful exact resolution is diagnosed' );

$scoped = Intelligence_Search::finalize(
	'Blog updates',
	array(),
	array( array( 'source_type' => 'docs', 'source_label' => 'Blog', 'id' => 'search-result', 'title' => 'Blog update' ) ),
	array( 'docs:blog' => array( 'count' => 1, 'error' => '' ) )
);
$assert( isset( $scoped['stats']['docs:blog'] ) && isset( array_column( (array) ( $scoped['providers'] ?? array() ), null, 'provider' )['docs:blog'] ), 'ordinary qualified provider scopes remain intact without exact-reference provenance' );

Intelligence_Read::$resolve = false;
$result = Intelligence_Search::run( $url );
$assert( 1 === Intelligence_Search_Remote::$calls, 'unresolved URL falls back to federated search' );
$assert( 'secondary' === ( $result['results'][0]['id'] ?? '' ), 'fallback retains ordinary remote search results' );
$assert( 'exact_reference_fallback' === ( $result['diagnostics'][0]['code'] ?? '' ), 'fallback is diagnosed' );

Intelligence_Read::$resolve = true;
Intelligence_Read::$preview = true;
$remote_calls = Intelligence_Search_Remote::$calls;
Intelligence_Search::run( $url );
$assert( $remote_calls + 1 === Intelligence_Search_Remote::$calls, 'search-preview reads fall back to federated search' );
Intelligence_Read::$preview = false;

$result = Intelligence_Search::run( $url, array( 'sources' => array( 'handbook' ) ) );
$assert( 'handbook' === ( Intelligence_Read::$last_opts['source'] ?? '' ), 'single explicit source is preserved as the read override' );
$assert( 'handbook' === ( $result['results'][0]['source_type'] ?? '' ), 'explicit source result retains its source' );

$read_calls = Intelligence_Read::$calls;
$remote_calls = Intelligence_Search_Remote::$calls;
Intelligence_Search::run( $url, array( 'include_remote' => false, 'include_abilities' => false ) );
$assert( $read_calls === Intelligence_Read::$calls, 'external URL with local-only skips the read lane' );
$assert( $remote_calls === Intelligence_Search_Remote::$calls, 'external URL with local-only skips federation' );

$wiki_url = 'https://site.test/wiki/canonical';
$result   = Intelligence_Search::run( $wiki_url, array( 'include_remote' => false, 'include_abilities' => false ) );
$assert( $read_calls + 1 === Intelligence_Read::$calls, 'local wiki URL with local-only uses the read lane' );
$assert( '' === ( Intelligence_Read::$last_opts['source'] ?? null ), 'local wiki URL is not forced into a source slug' );
$assert( 'wiki' === ( $result['results'][0]['source_type'] ?? '' ), 'local wiki URL returns the local wiki result' );

$result = Intelligence_Search::run( $wiki_url, array( 'sources' => array( 'wiki' ), 'include_remote' => false, 'include_abilities' => false ) );
$assert( '' === ( Intelligence_Read::$last_opts['source'] ?? null ), 'explicit wiki source preserves local URL parsing' );
$assert( 'wiki' === ( $result['results'][0]['source_type'] ?? '' ), 'explicit wiki source returns the local wiki result' );

$read_calls = Intelligence_Read::$calls;
$remote_calls = Intelligence_Search_Remote::$calls;
Intelligence_Search::run( $url, array( 'operators' => array( 'state' => 'open' ) ) );
$assert( $read_calls === Intelligence_Read::$calls, 'URL with operators retains search semantics without a read attempt' );
$assert( $remote_calls + 1 === Intelligence_Search_Remote::$calls, 'URL with operators reaches federated search' );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo "exact URL read fast path smoke passed\n";
