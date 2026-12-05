<?php
/**
 * Wiki generation disposition contract.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds an explicit completion contract to wiki generation AI steps.
 */
class Intelligence_Wiki_Generation_Disposition_Contract {

	private const PROMPT_MARKER = 'WIKI GENERATION DISPOSITION CONTRACT';

	/**
	 * Register runtime filters.
	 */
	public static function register(): void {
		add_filter( 'datamachine_engine_snapshot', array( self::class, 'filter_engine_snapshot' ), 10, 4 );
	}

	/**
	 * Add the disposition contract to Data Machine snapshots for wiki generation flows.
	 *
	 * @param array $engine_snapshot Engine snapshot about to be persisted.
	 * @param int   $job_id          Job ID.
	 * @param array $flow            Flow row.
	 * @param array $pipeline        Pipeline row.
	 * @return array Updated snapshot.
	 */
	public static function filter_engine_snapshot( array $engine_snapshot, int $job_id, array $flow, array $pipeline ): array {
		unset( $job_id, $flow, $pipeline );
		return self::apply_to_snapshot( $engine_snapshot );
	}

	/**
	 * Apply the contract to a plain engine snapshot array.
	 *
	 * Public for focused smoke tests; no WordPress or Data Machine state required.
	 *
	 * @param array $engine_snapshot Engine snapshot.
	 * @return array Updated snapshot.
	 */
	public static function apply_to_snapshot( array $engine_snapshot ): array {
		$flow_config     = is_array( $engine_snapshot['flow_config'] ?? null ) ? $engine_snapshot['flow_config'] : array();
		$pipeline_config = is_array( $engine_snapshot['pipeline_config'] ?? null ) ? $engine_snapshot['pipeline_config'] : array();

		if ( empty( $flow_config ) || empty( $pipeline_config ) ) {
			return $engine_snapshot;
		}

		$ordered_steps = self::ordered_flow_steps( $flow_config );
		foreach ( $ordered_steps as $index => $step_ref ) {
			$flow_step_id = $step_ref['id'];
			$step         = $step_ref['config'];

			if ( 'ai' !== (string) ( $step['step_type'] ?? '' ) ) {
				continue;
			}

			$previous = $ordered_steps[ $index - 1 ]['config'] ?? array();
			$next     = $ordered_steps[ $index + 1 ]['config'] ?? array();
			if ( ! self::is_wiki_generation_step( $previous, $next ) ) {
				continue;
			}

			$pipeline_step_id = (string) ( $step['pipeline_step_id'] ?? '' );
			if ( '' === $pipeline_step_id || ! isset( $pipeline_config[ $pipeline_step_id ] ) || ! is_array( $pipeline_config[ $pipeline_step_id ] ) ) {
				continue;
			}

			$pipeline_config[ $pipeline_step_id ]['system_prompt']         = self::append_prompt_contract(
				(string) ( $pipeline_config[ $pipeline_step_id ]['system_prompt'] ?? '' )
			);
			$pipeline_config[ $pipeline_step_id ]['completion_assertions'] = self::merge_completion_assertions(
				is_array( $pipeline_config[ $pipeline_step_id ]['completion_assertions'] ?? null ) ? $pipeline_config[ $pipeline_step_id ]['completion_assertions'] : array()
			);

			$flow_config[ $flow_step_id ] = self::enable_disposition_tools( $step );
		}

		$engine_snapshot['flow_config']     = $flow_config;
		$engine_snapshot['pipeline_config'] = $pipeline_config;
		return $engine_snapshot;
	}

	/**
	 * Contract text appended to wiki generation AI prompts.
	 *
	 * @return string Prompt fragment.
	 */
	public static function prompt_contract(): string {
		return self::PROMPT_MARKER . ":\n"
			. "For each fetched source item, complete the item with exactly one explicit disposition tool call.\n"
			. "Use wiki_upsert when the hydrated source contains durable, sourced wiki knowledge for this wiki root.\n"
			. "Use defer_item with a concise reason when more context, a successful lookup, a successful read, or a later retry is needed to make a confident disposition.\n"
			. "Use reject_source with a concise categorical reason after identifying a clear positive rejection basis: equivalent existing coverage, unrelated subject, transient chatter, spam or noise, or insufficient hydrated source content.\n"
			. "Treat substantial hydrated bodies, transcripts, discussions, and source excerpts as processable source material when they contain durable knowledge for the wiki root.\n"
			. 'Finish only after one of wiki_upsert, defer_item, or reject_source succeeds; do not complete a fetched item with prose alone.';
	}

	/**
	 * Completion assertions requiring one explicit disposition tool.
	 *
	 * @return array<string,mixed>
	 */
	public static function completion_assertions(): array {
		return array(
			'complete_when_any' => self::disposition_outcomes(),
		);
	}

