<?php
/**
 * Generic wiki-brain chat mode registration.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the core wiki-brain mode and read-only tool preset.
 */
final class Intelligence_Wiki_Brain_Mode {

	/**
	 * Data Machine mode slug used by wiki-brain chat surfaces.
	 */
	public const MODE = 'intelligence';

	/**
	 * Generic read/retrieval tools for wiki-brain conversations.
	 *
	 * Write/maintenance tools stay out of the preset; private integrations can
	 * layer additional policy through the filters this class registers.
	 */
	private const READ_ONLY_TOOLS = array(
		'wiki_tree',
		'wiki_read',
		'wiki_list',
		'wiki_search',
		'wiki_observe',
		'wiki_chronology',
		'wiki_timeline',
		'wiki_brain_list',
		'wiki_brain_retrieve',
		'wiki_brain_recent_signals',
		'wiki_graph_search_entities',
		'wiki_graph_related_entities',
	);

	/**
	 * Register mode, prompt, and tool hooks.
	 */
	public static function register(): void {
		add_action( 'datamachine_agent_modes', array( __CLASS__, 'register_mode' ) );
		add_filter( 'datamachine_agent_mode_' . self::MODE, array( __CLASS__, 'mode_prompt' ), 5, 2 );
		add_filter( 'datamachine_tools', array( __CLASS__, 'add_tool_mode' ), 100 );
	}

	/**
	 * Register the generic Data Machine mode.
	 */
	public static function register_mode(): void {
		if ( ! class_exists( '\DataMachine\Engine\AI\AgentModeRegistry' ) ) {
			return;
		}

		\DataMachine\Engine\AI\AgentModeRegistry::register(
			self::MODE,
			15,
			array(
				'label'       => __( 'Wiki Brain', 'intelligence' ),
				'description' => __( 'Read-only wiki, brain retrieval, timeline, chronology, and graph exploration.', 'intelligence' ),
			)
		);
	}

	/**
	 * Add generic wiki-brain guidance before implementation-specific prompts.
	 *
	 * @param string $content Existing mode guidance.
	 * @param array  $payload Runtime payload.
	 */
	public static function mode_prompt( string $content, array $payload = array() ): string {
		unset( $payload );

		$guidance = <<<'TXT'
You are answering in wiki-brain mode: a read-only interface for local Intelligence wiki articles, brain retrieval, chronology/timeline evidence, and knowledge graph relationships.

Use wiki and graph tools as the primary source of truth. Start with search, tree/list, brain retrieval, chronology/timeline, or graph lookup unless the user names an exact article or entity. Cite wiki article titles, paths, graph entity names, and source references when useful, and distinguish source-backed evidence from synthesis.

For broad, strategic, recent-change, trend, risk, roadmap, or relationship questions, combine multiple retrieval lanes before answering. If coverage is sparse, stale, or weak, state that clearly and suggest the smallest next lookup or corpus maintenance action.
TXT;

		return trim( $content . "\n\n" . $guidance );
	}

	/**
	 * Make generic read-only wiki-brain tools available in the wiki-brain mode.
	 *
	 * @param array<string,mixed> $tools Registered Data Machine tools.
	 * @return array<string,mixed>
	 */
	public static function add_tool_mode( array $tools ): array {
		foreach ( self::tool_names() as $tool_name ) {
			if ( empty( $tools[ $tool_name ] ) || ! is_array( $tools[ $tool_name ] ) ) {
				continue;
			}

			$modes                        = $tools[ $tool_name ]['modes'] ?? array();
			$modes                        = is_array( $modes ) ? $modes : array( $modes );
			$modes[]                      = self::MODE;
			$tools[ $tool_name ]['modes'] = array_values( array_unique( array_filter( $modes, 'is_string' ) ) );
		}

		return $tools;
	}

	/**
	 * Return the generic wiki-brain read/retrieval tool preset.
	 *
	 * @return string[]
	 */
	public static function tool_names(): array {
		$tools = apply_filters( 'intelligence_wiki_brain_mode_tools', self::READ_ONLY_TOOLS, self::MODE );

		if ( ! is_array( $tools ) ) {
			return self::READ_ONLY_TOOLS;
		}

		return array_values( array_unique( array_filter( array_map( 'sanitize_key', array_map( 'strval', $tools ) ) ) ) );
	}
}
