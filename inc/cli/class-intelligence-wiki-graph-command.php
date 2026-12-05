<?php
/**
 * Intelligence — WP-CLI Wiki Graph Command
 *
 * @package Intelligence\Cli
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Dry-run wiki graph extraction commands.
 */
class Intelligence_Wiki_Graph_Command {

	/**
	 * Read root-scoped semantic graph data for visual/API consumers.
	 *
	 * ## OPTIONS
	 *
	 * --root=<root>
	 * : Wiki brain root slug.
	 *
	 * [--limit=<n>]
	 * : Maximum entity nodes to include.
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - text
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki graph view --root=acme --limit=25
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function view( $args, $assoc_args ): void {
		unset( $args );

		$format = (string) ( $assoc_args['format'] ?? 'json' );
		$result = Intelligence_Wiki_Graph_Store::visual_graph(
			(string) ( $assoc_args['root'] ?? '' ),
			(int) ( $assoc_args['limit'] ?? 50 )
		);

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( (string) ( $result['message'] ?? 'Graph view failed.' ) );
			return;
		}

		WP_CLI::success( sprintf( 'Graph %s: %d nodes, %d edges.', $result['root'], (int) $result['counts']['nodes'], (int) $result['counts']['edges'] ) );
	}

	/**
	 * Summarize temporal graph metadata for a wiki root.
	 *
	 * ## OPTIONS
	 *
	 * --root=<root>
	 * : Wiki brain root slug.
	 *
	 * [--limit=<n>]
	 * : Maximum rows per relation list.
	 * ---
	 * default: 25
	 * ---
	 *
	 * [--stale-days=<n>]
	 * : Relations older than this many days are reported as stale.
	 * ---
	 * default: 30
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - text
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki graph analytics --root=acme --stale-days=14
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function analytics( $args, $assoc_args ): void {
		unset( $args );

		$format = (string) ( $assoc_args['format'] ?? 'json' );
		$result = Intelligence_Wiki_Graph_Store::temporal_analytics(
			(string) ( $assoc_args['root'] ?? '' ),
			array(
				'limit'      => (int) ( $assoc_args['limit'] ?? 25 ),
				'stale_days' => (int) ( $assoc_args['stale-days'] ?? 30 ),
			)
		);

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( (string) ( $result['message'] ?? 'Graph analytics failed.' ) );
			return;
		}

		$counts = (array) ( $result['counts'] ?? array() );
		WP_CLI::success( sprintf( 'Graph analytics %s: %d relations, %d stale, %d unverified, %d providers.', $result['root'], (int) ( $counts['relations'] ?? 0 ), (int) ( $counts['stale'] ?? 0 ), (int) ( $counts['unverified'] ?? 0 ), (int) ( $counts['providers'] ?? 0 ) ) );
	}

	/**
	 * Build a dry-run graph extraction envelope for a wiki root.
	 *
	 * ## OPTIONS
	 *
	 * --root=<root>
	 * : Wiki brain root slug.
	 *
	 * [--limit=<n>]
	 * : Maximum descendant wiki pages to include.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--dry-run]
	 * : Required. Build the prompt/input envelope without writing graph rows.
	 *
	 * [--fixture=<path>]
	 * : Optional JSON extraction payload to validate against the root graph config, or write with --write.
	 *
	 * [--ai]
	 * : Ask the configured system AI provider for a review-only candidate payload. Requires --dry-run and never writes.
	 *
	 * [--stage-pending-actions]
	 * : Stage reviewable fuzzy merge/conflict signals as Data Machine PendingActions during validation.
	 *
	 * [--write]
	 * : Write a validated fixture payload into graph storage. Requires --fixture and cannot be combined with --dry-run.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - text
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki graph extract --root=acme --limit=5 --dry-run
	 *     wp intelligence wiki graph extract --root=acme --limit=5 --dry-run --ai
	 *     wp intelligence wiki graph extract --root=acme --fixture=graph.json --dry-run --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function extract( $args, $assoc_args ): void {
		$format   = (string) ( $assoc_args['format'] ?? 'json' );
		$is_write = ! empty( $assoc_args['write'] );

		if ( $is_write && ! empty( $assoc_args['dry-run'] ) ) {
			WP_CLI::error( 'Graph extraction --write cannot be combined with --dry-run.' );
			return;
		}

		if ( $is_write && empty( $assoc_args['fixture'] ) ) {
			WP_CLI::error( 'Graph extraction --write requires --fixture=<path>.' );
			return;
		}

		if ( ! $is_write && empty( $assoc_args['dry-run'] ) ) {
			WP_CLI::error( 'Graph extraction defaults to dry-run only. Pass --dry-run to build an extraction envelope, or --write with --fixture=<path>.' );
			return;
		}

		if ( $is_write ) {
			$result = $this->write_fixture( $assoc_args );
			$this->output( $result, $format );
			return;
		}

		$input = array(
			'root'                  => (string) ( $assoc_args['root'] ?? '' ),
			'limit'                 => (int) ( $assoc_args['limit'] ?? 10 ),
			'stage_pending_actions' => ! empty( $assoc_args['stage-pending-actions'] ),
		);

		if ( ! empty( $assoc_args['fixture'] ) ) {
			$fixture = $this->read_fixture( (string) $assoc_args['fixture'] );
			if ( ! $fixture['success'] ) {
				$this->output( $fixture, $format );
				if ( 'json' !== $format ) {
					WP_CLI::error( $fixture['message'] );
				}
				return;
			}
			$input['extraction'] = $fixture['payload'];
		}

		$result = ! empty( $assoc_args['ai'] )
			? Intelligence_Wiki_Graph_Extractor::extract_candidates( $input )
			: Intelligence_Wiki_Graph_Extractor::dry_run( $input );
		$this->output( $result, $format );
	}

	/**
	 * Run graph extraction through the configured auto-write policy.
	 *
	 * ## OPTIONS
	 *
	 * --root=<root>
	 * : Wiki brain root slug.
	 *
	 * [--limit=<n>]
	 * : Maximum descendant wiki pages to include when using AI extraction.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--auto-write]
	 * : Write policy-approved facts automatically.
	 *
	 * [--stage-exceptions]
	 * : Stage policy exceptions through Data Machine PendingActions.
	 *
	 * [--dry-run]
	 * : Preview write/stage/reject decisions without writing graph rows or PendingActions.
	 *
	 * [--fixture=<path>]
	 * : Optional JSON extraction payload. If omitted, the configured AI provider extracts candidates.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - text
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki graph run --root=acme --auto-write --stage-exceptions
	 *     wp intelligence wiki graph run --root=acme --dry-run --auto-write --stage-exceptions
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function run( $args, $assoc_args ): void {
		unset( $args );

		$format = (string) ( $assoc_args['format'] ?? 'json' );
		$root   = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $assoc_args['root'] ?? '' ) );
		if ( '' === $root ) {
			$this->output( array(
				'success' => false,
				'message' => 'Known wiki root is required.',
			), $format );
			return;
		}

		$brain = Intelligence_Wiki_Brains::get( $root );
		if ( ! $brain ) {
			$this->output( array(
				'success' => false,
				'message' => 'Wiki brain not found for root: ' . $root,
				'root'    => $root,
			), $format );
			return;
		}

		if ( empty( $assoc_args['auto-write'] ) && empty( $assoc_args['dry-run'] ) ) {
			$this->output( array(
				'success' => false,
				'message' => 'Graph run requires --auto-write, or --dry-run to preview policy decisions.',
				'root'    => $root,
			), $format );
			return;
		}

		if ( ! empty( $assoc_args['fixture'] ) ) {
			$fixture = $this->read_fixture( (string) $assoc_args['fixture'] );
			if ( ! $fixture['success'] ) {
				$this->output( $fixture, $format );
				return;
			}
			$candidate = array(
				'success'   => true,
				'mode'      => 'candidate-fixture',
				'root'      => $root,
				'candidate' => (array) $fixture['payload'],
			);
		} else {
			$candidate = Intelligence_Wiki_Graph_Extractor::extract_candidates(
				array(
					'root'  => $root,
					'limit' => (int) ( $assoc_args['limit'] ?? 10 ),
				)
			);
		}

		if ( empty( $candidate['success'] ) && empty( $candidate['candidate'] ) ) {
			$this->output( $candidate, $format );
			return;
		}

		$result = Intelligence_Wiki_Graph_Write_Policy::run(
			$root,
			(array) ( $candidate['candidate'] ?? array() ),
			(array) ( $brain['graph_config'] ?? array() ),
			array(
				'auto_write'       => ! empty( $assoc_args['auto-write'] ),
				'stage_exceptions' => ! empty( $assoc_args['stage-exceptions'] ),
				'dry_run'          => ! empty( $assoc_args['dry-run'] ),
			)
		);
		$result = array_merge(
			$result,
			array(
				'extraction' => array(
					'mode'       => (string) ( $candidate['mode'] ?? 'candidate-review' ),
					'page_count' => (int) ( $candidate['page_count'] ?? 0 ),
				),
			)
		);

		$this->output( $result, $format );
	}

	/**
	 * Validate and write one operator-supplied extraction fixture.
	 *
	 * @param array $assoc_args Named CLI arguments.
	 * @return array<string,mixed>
	 */
	private function write_fixture( array $assoc_args ): array {
		$root = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $assoc_args['root'] ?? '' ) );
		if ( '' === $root ) {
			return array(
				'success' => false,
				'message' => 'Known wiki root is required.',
			);
		}

		$brain = Intelligence_Wiki_Brains::get( $root );
		if ( ! $brain ) {
			return array(
				'success' => false,
				'message' => 'Wiki brain not found for root: ' . $root,
				'root'    => $root,
			);
		}

		$fixture = $this->read_fixture( (string) $assoc_args['fixture'] );
		if ( ! $fixture['success'] ) {
			return $fixture;
		}

		$result = Intelligence_Wiki_Graph_Store::upsert_extraction( $root, (array) $fixture['payload'], (array) ( $brain['graph_config'] ?? array() ) );
		return array_merge(
			$result,
			array(
				'mode'  => 'write',
				'root'  => $root,
				'write' => array(
					'entity_count'   => count( (array) ( $result['entities'] ?? array() ) ),
					'relation_count' => count( (array) ( $result['relations'] ?? array() ) ),
				),
			)
		);
	}

	/**
	 * Read and decode a JSON extraction fixture.
	 *
	 * @param string $path Fixture path.
	 * @return array<string,mixed>
	 */
	private function read_fixture( string $path ): array {
		$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- CLI operator-supplied fixture path.
		if ( false === $contents ) {
			return array(
				'success' => false,
				'message' => 'Unable to read fixture: ' . $path,
			);
		}

		$payload = json_decode( $contents, true );
		if ( ! is_array( $payload ) ) {
			return array(
				'success' => false,
				'message' => 'Fixture must contain a JSON object.',
			);
		}

		return array(
			'success' => true,
			'payload' => $payload,
		);
	}

	/**
	 * Output a command result.
	 *
	 * @param array  $result Result envelope.
	 * @param string $format Output format.
	 */
	private function output( array $result, string $format ): void {
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( (string) ( $result['message'] ?? 'Graph extraction dry-run failed.' ) );
			return;
		}

		if ( 'write' === (string) ( $result['mode'] ?? '' ) ) {
			$write = (array) ( $result['write'] ?? array() );
			WP_CLI::success( sprintf( 'Wrote graph extraction for %s (%d entities, %d relations).', $result['root'], (int) ( $write['entity_count'] ?? 0 ), (int) ( $write['relation_count'] ?? 0 ) ) );
			return;
		}

		if ( in_array( (string) ( $result['mode'] ?? '' ), array( 'auto-write', 'dry-run' ), true ) && isset( $result['policy'] ) ) {
			$policy = (array) $result['policy'];
			WP_CLI::success( sprintf( 'Graph policy %s for %s: %d approved, %d exceptions, %d rejected.', (string) $result['mode'], (string) $result['root'], (int) ( $policy['approved_relation_count'] ?? 0 ), (int) ( $policy['exception_count'] ?? 0 ), (int) ( $policy['rejected_count'] ?? 0 ) ) );
			return;
		}

		if ( 'candidate-review' === (string) ( $result['mode'] ?? '' ) ) {
			WP_CLI::success( sprintf( 'Built graph extraction candidate for %s (%d pages).', $result['root'], (int) $result['page_count'] ) );
		} else {
			WP_CLI::success( sprintf( 'Built graph extraction dry-run for %s (%d pages).', $result['root'], (int) $result['page_count'] ) );
		}
		if ( isset( $result['validation'] ) ) {
			$validation = (array) $result['validation'];
			$label      = 'candidate-review' === (string) ( $result['mode'] ?? '' ) ? 'Candidate validation' : 'Fixture validation';
			WP_CLI::log( ! empty( $validation['success'] ) ? $label . ': passed' : $label . ': failed - ' . (string) ( $validation['message'] ?? '' ) );
		}
	}
}
