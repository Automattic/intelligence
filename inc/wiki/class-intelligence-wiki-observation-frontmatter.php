<?php
/**
 * Wiki observation frontmatter contributor.
 *
 * Projects observation-atom metadata onto
 * MDI-written `.md` files via the `markdown_db_frontmatter` filter.
 *
 * Mirrors `Intelligence_Wiki_Frontmatter` (which projects DM provenance)
 * but contributes a separate top-level block so the two concerns compose
 * cleanly — provenance tells you *who wrote this*, observation tells you
 * *what was seen, when, from where*.
 *
 * Only fires for posts flagged `_intelligence_observation = 1`. All other
 * wiki posts (concepts, calendar parents, hand-authored entries) pass
 * through unchanged.
 *
 * Emits frontmatter like:
 *
 *     ---
 *     title: HPOS went GA in WooCommerce 8.2
 *     observation:
 *       type: observation
 *       observed_on: '2023-10-31'
 *       ingested_on: '2026-04-21 18:43:58'
 *       source: https://woocommerce.com/posts/hpos-ga/
 *       source_rank: canonical
 *       claim_kind: release_announcement
 *       actors:
 *         - woocommerce
 *       references:
 *         - woocommerce/features/hpos
 *         - woocommerce/releases/8-2-0
 *       visibility: public
 *       pipeline: example-pipeline
 *       key: 3f7a...
 *     ---
 *
 * Safe to register unconditionally — no-ops when MDI is not active
 * (filter never fires) or when the post is not an observation.
 *
 * @package Intelligence\Wiki
 * @since   next
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intelligence wiki observation frontmatter contributor.
 */
class Intelligence_Wiki_Observation_Frontmatter {

	/**
	 * Register filters.
	 *
	 * Two MDI integration points:
	 *
	 *   1. `markdown_db_frontmatter` — projects the observation block
	 *      into a top-level `observation:` key of the mirrored `.md`
	 *      file (reason this class exists).
	 *   2. `markdown_db_internal_meta_allowlist` — tells MDI to include
	 *      our `_intelligence_observation_*` post meta keys in the
	 *      standard `meta:` frontmatter block. Without this, MDI drops
	 *      all underscore-prefixed meta from the markdown file, the
	 *      boot loader does not replay them into SQLite on the next
	 *      request, and the observation's idempotency key + flag +
	 *      references silently disappear across requests. The keys
	 *      travel through MDI's default single-quoted scalar /
	 *      multi-row YAML serialization — no per-key rendering logic
	 *      needed in Intelligence.
	 *
	 * Both filters no-op when MDI is absent.
	 */
	public static function register(): void {
		add_filter( 'markdown_db_frontmatter', array( self::class, 'contribute_observation' ), 10, 2 );
		add_filter( 'markdown_db_internal_meta_allowlist', array( self::class, 'allowlist_observation_meta' ), 10, 2 );
	}

	/**
	 * Add the observation meta keys to MDI's internal-meta allowlist so
	 * they persist into markdown-file frontmatter and survive MDI's
	 * SQLite repopulation on boot.
	 *
	 * Only contributes keys for posts flagged as observations or
	 * calendar-parent scaffolding — preserves the default MDI behavior
	 * of dropping unrelated internal meta on non-observation posts.
	 *
	 * @param array $allowlist Meta keys MDI will include in frontmatter.
	 * @param mixed $post      The post MDI is serializing.
	 * @return array
	 */
	public static function allowlist_observation_meta( $allowlist, $post ): array {
		$post_type = is_object( $post ) ? ( $post->post_type ?? '' ) : '';
		$post_id   = is_object( $post ) ? (int) ( $post->ID ?? 0 ) : 0;

		if ( 'wiki' !== $post_type || $post_id <= 0 ) {
			return $allowlist;
		}

		$is_observation = '1' === (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG, true );
		$is_calendar    = '1' === (string) get_post_meta( $post_id, '_intelligence_observation_calendar_parent', true );

		if ( ! $is_observation && ! $is_calendar ) {
			return $allowlist;
		}

		$additions = array();

		if ( $is_observation ) {
			$additions = array(
				Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG,
				Intelligence_Wiki_Helpers::META_OBSERVATION_KEY,
				Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE,
				Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE_RANK,
				Intelligence_Wiki_Helpers::META_OBSERVATION_OBSERVED_ON,
				Intelligence_Wiki_Helpers::META_OBSERVATION_INGESTED_ON,
				Intelligence_Wiki_Helpers::META_OBSERVATION_CLAIM_KIND,
				Intelligence_Wiki_Helpers::META_OBSERVATION_ACTORS,
				Intelligence_Wiki_Helpers::META_OBSERVATION_REFERENCES,
				Intelligence_Wiki_Helpers::META_OBSERVATION_VISIBILITY,
				Intelligence_Wiki_Helpers::META_OBSERVATION_PIPELINE,
			);
		}

		if ( $is_calendar ) {
			$additions[] = '_intelligence_observation_calendar_parent';
		}

		foreach ( $additions as $key ) {
			if ( ! in_array( $key, $allowlist, true ) ) {
				$allowlist[] = $key;
			}
		}

		return $allowlist;
	}

	/**
	 * Callback for the `markdown_db_frontmatter` filter.
	 *
	 * @param array $fm   Frontmatter array assembled by MDI.
	 * @param mixed $post Post object MDI is writing.
	 * @return array Frontmatter, possibly extended with an `observation:` block.
	 */
	public static function contribute_observation( $fm, $post ): array {
		if ( ! is_object( $post ) ) {
			return $fm;
		}

		$post_type = $post->post_type ?? '';
		$post_id   = (int) ( $post->ID ?? 0 );

		if ( 'wiki' !== $post_type || $post_id <= 0 ) {
			return $fm;
		}

		// Calendar parents carry their own flag — surface it so MDI-mirrored
		// files can be distinguished from content entries at read time.
		if ( '1' === (string) get_post_meta( $post_id, '_intelligence_observation_calendar_parent', true ) ) {
			$fm['observation_calendar_parent'] = true;
			return $fm;
		}

		if ( '1' !== (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG, true ) ) {
			return $fm;
		}

		$decode = static function ( string $raw ): array {
			if ( '' === $raw ) {
				return array();
			}
			$decoded = json_decode( $raw, true );
			return is_array( $decoded ) ? $decoded : array();
		};

		$block = array(
			'type'        => 'observation',
			'observed_on' => (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_OBSERVED_ON, true ),
			'ingested_on' => (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_INGESTED_ON, true ),
			'source'      => (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE, true ),
			'source_rank' => (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE_RANK, true ),
			'claim_kind'  => (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_CLAIM_KIND, true ),
			'actors'      => $decode( (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_ACTORS, true ) ),
			'references'  => $decode( (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_REFERENCES, true ) ),
			'visibility'  => (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_VISIBILITY, true ),
			'key'         => (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_KEY, true ),
		);

		$pipeline = (string) get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_PIPELINE, true );
		if ( '' !== $pipeline ) {
			$block['pipeline'] = $pipeline;
		}

		// Drop empty optional fields so the frontmatter stays clean.
		$block = array_filter(
			$block,
			static fn( $v ): bool => ! ( '' === $v || ( is_array( $v ) && empty( $v ) ) )
		);

		$fm['observation'] = $block;

		return $fm;
	}
}
