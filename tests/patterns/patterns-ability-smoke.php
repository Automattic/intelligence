<?php
/**
 * Smoke coverage for deterministic provider-neutral pattern analysis.
 *
 * Run: php tests/patterns/patterns-ability-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
$standalone = ! class_exists( 'Intelligence_SearchAbility' );
$using_registration_stub = ! function_exists( 'wp_register_ability' );
if ( ! function_exists( 'wp_strip_all_tags' ) ) { function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); } }
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value ): string { return (string) json_encode( $value ); } }
if ( ! function_exists( 'apply_filters' ) ) { function apply_filters( string $hook, $value ) { if ( 'intelligence_patterns_hydration_timeout' === $hook && isset( $GLOBALS['intelligence_patterns_hydration_timeout'] ) ) { return $GLOBALS['intelligence_patterns_hydration_timeout']; } return 'intelligence_patterns_noise_patterns' === $hook ? array_merge( $value, array( '/^auto-generated status$/' ) ) : $value; } }
if ( ! function_exists( '__' ) ) { function __( string $text ): string { return $text; } }
if ( ! function_exists( 'current_user_can' ) ) { function current_user_can( string $capability ): bool { return 'read' === $capability; } }
if ( ! function_exists( 'doing_action' ) ) { function doing_action( string $hook ): bool { return 'wp_abilities_api_init' === $hook; } }
if ( ! function_exists( 'did_action' ) ) { function did_action( string $hook ): int { return 0; } }
if ( ! function_exists( 'add_action' ) ) { function add_action( string $hook, callable $callback ): void {} }
if ( ! function_exists( 'wp_register_ability' ) ) { function wp_register_ability( string $slug, array $config ): void { $GLOBALS['intel_registered_abilities'][ $slug ] = $config; } }
if ( ! class_exists( 'WP_Ability' ) ) { class WP_Ability {} }

if ( $standalone ) { function intel_pattern_json_body( int $id, string $text, string $wrapper = '' ): string {
	$body = array( 'group_id' => 1000, 'tool' => 'get-ticket', 'metadata' => array( 'description' => 'Provider transport metadata shared across every unrelated record response.' ), 'diagnostics' => array( array( 'message' => 'Provider response loaded through the same transport adapter.' ) ), 'response' => array( 'summary' => 'Wrapper transport context shared by every unrelated record.' ), 'augmentations' => array( 'comments' => array( 'comments' => array( array( 'id' => $id, 'plain_body' => $text, 'html_body' => '<p>Duplicate HTML payment body.</p>' ) ) ) ) );
	if ( 'item' === $wrapper ) {
		$body = array_merge( array( 'content_text' => $text ), $body );
	}
	return wp_json_encode( '' === $wrapper ? $body : array( $wrapper => $body ) );
} }

if ( $standalone ) { class Intelligence_SearchAbility {
	public static array $input = array();
	public static array $inputs = array();
	public static array $response = array();
	public static function execute( array $input ): array {
		self::$input = $input;
		self::$inputs[] = $input;
		if ( ! empty( self::$response ) ) {
			return self::$response;
		}
		if ( 'projection isolation' === ( $input['query'] ?? '' ) ) {
			return array( 'success' => true, 'results' => array(
				array( 'read_ref' => 'evidence:1', 'title' => 'Structured account issue', 'source_type' => 'support', 'score' => 0.9 ),
				array( 'read_ref' => 'evidence:2', 'title' => 'Structured media issue', 'source_type' => 'support', 'score' => 0.8 ),
				array( 'read_ref' => 'fallback:1', 'title' => 'Fallback template one', 'source_type' => 'support', 'score' => 0.7 ),
				array( 'read_ref' => 'fallback:2', 'title' => 'Fallback template two', 'source_type' => 'support', 'score' => 0.6 ),
			), 'providers' => array( array( 'provider' => 'support' ) ) );
		}
		return array( 'success' => true, 'results' => array(
			array( 'read_ref' => 'slack:1', 'title' => 'Gateway timeout', 'permalink' => 'https://example.test/1', 'source_type' => 'slack', 'score' => 0.9, 'access' => array( 'source_visibility' => 'restricted', 'provenance' => array( 'search' ) ), 'meta' => array( 'team' => 'Payments', 'owner' => 'Ada' ) ),
			array( 'read_ref' => 'slack:2', 'title' => 'Checkout retry', 'permalink' => 'https://example.test/2', 'source_type' => 'slack', 'score' => 0.8, 'meta' => array( 'team' => 'Payments', 'owner' => 'Ada' ) ),
			array( 'read_ref' => 'slack:3', 'title' => 'Unrelated report', 'permalink' => 'https://example.test/3', 'source_type' => 'slack', 'score' => 0.7, 'meta' => array( 'team' => 'Analytics' ) ),
			array( 'read_ref' => 'slack:4', 'title' => 'Beyond bound', 'permalink' => 'https://example.test/4', 'source_type' => 'slack', 'score' => 0.7 ),
		), 'providers' => array( array( 'provider' => 'slack' ) ) );
	}
} }
if ( $standalone ) { class Intelligence_ReadAbility {
	public static array $refs = array();
	public static function execute( array $input ): array {
		self::$refs[] = $input['ref'];
		$bodies = array(
			'slack:1' => intel_pattern_json_body( 100001, 'Payment checkout retry fails when gateway timeout occurs repeatedly.', 'result' ),
			'slack:2' => intel_pattern_json_body( 100002, 'Gateway timeout makes payment checkout retry fail for customers.', 'item' ),
			'slack:3' => intel_pattern_json_body( 100003, 'Analytics dashboard chart needs a separate aggregation query.' ),
			'evidence:1' => 'Account verification cannot complete after an identity document upload.',
			'evidence:2' => 'Media library images fail to generate thumbnails after replacement.',
			'fallback:1' => 'Thank you for contacting support. Our team will review your request shortly.',
			'fallback:2' => 'Thank you for contacting support. Our team will review your request today.',
		);
		$evidence = str_starts_with( $input['ref'], 'evidence:' ) ? array( 'schema' => 'intelligence/structured-evidence/v1' ) : array();
		return array( 'success' => true, 'ref' => $input['ref'], 'title' => 'Hydrated ' . $input['ref'], 'body' => $bodies[ $input['ref'] ] ?? '', 'body_format' => str_starts_with( $input['ref'], 'slack:' ) ? 'json' : 'text', 'timestamp' => '2026-07-24T00:00:00Z', 'author' => 'Ada', 'resolved' => array( 'source' => 'slack', 'url' => 'https://example.test/' . substr( $input['ref'], -1 ) ), 'access' => array( 'principal' => array( 'id' => 'user-1' ) ), 'metadata' => array( 'team' => 'Payments', 'owner' => 'Ada' ), 'evidence' => $evidence );
	}
} }

require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-patterns-ability.php';
( new Intelligence_Patterns_Ability() );

$result = $standalone ? Intelligence_Patterns_Ability::execute( array( 'query' => 'checkout', 'sources' => array( 'slack' ), 'limit' => 3, 'since' => '7d' ) ) : array();
if ( $standalone ) { Intelligence_Patterns_Ability::execute( array( 'query' => 'checkout', 'sources' => array( 'slack' ), 'limit' => 100, 'since' => '7d' ) ); }
$mixed_projection = $standalone ? Intelligence_Patterns_Ability::execute( array( 'query' => 'projection isolation', 'limit' => 4 ) ) : array();
$structured_projection = $standalone ? Intelligence_Patterns_Ability::execute( array( 'query' => 'projection isolation', 'limit' => 4, 'required_evidence_projection' => 'intelligence/structured-evidence/v1' ) ) : array();
$direct = Intelligence_Patterns_Ability::analyze_documents( array(
	array( 'body' => 'Thanks!', 'ref' => 'slack:noise' ),
	array( 'body' => 'Auto-generated status', 'ref' => 'slack:plugin-noise' ),
	array( 'body' => 'A unique one off deployment anomaly happened.', 'ref' => 'slack:single' ),
	array( 'body' => 'Payment checkout retry hits gateway timeout.', 'ref' => 'slack:pay-1', 'score' => 0.9, 'access' => array( 'source_visibility' => 'restricted' ) ),
	array( 'body' => 'Gateway timeout breaks payment checkout retry.', 'ref' => 'slack:pay-2', 'score' => 0.9, 'access' => array( 'source_visibility' => 'restricted' ) ),
	array( 'body' => 'Analytics chart aggregation query is delayed.', 'ref' => 'slack:analytics-1', 'score' => 0.2 ),
	array( 'body' => 'Analytics chart aggregation query is slow.', 'ref' => 'slack:analytics-2', 'score' => 0.2 ),
) );
$bridge_documents = array(
	array( 'body' => 'alpha beta gamma delta', 'ref' => 'bridge:a', 'score' => 0.5 ),
	array( 'body' => 'alpha beta gamma epsilon', 'ref' => 'bridge:b', 'score' => 0.5 ),
	array( 'body' => 'beta gamma epsilon zeta', 'ref' => 'bridge:c', 'score' => 0.5 ),
);
$ordered = Intelligence_Patterns_Ability::analyze_documents( $bridge_documents );
$reversed = Intelligence_Patterns_Ability::analyze_documents( array_reverse( $bridge_documents ) );
$single = Intelligence_Patterns_Ability::analyze_documents( array( array( 'body' => 'One isolated support symptom.', 'ref' => 'single:1' ) ) );
$weighted = Intelligence_Patterns_Ability::analyze_documents( array(
	array( 'body' => 'Hello support please help with this website issue. Checkout gateway timeout prevents payment.', 'ref' => 'weighted:checkout-1' ),
	array( 'body' => 'Hello support please help with this website issue. Payment checkout fails after gateway timeout.', 'ref' => 'weighted:checkout-2' ),
	array( 'body' => 'Hello support please help with this website issue. Domain transfer authorization code is missing.', 'ref' => 'weighted:domain' ),
	array( 'body' => 'Hello support please help with this website issue. Image gallery crops portrait thumbnails.', 'ref' => 'weighted:image' ),
) );
$duplicate_only = Intelligence_Patterns_Ability::analyze_documents( array(
	array( 'body' => 'A customer reports that copied pages lose their block layout after migration.', 'ref' => 'ticket:1001', 'metadata' => array( 'requester_id' => 'customer-1' ) ),
	array( 'body' => 'A customer reports copied pages lose their block layout after migration in this follow-up.', 'ref' => 'ticket:1002', 'metadata' => array( 'requester_id' => 'customer-1' ) ),
) );
$independent = Intelligence_Patterns_Ability::analyze_documents( array(
	array( 'body' => 'Payment checkout retry fails when gateway timeout occurs repeatedly.', 'ref' => 'ticket:original', 'score' => 0.9, 'metadata' => array( 'requester_id' => 'customer-1' ), 'access' => array( 'source_visibility' => 'restricted' ) ),
	array( 'body' => 'Payment checkout retry fails when gateway timeout occurs repeatedly.', 'ref' => 'ticket:follow-up', 'score' => 0.8, 'metadata' => array( 'requester_id' => 'customer-1' ), 'access' => array( 'source_visibility' => 'restricted' ) ),
	array( 'body' => 'Gateway timeout makes payment checkout retry fail repeatedly.', 'ref' => 'ticket:independent', 'score' => 0.7, 'metadata' => array( 'requester_id' => 'customer-2' ), 'access' => array( 'source_visibility' => 'public' ) ),
) );
$french = Intelligence_Patterns_Ability::analyze_documents( array(
	array( 'body' => "Je voudrais d'abord placer le titre ainsi sous l'image principale avec votre aide.", 'ref' => 'fr:heading' ),
	array( 'body' => 'Après migration, les blocs manquent et la mise en page reste cassée; aide ainsi demandée.', 'ref' => 'fr:spectra' ),
	array( 'body' => 'Le paiement échoue avec une erreur passerelle pendant la validation commande.', 'ref' => 'fr:payment-1' ),
	array( 'body' => 'La validation commande échoue lorsque une erreur passerelle bloque le paiement.', 'ref' => 'fr:payment-2' ),
) );
$bounded_documents = array();
for ( $index = 0; $index < 101; ++$index ) {
	$bounded_documents[] = array( 'body' => sprintf( 'symptom%03da unique%03db detail%03dc', $index, $index, $index ), 'ref' => sprintf( 'bound:%03d', $index ) );
}
$bounded = Intelligence_Patterns_Ability::analyze_documents( $bounded_documents );
$projection_method = new ReflectionMethod( Intelligence_Patterns_Ability::class, 'clustering_text' );
$context_projection = $projection_method->invoke( null, array( 'body_format' => 'json', 'body' => wp_json_encode( array( 'items' => array( array( 'source_context' => 'Primary source report.' ), array( 'context' => 'Secondary source report.' ) ) ) ) ) );
$hydrated_refs = $standalone ? Intelligence_ReadAbility::$refs : array();
if ( $standalone ) {
	Intelligence_SearchAbility::$response = array(
		'success' => true,
		'results' => array(),
		'providers' => array( array( 'provider' => 'zendesk', 'status' => 'load_failed' ) ),
		'diagnostics' => array( array( 'code' => 'provider_load_failed', 'provider' => 'zendesk', 'message' => 'Empty response from provider search tool(s).', 'next_commands' => array( 'wp intelligence sources doctor --tools', 'wp intelligence patterns "checkout" --in=zendesk' ) ) ),
	);
	$all_failed = Intelligence_Patterns_Ability::execute( array( 'query' => 'checkout', 'sources' => array( 'zendesk' ) ) );
	Intelligence_SearchAbility::$response = array(
		'success' => true,
		'results' => array( array( 'read_ref' => 'slack:1', 'title' => 'Gateway timeout', 'source_type' => 'slack', 'score' => 0.9 ) ),
		'providers' => array( array( 'provider' => 'slack', 'status' => 'available' ), array( 'provider' => 'zendesk', 'status' => 'load_failed' ) ),
		'diagnostics' => array( array( 'code' => 'provider_load_failed', 'provider' => 'zendesk', 'message' => 'Empty response from provider search tool(s).', 'next_commands' => array( 'wp intelligence sources doctor --tools' ) ) ),
	);
	$partial = Intelligence_Patterns_Ability::execute( array( 'query' => 'checkout', 'sources' => array( 'slack', 'zendesk' ) ) );
	Intelligence_SearchAbility::$response = array(
		'success' => true,
		'results' => array(),
		'providers' => array( array( 'provider' => 'slack', 'status' => 'available' ) ),
	);
	$zero_results = Intelligence_Patterns_Ability::execute( array( 'query' => 'checkout', 'sources' => array( 'slack' ) ) );
	Intelligence_SearchAbility::$response = array();
	$GLOBALS['intelligence_patterns_hydration_timeout'] = PHP_FLOAT_MIN;
	$deadline = Intelligence_Patterns_Ability::execute( array( 'query' => 'checkout', 'sources' => array( 'slack' ), 'limit' => 3 ) );
	unset( $GLOBALS['intelligence_patterns_hydration_timeout'] );
}

$failures = array();
if ( $standalone && ( 3 !== (int) ( Intelligence_SearchAbility::$inputs[0]['limit'] ?? 0 ) || 3 !== (int) ( Intelligence_SearchAbility::$inputs[0]['per_source'] ?? 0 ) || array( 'slack' ) !== Intelligence_SearchAbility::$inputs[0]['sources'] ) ) { $failures[] = 'patterns did not pass bounded source-scoped search input through the search contract'; }
if ( $standalone && ( 100 !== (int) ( Intelligence_SearchAbility::$inputs[1]['limit'] ?? 0 ) || 100 !== (int) ( Intelligence_SearchAbility::$inputs[1]['per_source'] ?? 0 ) ) ) { $failures[] = 'patterns truncated expanded single-source corpus limits'; }
if ( $standalone && array( 'slack:1', 'slack:2', 'slack:3', 'slack:1', 'slack:2', 'slack:3', 'slack:4', 'evidence:1', 'evidence:2', 'fallback:1', 'fallback:2', 'evidence:1', 'evidence:2', 'fallback:1', 'fallback:2' ) !== $hydrated_refs ) { $failures[] = 'patterns did not hydrate exactly the bounded search corpus through read refs'; }
if ( $standalone && ( 3 !== (int) ( $result['corpus']['bounded_results'] ?? 0 ) || 3 !== (int) ( $result['corpus']['hydrated'] ?? 0 ) ) ) { $failures[] = 'bounded corpus/hydration counts are incorrect'; }
if ( $standalone && ( 'partial' !== ( $deadline['status'] ?? '' ) || 0 !== (int) ( $deadline['corpus']['hydration_attempted'] ?? -1 ) || 0 !== (int) ( $deadline['corpus']['hydrated'] ?? -1 ) || 3 !== (int) ( $deadline['diagnostics'][3]['skipped'] ?? -1 ) || 'pattern_hydration_deadline' !== ( $deadline['diagnostics'][3]['code'] ?? '' ) ) ) { $failures[] = 'hydration deadline stops unread refs, returns partial success, and reports typed attempt counts'; }
if ( $standalone && ( 1 !== count( $result['patterns'] ) || 2 !== (int) ( $result['patterns'][0]['count'] ?? 0 ) ) ) { $failures[] = 'token clustering or singleton exclusion is incorrect'; }
if ( $standalone && ( 1 !== count( $mixed_projection['patterns'] ) || ! empty( $structured_projection['patterns'] ) || 2 !== (int) ( $structured_projection['corpus']['hydration']['structured'] ?? 0 ) || 2 !== (int) ( $structured_projection['corpus']['hydration']['fallback'] ?? 0 ) || 2 !== (int) ( $structured_projection['corpus']['hydration']['excluded'] ?? 0 ) || 2 !== (int) ( $structured_projection['corpus']['exclusions']['evidence_projection'] ?? 0 ) || array( 'fallback' => 2 ) !== ( $structured_projection['diagnostics'][3]['excluded'] ?? array() ) || array( 'fallback:1', 'fallback:2' ) !== ( $structured_projection['diagnostics'][3]['excluded_refs'] ?? array() ) ) ) { $failures[] = 'required evidence projection did not isolate structured evidence from fallback template recurrence'; }
if ( $standalone && ( str_contains( $result['patterns'][0]['label'] ?? '', '1000' ) || str_contains( $result['patterns'][0]['label'] ?? '', 'html' ) || str_contains( $result['patterns'][0]['label'] ?? '', 'provider' ) || str_contains( $result['patterns'][0]['label'] ?? '', 'wrapper' ) ) ) { $failures[] = 'JSON envelope metadata, diagnostics, wrappers, or duplicate content variants leaked into pattern labels'; }
if ( $standalone && ( empty( $result['patterns'][0]['representative']['ref'] ) || empty( $result['patterns'][0]['representative']['url'] ) || 'Payments' !== ( $result['patterns'][0]['shared_metadata']['team'] ?? '' ) || array( 'Ada' ) !== ( $result['patterns'][0]['ownership_hints']['owner'] ?? array() ) ) ) { $failures[] = 'pattern provenance, shared metadata, or ownership hints are missing'; }
if ( $standalone && ( 'restricted' !== ( $result['patterns'][0]['representative']['access']['source_visibility'] ?? '' ) || 'user-1' !== ( $result['patterns'][0]['representative']['access']['principal']['id'] ?? '' ) ) ) { $failures[] = 'pattern citations did not preserve merged search/read access metadata'; }
if ( $standalone && ( ! isset( $result['patterns'][0]['signal_score'] ) || empty( $result['providers'] ) || 'tf-idf-cosine' !== ( $result['diagnostics'][0]['strategy'] ?? '' ) ) ) { $failures[] = 'stable output schema is missing signal/provenance diagnostics'; }
if ( $standalone && ( ! empty( $all_failed['success'] ) || 'failed' !== ( $all_failed['status'] ?? '' ) || 'corpus_collection_failed' !== ( $all_failed['error_code'] ?? '' ) || 'Corpus collection failed: all selected providers failed.' !== ( $all_failed['error'] ?? '' ) || 1 !== (int) ( $all_failed['provider_counts']['failed'] ?? 0 ) || ! in_array( 'wp intelligence sources doctor --tools', (array) ( $all_failed['diagnostics'][0]['next_commands'] ?? array() ), true ) ) ) { $failures[] = 'all failed providers did not return a typed corpus-collection failure with diagnostics'; }
if ( $standalone && ( empty( $partial['success'] ) || 'partial' !== ( $partial['status'] ?? '' ) || 1 !== (int) ( $partial['provider_counts']['successful'] ?? 0 ) || 1 !== (int) ( $partial['provider_counts']['failed'] ?? 0 ) || 1 !== (int) ( $partial['corpus']['hydrated'] ?? 0 ) ) ) { $failures[] = 'partial provider success did not preserve analysis and provider counts'; }
if ( $standalone && ( empty( $zero_results['success'] ) || 'complete' !== ( $zero_results['status'] ?? '' ) || ! empty( $zero_results['patterns'] ) || 1 !== (int) ( $zero_results['provider_counts']['successful'] ?? 0 ) || ! empty( $zero_results['provider_counts']['failed'] ) ) ) { $failures[] = 'successful zero-result search was not distinct from provider failure'; }
if ( 2 !== (int) ( $direct['corpus']['excluded']['generic_noise'] ?? 0 ) || 1 !== (int) ( $direct['corpus']['excluded']['singleton'] ?? 0 ) ) { $failures[] = 'generic or pluggable noise, or singleton diagnostics are incorrect'; }
if ( 'slack:pay-1' !== ( $direct['patterns'][0]['representative']['ref'] ?? '' ) ) { $failures[] = 'patterns were not ranked by actionable repeated evidence'; }
if ( 'restricted' !== ( $direct['patterns'][0]['representative']['access']['source_visibility'] ?? '' ) ) { $failures[] = 'direct analysis citations dropped access metadata'; }
if ( $ordered['patterns'] !== $reversed['patterns'] || 3 !== (int) ( $ordered['patterns'][0]['count'] ?? 0 ) ) { $failures[] = 'clustering changed when the same corpus was reordered'; }
$ordered_similarity = $ordered['diagnostics'][1] ?? array();
$reversed_similarity = $reversed['diagnostics'][1] ?? array();
if ( $ordered_similarity !== $reversed_similarity || 3 !== (int) ( $ordered_similarity['pair_count'] ?? 0 ) || 2 !== (int) ( $ordered_similarity['pairs_at_or_above_threshold'] ?? 0 ) || count( (array) ( $ordered_similarity['candidate_pairs'] ?? array() ) ) > 5 ) { $failures[] = 'pairwise similarity diagnostics are incomplete, unbounded, or order-dependent'; }
if ( 0 !== (int) ( $single['diagnostics'][1]['pair_count'] ?? -1 ) || 0.0 !== (float) ( $single['diagnostics'][1]['max_similarity'] ?? -1 ) || ! empty( $single['diagnostics'][1]['candidate_pairs'] ?? array() ) ) { $failures[] = 'single-document similarity diagnostics did not return explicit zero values'; }
if ( 1 !== count( $weighted['patterns'] ) || 2 !== (int) ( $weighted['patterns'][0]['count'] ?? 0 ) || ! str_contains( $weighted['patterns'][0]['label'] ?? '', 'checkout' ) || str_contains( $weighted['patterns'][0]['label'] ?? '', 'support' ) ) { $failures[] = 'corpus weighting did not separate generic support language from a repeated symptom'; }
if ( ! empty( $duplicate_only['patterns'] ) || 1 !== (int) ( $duplicate_only['corpus']['excluded']['near_duplicate'] ?? 0 ) ) { $failures[] = 'same-requester near-duplicate follow-ups satisfied independent recurrence'; }
$independent_refs = array_column( (array) ( $independent['patterns'][0]['sources'] ?? array() ), 'ref' );
if ( 1 !== count( $independent['patterns'] ) || 2 !== (int) ( $independent['patterns'][0]['count'] ?? 0 ) || 3 !== (int) ( $independent['patterns'][0]['citation_count'] ?? 0 ) || array( 'ticket:original', 'ticket:follow-up', 'ticket:independent' ) !== $independent_refs ) { $failures[] = 'independent evidence count did not retain distinct source citations'; }
if ( 'restricted' !== ( $independent['patterns'][0]['sources'][0]['access']['source_visibility'] ?? '' ) || 1 !== (int) ( $independent['diagnostics'][2]['near_duplicates_excluded'] ?? 0 ) ) { $failures[] = 'collapsed citation access or independent-evidence diagnostics were not preserved'; }
if ( 3 !== (int) ( $independent['corpus']['eligible'] ?? 0 ) || 2 !== (int) ( $independent['corpus']['independent_evidence'] ?? 0 ) ) { $failures[] = 'eligible document compatibility or independent evidence diagnostics are incorrect'; }
if ( 1 !== count( $french['patterns'] ) || 2 !== (int) ( $french['patterns'][0]['count'] ?? 0 ) || ! str_contains( $french['patterns'][0]['label'] ?? '', 'paiement' ) || 0 >= (int) ( $french['diagnostics'][2]['language_stopword_tokens_excluded'] ?? 0 ) ) { $failures[] = 'language-robust tokens did not separate French topics while retaining a recurring symptom'; }
if ( 101 !== (int) ( $bounded['corpus']['input'] ?? 0 ) || 1 !== (int) ( $bounded['corpus']['excluded']['bounded_documents'] ?? 0 ) || 4950 !== (int) ( $bounded['diagnostics'][1]['pair_count'] ?? 0 ) ) { $failures[] = 'direct pattern analysis exceeded the 100-document pairwise bound'; }
if ( "Primary source report.\nSecondary source report." !== $context_projection ) { $failures[] = 'established source-context content fields were not projected'; }
if ( $using_registration_stub ) {
	$registration = $GLOBALS['intel_registered_abilities']['intelligence/patterns'] ?? array();
	if ( 'intelligence-search' !== ( $registration['category'] ?? '' ) || empty( $registration['meta']['show_in_rest'] ) || empty( $registration['meta']['mcp']['public'] ) || array( 'query' ) !== ( $registration['input_schema']['required'] ?? array() ) || empty( $registration['input_schema']['properties']['required_evidence_projection'] ) || ! is_callable( $registration['execute_callback'] ?? null ) ) { $failures[] = 'patterns ability registration contract is incomplete'; }
} elseif ( function_exists( 'wp_get_ability' ) && wp_get_ability( 'intelligence/search' ) && ! wp_get_ability( 'intelligence/patterns' ) ) {
	$failures[] = 'patterns ability was not registered alongside the search ability in WordPress';
}

if ( ! empty( $failures ) ) { fwrite( STDERR, "Patterns ability smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" ); exit( 1 ); }
echo "Patterns ability smoke passed.\n";
