<?php
/**
 * Smoke tests for wiki generation AI disposition contracts.
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'INTELLIGENCE_PLUGIN_DIR' ) ) {
	define( 'INTELLIGENCE_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
}

require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-generation-disposition-contract.php';

$failures = 0;
$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	++$failures;
	echo "  [FAIL] {$message}\n";
};

$outcome_names = static function ( array $assertions ): array {
	return array_map(
		static fn( array $outcome ): string => (string) ( $outcome['name'] ?? '' ),
		(array) ( $assertions['complete_when_any'] ?? array() )
	);
};

echo "Wiki generation disposition contract smoke\n";

$snapshot = array(
	'flow_config'     => array(
		'flow-step_1' => array(
			'step_type'     => 'fetch',
			'step_position' => 0,
			'handler_slugs' => array( 'mcp' ),
		),
		'flow-step_2' => array(
			'step_type'        => 'ai',
			'step_position'    => 1,
			'pipeline_step_id' => 'pipeline-step_2',
			'enabled_tools'    => array( 'wiki_upsert' ),
		),
		'flow-step_3' => array(
			'step_type'       => 'upsert',
			'step_position'   => 2,
			'handler_slugs'   => array( 'wiki_upsert' ),
			'handler_configs' => array(
				'wiki_upsert' => array( 'fixed_parent_path' => 'acme' ),
			),
		),
	),
	'pipeline_config' => array(
		'pipeline-step_2' => array(
			'step_type'              => 'ai',
			'system_prompt'          => 'Convert useful sources into wiki updates.',
			'completion_assertions'  => array(
				'complete_when_any' => array(
					array(
						'name'  => 'existing_review_path',
						'tools' => array(
							array(
								'name'                 => 'consult_agent',
								'min_successful_calls' => 1,
							),
						),
					),
				),
			),
		),
	),
);

$updated       = Intelligence_Wiki_Generation_Disposition_Contract::apply_to_snapshot( $snapshot );
$updated_ai    = $updated['flow_config']['flow-step_2'] ?? array();
$updated_pipe  = $updated['pipeline_config']['pipeline-step_2'] ?? array();
$updated_names = $outcome_names( (array) ( $updated_pipe['completion_assertions'] ?? array() ) );

$assert( false !== strpos( (string) ( $updated_pipe['system_prompt'] ?? '' ), 'WIKI GENERATION DISPOSITION CONTRACT' ), 'wiki generation prompt gets disposition contract' );
$assert( false !== strpos( (string) ( $updated_pipe['system_prompt'] ?? '' ), 'do not complete a fetched item with prose alone' ), 'contract rejects prose-only completion' );
$assert( false !== strpos( (string) ( $updated_pipe['system_prompt'] ?? '' ), 'successful lookup, a successful read' ), 'contract routes missing context to defer_item' );
$assert( false !== strpos( (string) ( $updated_pipe['system_prompt'] ?? '' ), 'substantial hydrated bodies, transcripts' ), 'contract treats substantial hydrated sources as processable' );
$assert( array( 'wiki_upsert', 'defer_item', 'reject_source' ) === ( $updated_ai['enabled_tools'] ?? array() ), 'explicit wiki_upsert allow-list gains disposition tools' );
$assert( in_array( 'existing_review_path', $updated_names, true ), 'existing completion assertion outcomes are preserved' );
$assert( in_array( 'wiki_upsert', $updated_names, true ), 'completion assertions include wiki_upsert outcome' );
$assert( in_array( 'defer_item', $updated_names, true ), 'completion assertions include defer_item outcome' );
$assert( in_array( 'reject_source', $updated_names, true ), 'completion assertions include reject_source outcome' );

$twice       = Intelligence_Wiki_Generation_Disposition_Contract::apply_to_snapshot( $updated );
$twice_pipe  = $twice['pipeline_config']['pipeline-step_2'] ?? array();
$twice_names = $outcome_names( (array) ( $twice_pipe['completion_assertions'] ?? array() ) );

$assert( 1 === substr_count( (string) ( $twice_pipe['system_prompt'] ?? '' ), 'WIKI GENERATION DISPOSITION CONTRACT' ), 'contract prompt is idempotent' );
$assert( count( $updated_names ) === count( $twice_names ), 'completion outcomes are idempotent' );

$unrelated = Intelligence_Wiki_Generation_Disposition_Contract::apply_to_snapshot(
	array(
		'flow_config'     => array(
			'flow-step_1' => array(
				'step_type'     => 'fetch',
				'step_position' => 0,
			),
			'flow-step_2' => array(
				'step_type'        => 'ai',
				'step_position'    => 1,
				'pipeline_step_id' => 'pipeline-step_2',
			),
			'flow-step_3' => array(
				'step_type'     => 'publish',
				'step_position' => 2,
			),
		),
		'pipeline_config' => array(
			'pipeline-step_2' => array(
				'system_prompt' => 'Unrelated prompt.',
			),
		),
	)
);

$assert( 'Unrelated prompt.' === ( $unrelated['pipeline_config']['pipeline-step_2']['system_prompt'] ?? '' ), 'non-wiki generation flows are not changed' );

if ( $failures > 0 ) {
	exit( 1 );
}

echo "Wiki generation disposition contract smoke passed.\n";
