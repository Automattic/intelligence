<?php
/**
 * Wiki frontmatter provenance contributor.
 *
 * Hooks MDI's `markdown_db_frontmatter` filter to project Data Machine
 * provenance (agent slug + pipeline name) onto wiki article `.md` files.
 *
 * The provenance itself lives canonically in post meta + the DM flows
 * table — this class does no denormalization on the database side, it
 * only projects attribution *into the portable file format* so that
 * `.md` files exported to git carry their
 * own attribution and don't silently lose it.
 *
 * No-ops gracefully when:
 *   - MDI is not active (the filter never fires)
 *   - DM is not active (the required classes aren't loaded)
 *   - The post has no `_datamachine_post_flow_id` (human-authored article)
 *   - The originating flow has since been deleted
 *
 * Emits the provenance under a nested `datamachine:` namespace key in
 * frontmatter, not flat top-level keys, to avoid collisions with future
 * MDI core fields or other extension contributors.
 *
 * @package Intelligence\Wiki
 * @since   next
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intelligence wiki frontmatter provenance contributor.
 */
class Intelligence_Wiki_Frontmatter {

	/**
	 * Register the frontmatter filter.
	 */
	public static function register(): void {
		add_filter( 'markdown_db_frontmatter', array( self::class, 'contribute_provenance' ), 10, 2 );
	}

	/**
	 * Callback for the `markdown_db_frontmatter` filter.
	 *
	 * Only contributes fields for wiki posts that carry DM origin meta.
	 * All other posts pass through unchanged.
	 *
	 * @param mixed $fm   Frontmatter array assembled by MDI.
	 * @param mixed $post Post object MDI is writing.
	 * @return array Frontmatter, possibly extended with a `datamachine:` block.
	 */
	public static function contribute_provenance( $fm, $post ): array {
		if ( ! is_array( $fm ) ) {
			return array();
		}

		if ( ! is_object( $post ) ) {
			return $fm;
		}

		$post_type = $post->post_type ?? '';
		$post_id   = (int) ( $post->ID ?? 0 );

		if ( 'wiki' !== $post_type || $post_id <= 0 ) {
			return $fm;
		}

		$flow_id = (int) get_post_meta( $post_id, '_datamachine_post_flow_id', true );
		if ( $flow_id <= 0 ) {
			return $fm;
		}

		// DM classes are optional — if DM is absent, we can still stamp
		// flow_id so the provenance isn't lost entirely, but agent/pipeline
		// slugs are unrecoverable from inside this install.
		if ( ! class_exists( '\DataMachine\Core\Database\Flows\Flows' ) ) {
			$fm['datamachine'] = array( 'flow_id' => $flow_id );
			return $fm;
		}

		$flow = ( new \DataMachine\Core\Database\Flows\Flows() )->get_flow( $flow_id );
		if ( ! $flow ) {
			// Flow was deleted — stamp the ID we know and move on. Still
			// useful for git archaeology later.
			$fm['datamachine'] = array( 'flow_id' => $flow_id );
			return $fm;
		}

		$block = array( 'flow_id' => $flow_id );

		$agent_id = (int) ( $flow['agent_id'] ?? 0 );
		if ( $agent_id > 0 && class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
			$agent = ( new \DataMachine\Core\Database\Agents\Agents() )->get_agent( $agent_id );
			if ( $agent && ! empty( $agent['agent_slug'] ) ) {
				$block['agent'] = (string) $agent['agent_slug'];
			}
		}

		$pipeline_id = (int) ( $flow['pipeline_id'] ?? 0 );
		if ( $pipeline_id > 0 && class_exists( '\DataMachine\Core\Database\Pipelines\Pipelines' ) ) {
			$pipelines_db = new \DataMachine\Core\Database\Pipelines\Pipelines();
			$pipeline     = $pipelines_db->get_pipeline( $pipeline_id );
			if ( $pipeline && ! empty( $pipeline['pipeline_name'] ) ) {
				$block['pipeline'] = (string) $pipeline['pipeline_name'];
			}
		}

		$fm['datamachine'] = $block;

		return $fm;
	}
}
