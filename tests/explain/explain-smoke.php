<?php
/**
 * Focused contract coverage for the generic explain lane.
 *
 * php tests/explain/explain-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$GLOBALS['intel_explain_filters'] = array();

class WP_Error {
	private string $code;
	private string $message;
	private $data;

	public function __construct( string $code, string $message, $data = null ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}

	public function get_error_code(): string {
		return $this->code;
	}

	public function get_error_message(): string {
		return $this->message;
	}

	public function get_error_data() {
		return $this->data;
	}
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function add_filter( string $hook, callable $callback ): void {
	$GLOBALS['intel_explain_filters'][ $hook ][] = $callback;
}

function apply_filters( string $hook, $value ) {
	foreach ( $GLOBALS['intel_explain_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}

function wp_strip_all_tags( $value ) {
	return strip_tags( (string) $value );
}

function esc_url_raw( $value ) {
	return (string) $value;
}

function get_current_user_id() {
	return 19;
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-access-provenance.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-provider-diagnostics.php';
require_once dirname( __DIR__, 2 ) . '/inc/explain/class-intelligence-explain-envelope.php';
require_once dirname( __DIR__, 2 ) . '/inc/explain/class-intelligence-explain.php';

function intel_explain_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "[FAIL] {$message}\n" );
		exit( 1 );
	}
	echo "[PASS] {$message}\n";
}

function intel_explain_reset(): void {
	$GLOBALS['intel_explain_filters'] = array();
}

function intel_explain_declarations( array $declarations, array $adapters ): void {
	add_filter( 'intelligence_explain_resolvers', static fn() => $declarations );
	add_filter( 'intelligence_explain_adapters', static fn() => $adapters );
}

echo "=== explain-smoke ===\n";
$received = array();
$callback = static function ( array $request ) use ( &$received ): array {
	$received = $request;
	return array(
		'explanation' => array(
			'summary'  => 'A generic result.',
			'facts'    => array(
				array(
					'key'   => 'example:kind',
					'value' => array(
						'name'    => 'record',
						'enabled' => false,
					),
				),
			),
			'unknowns' => array( array( 'key' => 'example:age', 'value' => 'unknown' ) ),
			'warnings' => array( array( 'key' => 'example:scope', 'value' => 'partial' ) ),
		),
		'evidence'    => array( array( 'ref' => 'evidence:1', 'attributes' => array( 'ordinal' => 1 ) ) ),
		'access'      => array( 'provenance' => array( array( 'source_visibility' => 'source-restricted' ) ) ),
		'metadata'    => array( 'projection' => array( 'fields' => array( 'kind', 'age' ) ) ),
	);
};
$declaration = array(
	'source'       => 'records',
	'source_label' => 'Records',
	'adapter'      => 'example.adapter',
	'url_pattern'  => '~^https://example.test/records/~',
);
$context_schema = array(
	'type'                 => 'object',
	'required'             => array( 'mode' ),
	'additionalProperties' => false,
	'properties'           => array(
		'mode' => array(
			'type' => 'string',
			'enum' => array( 'full', 'brief' ),
		),
	),
);
$adapter        = array(
	'example.adapter' => array(
		'source'         => 'records',
		'callback'       => $callback,
		'context_schema' => $context_schema,
	),
);

echo "[1] URL routing and adapter boundary\n";
intel_explain_reset();
intel_explain_declarations( array( $declaration ), $adapter );
$result = Intelligence_Explain::run(
	array(
		'ref'        => 'https://example.test/records/8',
		'context'    => array( 'mode' => 'full' ),
		'agent_slug' => 'agent-a',
		'server'     => 'server-a',
	)
);
intel_explain_assert( true === $result['success'] && 'url' === $result['resolved']['via'], 'unique URL resolver succeeds' );
intel_explain_assert( array( 'target', 'context', 'runtime' ) === array_keys( $received ), 'adapter receives only contract fields' );
intel_explain_assert( array( 'mode' => 'full' ) === $received['context'], 'explicit context is forwarded unchanged' );
intel_explain_assert( 'agent-a' === $received['runtime']['agent_slug'] && 'server-a' === $received['runtime']['server'], 'explicit runtime values are forwarded' );
intel_explain_assert( ! isset( $received['target']['mode'] ) && ! isset( $received['runtime']['mode'] ), 'context keys are not injected into target or runtime' );
intel_explain_assert( 'source-restricted' === $result['access']['source_visibility'], 'restrictive access provenance survives' );
intel_explain_assert( false === $result['explanation']['facts'][0]['value']['enabled'], 'structured fact values preserve scalar types' );
intel_explain_assert( 'evidence:1' === $result['evidence'][0]['ref'], 'evidence does not require a namespaced fact key' );
intel_explain_assert( 'kind' === $result['metadata']['projection']['fields'][0], 'nested generic metadata survives normalization' );

echo "[2] Explicit source id forms\n";
intel_explain_reset();
$id_declaration = array(
	'source'            => 'records',
	'source_label'      => 'Records',
	'adapter'           => 'example.adapter',
	'source_id_pattern' => '~^[0-9]+$~',
);
intel_explain_declarations( array( $id_declaration ), $adapter );
$qualified = Intelligence_Explain::run( array( 'ref' => 'records:9', 'context' => array( 'mode' => 'full' ) ) );
$bare      = Intelligence_Explain::run( array( 'ref' => '10', 'source' => 'RECORDS', 'context' => array( 'mode' => 'full' ) ) );
intel_explain_assert( true === $qualified['success'] && 'source-id' === $qualified['resolved']['via'], 'source:id resolves deterministically' );
intel_explain_assert( true === $bare['success'] && 'explicit-source' === $bare['resolved']['via'], 'bare id resolves only with explicit source' );

echo "[3] Closed failures never invoke adapters\n";
$calls = 0;
$never = static function () use ( &$calls ): array {
	++$calls;
	return array();
};
intel_explain_reset();
intel_explain_declarations(
	array( $id_declaration ),
	array( 'example.adapter' => array( 'source' => 'records', 'callback' => $never ) )
);
$unmatched = Intelligence_Explain::run( array( 'ref' => 'nope', 'source' => 'records', 'context' => array() ) );
intel_explain_reset();
intel_explain_declarations( array( $id_declaration, $id_declaration ), $adapter );
$ambiguous = Intelligence_Explain::run( array( 'ref' => 'records:9', 'context' => array( 'mode' => 'full' ) ) );
intel_explain_assert( 'no_resolver' === $unmatched['error']['code'], 'unmatched ref fails closed' );
intel_explain_assert( 0 === $calls, 'unmatched ref does not invoke the adapter' );
intel_explain_assert( 'ambiguous_ref' === $ambiguous['error']['code'], 'ambiguous ref fails closed' );

echo "[4] Context schemas validate values and allowed properties\n";
intel_explain_reset();
intel_explain_declarations( array( $id_declaration ), $adapter );
$missing_context = Intelligence_Explain::run( array( 'ref' => 'records:9', 'context' => array() ) );
$wrong_type      = Intelligence_Explain::run( array( 'ref' => 'records:9', 'context' => array( 'mode' => 1 ) ) );
$unknown_key     = Intelligence_Explain::run( array( 'ref' => 'records:9', 'context' => array( 'mode' => 'full', 'ambient' => 'blocked' ) ) );
$list_context    = Intelligence_Explain::run( array( 'ref' => 'records:9', 'context' => array( 'not-an-object' ) ) );
intel_explain_assert( 'invalid_context' === $missing_context['error']['code'], 'required context is enforced' );
intel_explain_assert( 'invalid_context' === $wrong_type['error']['code'], 'context property types are enforced' );
intel_explain_assert( 'invalid_context' === $unknown_key['error']['code'], 'undeclared context properties can be rejected' );
intel_explain_assert( 'invalid_context' === $list_context['error']['code'], 'non-object context is rejected' );

echo "[5] Adapter failures normalize with bounded diagnostics\n";
intel_explain_reset();
intel_explain_declarations(
	array( $id_declaration ),
	array(
		'example.adapter' => array(
			'source'   => 'records',
			'callback' => static fn() => array( 'invalid' => true ),
		),
	)
);
$bad_response = Intelligence_Explain::run( array( 'ref' => 'records:9' ) );
intel_explain_reset();
intel_explain_declarations(
	array( $id_declaration ),
	array(
		'example.adapter' => array(
			'source'   => 'records',
			'callback' => static fn() => array(
				'success'     => false,
				'error'       => array( 'code' => 'upstream_timeout', 'message' => 'The upstream request timed out.' ),
				'diagnostics' => array( array( 'code' => 'retry_available', 'message' => 'Retry with a shorter range.' ) ),
			),
		),
	)
);
$declared_failure = Intelligence_Explain::run( array( 'ref' => 'records:9' ) );
intel_explain_reset();
intel_explain_declarations(
	array( $id_declaration ),
	array(
		'example.adapter' => array(
			'source'   => 'records',
			'callback' => static fn() => new WP_Error(
				'provider_unavailable',
				'The provider is unavailable.',
				array( 'providers' => array( array( 'provider' => 'records', 'status' => 'unavailable' ) ) )
			),
		),
	)
);
$wp_error_failure = Intelligence_Explain::run( array( 'ref' => 'records:9' ) );
intel_explain_reset();
intel_explain_declarations(
	array( $id_declaration ),
	array(
		'example.adapter' => array(
			'source'   => 'records',
			'callback' => static function (): array {
				throw new RuntimeException( 'private failure' );
			},
		),
	)
);
$adapter_exception = Intelligence_Explain::run( array( 'ref' => 'records:9' ) );
intel_explain_assert( 'invalid_response' === $bad_response['error']['code'], 'invalid adapter response is normalized' );
intel_explain_assert( 'adapter_failure' === $declared_failure['error']['code'] && 2 === count( $declared_failure['diagnostics'] ), 'declared failure preserves adapter diagnostics under a stable core error' );
intel_explain_assert( 'provider_unavailable' === $wp_error_failure['diagnostics'][0]['code'] && 'unavailable' === $wp_error_failure['providers'][0]['status'], 'WP_Error data becomes bounded provider diagnostics' );
intel_explain_assert( 'adapter_failure' === $adapter_exception['error']['code'] && ! str_contains( json_encode( $adapter_exception ), 'private failure' ), 'exceptions normalize without leaking details' );

echo "[6] Explanation records and nested values are bounded\n";
$many    = array_fill( 0, 51, array( 'key' => 'example:field', 'value' => str_repeat( 'x', 1100 ) ) );
$bounded = Intelligence_Explain_Envelope::success(
	'records:9',
	array(),
	array(
		'explanation' => array(
			'facts'    => $many,
			'unknowns' => $many,
			'warnings' => $many,
		),
		'evidence'    => array_fill( 0, 51, array( 'ref' => 'evidence:1' ) ),
		'metadata'    => array( 'items' => range( 1, 51 ) ),
	)
);
intel_explain_assert( 50 === count( $bounded['explanation']['facts'] ) && 50 === count( $bounded['explanation']['unknowns'] ) && 50 === count( $bounded['explanation']['warnings'] ) && 50 === count( $bounded['evidence'] ), 'facts, unknowns, warnings, and evidence lists are bounded' );
intel_explain_assert( 1000 === strlen( $bounded['explanation']['facts'][0]['value'] ), 'adapter text values are bounded' );
intel_explain_assert( 50 === count( $bounded['metadata']['items'] ), 'nested metadata lists are bounded' );

echo "All explain smoke tests passed.\n";
