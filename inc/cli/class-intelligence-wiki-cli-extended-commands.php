<?php
/**
 * Intelligence — extended WP-CLI wiki commands.
 *
 * @package Intelligence\Cli
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Secondary wiki CLI commands kept separate from the primary mutation surface.
 */
abstract class Intelligence_Wiki_Cli_Extended_Commands {

	/**
	 * Time-bucketed view over the wiki.
	 *
	 * ## OPTIONS
	 *
	 * [--since=<date>]
	 * : Range start. YYYY-MM-DD or relative like `7d`, `2w`, `3m`, `1y`.
	 *
	 * [--until=<date>]
	 * : Range end. YYYY-MM-DD. Defaults to today (UTC).
	 *
	 * [--group=<granularity>]
	 * : Bucket granularity.
	 * ---
	 * default: day
	 * options:
	 *   - day
	 *   - week
	 *   - month
	 * ---
	 *
	 * [--mode=<mode>]
	 * : Which timestamp drives bucketing.
	 * ---
	 * default: observed
	 * options:
	 *   - observed
	 *   - updated
	 *   - any
	 * ---
	 *
	 * [--parent=<slug>]
	 * : Scope chronology to a subtree.
	 *
	 * [--claim-kind=<kind>]
	 * : Include only observations with this claim_kind.
	 *
	 * [--source-rank=<rank>]
	 * : Include only observations with this source rank.
	 *
	 * [--pipeline=<slug>]
	 * : Include only observations produced by this pipeline slug.
	 *
	 * [--references=<slugs>]
	 * : Comma-separated concept slugs.
	 *
	 * [--actor=<slugs>]
	 * : Comma-separated actor slugs.
	 *
	 * [--limit=<n>]
	 * : Max events returned.
	 *
	 * [--terms=<terms>]
	 * : Filter by terms as JSON {"wiki_category":["news"]} or shorthand wiki_category:news,wiki_tag:x.
	 *   Values may be term slugs or IDs.
	 *
	 * [--status=<status>]
	 * : Post status. Defaults to "any" for CLI.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki chronology --since=7d --terms='{"wiki_category":["news"]}'
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function chronology( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';

		$input = array(
			'group'  => $assoc_args['group'] ?? 'day',
			'mode'   => $assoc_args['mode'] ?? 'observed',
			'status' => $assoc_args['status'] ?? 'any',
		);

		foreach ( array( 'since', 'until', 'parent' ) as $key ) {
			if ( isset( $assoc_args[ $key ] ) && '' !== $assoc_args[ $key ] ) {
				$input[ $key ] = (string) $assoc_args[ $key ];
			}
		}
		if ( isset( $assoc_args['pipeline'] ) && '' !== $assoc_args['pipeline'] ) {
			$input['pipeline_slug'] = (string) $assoc_args['pipeline'];
		}
		if ( isset( $assoc_args['claim-kind'] ) ) {
			$input['claim_kind'] = (string) $assoc_args['claim-kind'];
		}
		if ( isset( $assoc_args['source-rank'] ) ) {
			$input['source_rank'] = (string) $assoc_args['source-rank'];
		}
		foreach ( array( 'references', 'actor' ) as $list_key ) {
			if ( isset( $assoc_args[ $list_key ] ) && '' !== $assoc_args[ $list_key ] ) {
				$input[ $list_key ] = array_map( 'trim', explode( ',', (string) $assoc_args[ $list_key ] ) );
			}
		}
		if ( isset( $assoc_args['limit'] ) ) {
			$input['limit'] = (int) $assoc_args['limit'];
		}

		if ( isset( $assoc_args['terms'] ) ) {
			$input['terms'] = $assoc_args['terms'];
		}
		$result = Intelligence_Wiki_Chronology_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['message'] ?? 'Chronology query failed.' );
		}

		$range   = $result['range'] ?? array();
		$buckets = $result['buckets'] ?? array();
		$total   = (int) ( $result['total'] ?? 0 );

		WP_CLI::log( '' );
		WP_CLI::log( sprintf(
			'  Chronology  %s → %s  (group=%s mode=%s)',
			$range['since'] ?? '?',
			$range['until'] ?? '?',
			$range['group'] ?? '?',
			$range['mode'] ?? '?'
		) );
		WP_CLI::log( '  ' . str_repeat( '─', 60 ) );

		if ( empty( $buckets ) ) {
			WP_CLI::log( '  No events in this range.' );
			WP_CLI::log( '' );
			return;
		}

		foreach ( $buckets as $bucket ) {
			WP_CLI::log( '' );
			WP_CLI::log( sprintf( '  %s   (%d)', $bucket['label'], $bucket['count'] ) );
			foreach ( $bucket['articles'] as $ev ) {
				$marker = 'updated' === ( $ev['event_kind'] ?? '' ) ? '~' : '+';
				$tag    = '';
				if ( ! empty( $ev['is_observation'] ) ) {
					$parts = array();
					if ( ! empty( $ev['claim_kind'] ) ) {
						$parts[] = $ev['claim_kind'];
					}
					if ( ! empty( $ev['source_rank'] ) ) {
						$parts[] = $ev['source_rank'];
					}
					if ( ! empty( $ev['pipeline_slug'] ) ) {
						$parts[] = $ev['pipeline_slug'];
					}
					if ( ! empty( $parts ) ) {
						$tag = '  [' . implode( '/', $parts ) . ']';
					}
				}
				WP_CLI::log( sprintf(
					'    %s %s%s',
					$marker,
					$ev['title'] ?? '(untitled)',
					$tag
				) );
			}
		}

		WP_CLI::log( '' );
		WP_CLI::log( sprintf( '  %d event(s) across %d bucket(s)', $total, count( $buckets ) ) );
		WP_CLI::log( '' );
	}

	/**
	 * Distilled timeline events over the wiki.
	 *
	 * ## OPTIONS
	 *
	 * [--root=<root>]
	 * : Wiki brain root slug. Required when materializing.
	 *
	 * [--since=<date>]
	 * : Range start. YYYY-MM-DD or relative like `7d`, `2w`, `3m`, `1y`.
	 *
	 * [--until=<date>]
	 * : Range end. YYYY-MM-DD. Defaults to today (UTC).
	 *
	 * [--group=<granularity>]
	 * : Bucket granularity.
	 * ---
	 * default: month
	 * options:
	 *   - day
	 *   - week
	 *   - month
	 * ---
	 *
	 * [--event-type=<type>]
	 * : Include only one event type.
	 *
	 * [--min-importance=<score>]
	 * : Minimum event importance, 0-1.
	 *
	 * [--materialize]
	 * : Materialize deterministic event candidates from existing wiki pages before reading.
	 *
	 * [--reset]
	 * : Delete existing timeline events for --root before optional materialization.
	 *
	 * [--limit=<n>]
	 * : Max events returned.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function timeline( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';
		$input  = array(
			'group' => $assoc_args['group'] ?? 'month',
		);

		foreach ( array( 'root', 'since', 'until', 'limit' ) as $key ) {
			if ( isset( $assoc_args[ $key ] ) && '' !== $assoc_args[ $key ] ) {
				$input[ $key ] = 'limit' === $key ? (int) $assoc_args[ $key ] : (string) $assoc_args[ $key ];
			}
		}
		if ( isset( $assoc_args['event-type'] ) ) {
			$input['event_type'] = (string) $assoc_args['event-type'];
		}
		if ( isset( $assoc_args['min-importance'] ) ) {
			$input['min_importance'] = (float) $assoc_args['min-importance'];
		}
		if ( ! empty( $assoc_args['materialize'] ) ) {
			$input['materialize'] = true;
		}
		if ( ! empty( $assoc_args['reset'] ) ) {
			$root = isset( $input['root'] ) ? (string) $input['root'] : '';
			if ( '' === $root ) {
				WP_CLI::error( '--reset requires --root.' );
			}
			$deleted = Intelligence_Wiki_Timeline_Store::delete_root_events( $root );
			WP_CLI::log( sprintf( 'Deleted %d timeline event(s) for root %s.', $deleted, $root ) );
		}

		$result = Intelligence_Wiki_Timeline_Ability::execute( $input );
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['message'] ?? 'Timeline query failed.' );
		}

		if ( ! empty( $result['materialized'] ) ) {
			WP_CLI::log( sprintf( 'Materialized %d event(s) from %d scanned page(s).', (int) $result['materialized']['written'], (int) $result['materialized']['scanned'] ) );
		}

		$buckets = $result['buckets'] ?? array();
		if ( empty( $buckets ) ) {
			WP_CLI::log( 'No timeline events in this range.' );
			return;
		}

		foreach ( $buckets as $bucket ) {
			WP_CLI::log( '' );
			WP_CLI::log( sprintf( '  %s   (%d)', $bucket['label'], $bucket['count'] ) );
			foreach ( $bucket['events'] as $event ) {
				WP_CLI::log( sprintf(
					'    * [%s %.2f] %s',
					$event['event_type'] ?? 'event',
					(float) ( $event['importance'] ?? 0 ),
					$event['title'] ?? '(untitled)'
				) );
			}
		}
	}

	/**
	 * Move wiki category/tag assignments from core terms to the wiki taxonomies.
	 *
	 * Copies each wiki post's `category` and `post_tag` assignments to the
	 * matching `wiki_category` and `wiki_tag` terms (same name and slug,
	 * category hierarchy preserved), detaches the wiki post from the core
	 * terms, and recounts them. Safe to run more than once. The same migration
	 * also runs automatically in batches on WP-Cron.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report what would change without writing.
	 *
	 * [--batch-size=<number>]
	 * : Wiki posts per batch.
	 * ---
	 * default: 50
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki migrate-terms --dry-run
	 *     wp intelligence wiki migrate-terms
	 *
	 * @subcommand migrate-terms
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function migrate_terms( $args, $assoc_args ) {
		unset( $args );
		if ( ! class_exists( 'Intelligence_Wiki_Taxonomies' ) ) {
			WP_CLI::error( 'Wiki taxonomies are not loaded.' );
			return;
		}

		$dry_run = ! empty( $assoc_args['dry-run'] );
		$result  = Intelligence_Wiki_Taxonomies::migrate_all( $dry_run, max( 1, (int) ( $assoc_args['batch-size'] ?? Intelligence_Wiki_Taxonomies::BATCH_SIZE ) ) );

		WP_CLI::log( sprintf( '  Wiki posts:        %d', $result['posts'] ) );
		WP_CLI::log( sprintf( '  Term assignments:  %d', $result['assignments'] ) );
		WP_CLI::log( sprintf( '  New wiki terms:    %d', $result['created_terms'] ) );
		WP_CLI::log( sprintf( '  Core links:        %d', $result['detached'] ) );
		WP_CLI::log( sprintf( '  Core terms recount: %d', $result['recounted'] ) );

		if ( $dry_run ) {
			WP_CLI::success( 'Dry run: no wiki posts or terms were modified.' );
			return;
		}

		WP_CLI::success( 'Wiki term migration complete.' );
	}

	/**
	 * Preview semantic duplicate/overlap candidates under one wiki root.
	 *
	 * ## OPTIONS
	 *
	 * <root>
	 * : Root wiki path to scan.
	 *
	 * [--threshold=<score>]
	 * : Semantic score floor.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function dedupe( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';
		if ( ! class_exists( 'Intelligence_Wiki_Maintain_Task' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-maintain-task.php';
		}

		$params = array(
			'root_path' => (string) ( $args[0] ?? '' ),
		);
		if ( isset( $assoc_args['threshold'] ) ) {
			$params['semantic_threshold'] = (float) $assoc_args['threshold'];
		}

		$result = ( new Intelligence_Wiki_Maintain_Task() )->previewSemanticDedupe( $params );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['message'] ?? 'Wiki dedupe preview failed.' );
			return;
		}

		$scope      = $result['scope'] ?? array();
		$candidates = (array) ( $result['candidates'] ?? array() );
		WP_CLI::log( '' );
		WP_CLI::log( sprintf(
			'  Wiki semantic dedupe preview for %s  (%d candidate%s)',
			(string) ( $scope['root_path'] ?? $params['root_path'] ),
			count( $candidates ),
			1 === count( $candidates ) ? '' : 's'
		) );
		WP_CLI::log( '  Dry-run only: no wiki posts were modified.' );
		WP_CLI::log( '  ' . str_repeat( '─', 60 ) );

		if ( empty( $candidates ) ) {
			WP_CLI::log( '  No semantic duplicate candidates found.' );
			WP_CLI::log( '' );
			return;
		}

		foreach ( $candidates as $candidate ) {
			$articles = (array) ( $candidate['articles'] ?? array() );
			WP_CLI::log( '' );
			WP_CLI::log( sprintf(
				'  [%s] %s  score=%.3f confidence=%s',
				(string) ( $candidate['action_class'] ?? 'needs_human_review' ),
				(string) ( $candidate['cluster_id'] ?? 'semantic-candidate' ),
				(float) ( $candidate['score'] ?? 0.0 ),
				(string) ( $candidate['confidence'] ?? 'low' )
			) );
			foreach ( $articles as $article ) {
				WP_CLI::log( sprintf(
					'    - #%d %s (%s, %d words)',
					(int) ( $article['post_id'] ?? 0 ),
					(string) ( $article['title'] ?? '' ),
					(string) ( $article['path'] ?? '' ),
					(int) ( $article['word_count'] ?? 0 )
				) );
			}
		}

		WP_CLI::log( '' );
	}

	/**
	 * Import a vault into the wiki.
	 *
	 * ## OPTIONS
	 *
	 * --source=<source>
	 * : Adapter key.
	 *
	 * --from=<from>
	 * : Absolute filesystem path to the import source.
	 *
	 * [--preview]
	 * : Stage the import as a pending action without writing (default).
	 *
	 * [--apply]
	 * : Write directly, bypassing the pending-action preview.
	 *
	 * [--parent=<slug>]
	 * : Wiki parent slug/path to anchor the import under.
	 *
	 * [--status=<status>]
	 * : Default post status for created articles.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function import( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';

		// `--from` on the CLI maps to `path`; `--path` is a WP-CLI global.
		$input = array(
			'source' => (string) ( $assoc_args['source'] ?? '' ),
			'path'   => (string) ( $assoc_args['from'] ?? '' ),
			'status' => (string) ( $assoc_args['status'] ?? 'publish' ),
		);
		if ( ! empty( $assoc_args['parent'] ) ) {
			$input['parent'] = (string) $assoc_args['parent'];
		}

		$input['preview'] = empty( $assoc_args['apply'] );

		// CLI operators already hold shell access, so `--from` may name any
		// readable directory.
		$result = Intelligence_Wiki_Import_Ability::execute_trusted( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			$msg = $result['message'] ?? 'Wiki import failed.';
			WP_CLI::error( $msg );
			return;
		}

		if ( ! empty( $result['is_preview'] ) ) {
			WP_CLI::success( 'Staged wiki import as pending action.' );
			WP_CLI::log( '  Action ID: ' . ( $result['action_id'] ?? '?' ) );
			WP_CLI::log( '  Summary:   ' . ( $result['summary'] ?? $result['headline'] ?? '' ) );
			if ( ! empty( $result['warnings'] ) ) {
				WP_CLI::log( '' );
				WP_CLI::log( '  Warnings:' );
				foreach ( $result['warnings'] as $warn ) {
					WP_CLI::log( '    - ' . $warn );
				}
			}
			WP_CLI::log( '' );
			WP_CLI::log( '  Resolve with agents/resolve-pending-action or re-run with --apply.' );
			return;
		}

		WP_CLI::success( $result['message'] ?? 'Wiki import complete.' );
		$res = $result['results'] ?? array();
		if ( ! empty( $res ) ) {
			WP_CLI::log( sprintf( '  Created:     %d', (int) ( $res['created'] ?? 0 ) ) );
			WP_CLI::log( sprintf( '  Updated:     %d', (int) ( $res['updated'] ?? 0 ) ) );
			WP_CLI::log( sprintf( '  No change:   %d', (int) ( $res['no_change'] ?? 0 ) ) );
			WP_CLI::log( sprintf( '  Observations: %d', (int) ( $res['observed'] ?? 0 ) ) );
			WP_CLI::log( sprintf( '  Attachments: %d', (int) ( $res['attachments'] ?? 0 ) ) );
			if ( ! empty( $res['errors'] ) ) {
				WP_CLI::log( '' );
				WP_CLI::log( sprintf( '  Errors (%d):', count( $res['errors'] ) ) );
				foreach ( $res['errors'] as $err ) {
					WP_CLI::log( sprintf( '    - [%s] %s', $err['source_id'] ?? '', $err['message'] ?? '' ) );
				}
			}
		}
	}
}
