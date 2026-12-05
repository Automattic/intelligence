<?php
/**
 * Bundled provider read resolver declarations.
 *
 * Provider URL semantics are expressed as data declarations here so the
 * generic read resolver can stay provider-agnostic.
 *
 * @package Intelligence\Read
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers bundled read resolver declarations.
 *
 * @since 1.0.0
 */
final class Intelligence_Bundled_Read_Resolvers {

	/**
	 * Register bundled provider declarations.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'intelligence_read_resolvers', array( __CLASS__, 'register_read_resolvers' ) );
	}

	/**
	 * Add provider read resolver declarations.
	 *
	 * @param array[] $declarations Existing declarations.
	 * @return array[]
	 */
	public static function register_read_resolvers( array $declarations ): array {
		$declarations[] = self::linear_declaration();
		$declarations[] = self::github_declaration();
		$declarations[] = self::slack_declaration();
		return $declarations;
	}

	/**
	 * Linear issue URL declaration.
	 *
	 * @return array
	 */
	private static function linear_declaration(): array {
		return array(
			'provider'  => 'linear',
			'resolvers' => array(
				array(
					'pattern' => '~^https?://linear\.app/[^/]+/issue/(?<id>[A-Z0-9]+-\d+)(?:/[^?#]*)?(?:[?#].*)?$~i',
					'intent'  => Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
					'tools'   => array( 'issue' ),
					'id'      => '$id',
					'params'  => array( 'id' => '$id' ),
				),
			),
		);
	}

	/**
	 * GitHub.com issue, PR, and blob URL declarations.
	 *
	 * @return array
	 */
	private static function github_declaration(): array {
		return array(
			'provider'  => 'github',
			'resolvers' => self::github_resolvers_for_host( 'github\.com' ),
		);
	}

	/**
	 * Slack archive and message URL declarations.
	 *
	 * @return array
	 */
	private static function slack_declaration(): array {
		return array(
			'provider'  => 'slack',
			'resolvers' => array(
				array(
					'pattern'       => '~^https?://[^/]+\.slack\.com/archives/(?<channel>[^/?#]+)/p(?<sec>\d{10})(?<usec>\d+)(?:[?#].*)?$~i',
					'intent'        => Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_URL,
					'tools'         => array( 'get' ),
					'id'            => '$url',
					'params'        => array(
						'url' => '$url',
					),
					'augmentations' => array(
						array(
							'name'   => 'previous_messages',
							'tool'   => 'messages',
							'params' => array(
								'channel' => '$channel',
								'limit'   => 10,
								'latest'  => '$sec.$usec',
							),
						),
						array(
							'name'   => 'next_messages',
							'tool'   => 'messages',
							'params' => array(
								'channel' => '$channel',
								'limit'   => 10,
								'oldest'  => '$sec.$usec',
							),
						),
						array(
							'name'   => 'thread',
							'tool'   => 'thread',
							'params' => array(
								'channel'   => '$channel',
								'thread_ts' => '$sec.$usec',
							),
						),
					),
				),
				array(
					'pattern' => '~^https?://[^/]+\.slack\.com/archives/(?<channel>[^/?#]+)/?$~i',
					'intent'  => Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
					'tools'   => array( 'messages' ),
					'id'      => '$channel',
					'params'  => array(
						'channel' => '$channel',
						'limit'   => 20,
					),
				),
			),
		);
	}

	/**
	 * Shared GitHub-family resolvers for a host regex fragment.
	 *
	 * @param string $host_regex Host regex without delimiters.
	 * @return array[]
	 */
	public static function github_resolvers_for_host( string $host_regex ): array {
		return array(
			array(
				'pattern' => '~^https?://' . $host_regex . '/(?<owner>[^/]+)/(?<repo>[^/]+)/issues/(?<number>\d+)(?:[?#].*)?$~i',
				'intent'  => Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
				'tools'   => array( 'get-issue', 'issue' ),
				'id'      => '$number',
				'params'  => array(
					'owner'        => '$owner',
					'repo'         => '$repo',
					'issue_number' => '$number',
					'number'       => '$number',
					'method'       => 'get',
				),
			),
			array(
				'pattern' => '~^https?://' . $host_regex . '/(?<owner>[^/]+)/(?<repo>[^/]+)/pull/(?<number>\d+)(?:[?#].*)?$~i',
				'intent'  => Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
				'tools'   => array( 'get-pull-request', 'pull-request' ),
				'id'      => '$number',
				'params'  => array(
					'owner'       => '$owner',
					'repo'        => '$repo',
					'pull_number' => '$number',
					'pr_number'   => '$number',
					'number'      => '$number',
					'method'      => 'get',
				),
			),
			array(
				'pattern' => '~^https?://' . $host_regex . '/(?<owner>[^/]+)/(?<repo>[^/]+)/blob/(?<ref>[^/]+)/(?<path>[^?#]+)(?:[?#].*)?$~i',
				'intent'  => Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
				'tools'   => array( 'file' ),
				'id'      => '$path',
				'params'  => array(
					'owner' => '$owner',
					'repo'  => '$repo',
					'ref'   => '$ref',
					'path'  => '$path',
				),
			),
		);
	}
}