	/**
	 * @param array $flow_config Flow config keyed by step ID.
	 * @return array<int,array{id:string,config:array}>
	 */
	private static function ordered_flow_steps( array $flow_config ): array {
		$steps = array();
		foreach ( $flow_config as $flow_step_id => $step ) {
			if ( is_array( $step ) ) {
				$steps[] = array(
					'id'     => (string) $flow_step_id,
					'config' => $step,
				);
			}
		}

		usort(
			$steps,
			static function ( array $a, array $b ): int {
				$position_a = (int) ( $a['config']['step_position'] ?? 0 );
				$position_b = (int) ( $b['config']['step_position'] ?? 0 );
				if ( $position_a === $position_b ) {
					return strcmp( $a['id'], $b['id'] );
				}
				return $position_a <=> $position_b;
			}
		);

		return $steps;
	}

	/**
	 * @param array $previous Previous flow step config.
	 * @param array $next     Next flow step config.
	 * @return bool Whether this is a fetch -> AI -> wiki_upsert generation shape.
	 */
	private static function is_wiki_generation_step( array $previous, array $next ): bool {
		if ( 'fetch' !== (string) ( $previous['step_type'] ?? '' ) ) {
			return false;
		}

		if ( 'upsert' !== (string) ( $next['step_type'] ?? '' ) ) {
			return false;
		}

		$handler_slugs = is_array( $next['handler_slugs'] ?? null ) ? $next['handler_slugs'] : array();
		if ( in_array( 'wiki_upsert', array_map( 'strval', $handler_slugs ), true ) ) {
			return true;
		}

		$handler_configs = is_array( $next['handler_configs'] ?? null ) ? $next['handler_configs'] : array();
		return isset( $handler_configs['wiki_upsert'] );
	}

	/**
	 * @param string $system_prompt Existing system prompt.
	 * @return string Prompt with contract appended once.
	 */
	private static function append_prompt_contract( string $system_prompt ): string {
		if ( false !== strpos( $system_prompt, self::PROMPT_MARKER ) ) {
			return $system_prompt;
		}

		$system_prompt = trim( $system_prompt );
		if ( '' === $system_prompt ) {
			return self::prompt_contract();
		}

		return $system_prompt . "\n\n" . self::prompt_contract();
	}

	/**
	 * @param array $flow_step_config AI flow step config.
	 * @return array Flow step config with disposition tools enabled when an allow-list is present.
	 */
	private static function enable_disposition_tools( array $flow_step_config ): array {
		if ( ! is_array( $flow_step_config['enabled_tools'] ?? null ) || empty( $flow_step_config['enabled_tools'] ) ) {
			return $flow_step_config;
		}

		$enabled = array_values( array_unique( array_map( 'strval', $flow_step_config['enabled_tools'] ) ) );
		if ( ! in_array( 'wiki_upsert', $enabled, true ) ) {
			return $flow_step_config;
		}

		foreach ( array( 'defer_item', 'reject_source' ) as $tool ) {
			if ( ! in_array( $tool, $enabled, true ) ) {
				$enabled[] = $tool;
			}
		}

		$flow_step_config['enabled_tools'] = $enabled;
		return $flow_step_config;
	}

	/**
	 * @param array $assertions Existing completion assertions.
	 * @return array Assertions with one-of-three disposition outcomes.
	 */
	private static function merge_completion_assertions( array $assertions ): array {
		$outcomes = is_array( $assertions['complete_when_any'] ?? null ) ? $assertions['complete_when_any'] : array();
		$existing = array();

		foreach ( $outcomes as $outcome ) {
			if ( ! is_array( $outcome ) ) {
				continue;
			}
			$name = (string) ( $outcome['name'] ?? '' );
			if ( '' !== $name ) {
				$existing[ $name ] = true;
			}
		}

		foreach ( self::disposition_outcomes() as $outcome ) {
			$name = (string) $outcome['name'];
			if ( empty( $existing[ $name ] ) ) {
				$outcomes[] = $outcome;
			}
		}

		$assertions['complete_when_any'] = $outcomes;
		return $assertions;
	}

	/**
	 * @return array<int,array{name:string,tools:array<int,array{name:string,min_successful_calls:int}>}>
	 */
	private static function disposition_outcomes(): array {
		return array(
			self::tool_outcome( 'wiki_upsert' ),
			self::tool_outcome( 'defer_item' ),
			self::tool_outcome( 'reject_source' ),
		);
	}

	/**
	 * @param string $tool Tool name.
	 * @return array{name:string,tools:array<int,array{name:string,min_successful_calls:int}>}
	 */
	private static function tool_outcome( string $tool ): array {
		return array(
			'name'  => $tool,
			'tools' => array(
				array(
					'name'                 => $tool,
					'min_successful_calls' => 1,
				),
			),
		);
	}
}
