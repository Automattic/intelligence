<?php
/**
 * Discover Ability
 *
 * Connects to the configured context server via Intelligence_Context_Client
 * and auto-discovers team, role, and subscriptions from all available
 * providers. Uses the two-step load-provider / execute-tool API pattern.
 * Providers and subscription types are discovered generically — no
 * provider-specific branching.
 *
 * @package Intelligence\Abilities
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\PhpMcpClient\Client\McpClient;

class Intelligence_DiscoverAbility {

	private static bool $registered = false;

	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::$registered = true;
	}

	private function register(): void {
		$register = function () {
			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				'intelligence/discover',
				array(
					'label'               => __( 'Discover Config', 'intelligence' ),
					'description'         => __( 'Connect to configured context server and auto-discover team, role, and subscriptions from all available providers.', 'intelligence' ),
					'category'            => 'intelligence-search',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'username'   => array(
								'type'        => 'string',
								'description' => 'Username to look up. Defaults to the agent owner\'s login.',
							),
							'merge'      => array(
								'type'        => 'boolean',
								'description' => 'Merge discovered subscriptions with existing ones. Default true.',
							),
							'apply'      => array(
								'type'        => 'boolean',
								'description' => 'Apply discovered config immediately. Default true.',
							),
							'agent_slug' => array(
								'type'        => 'string',
								'description' => 'Agent slug. Auto-resolved if not specified.',
							),
							'server'     => array(
								'type'        => 'string',
								'description' => 'Named context server key (e.g., "example", "wporg"). Empty discovers from all servers.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'    => array( 'type' => 'boolean' ),
							'discovered' => array( 'type' => 'object' ),
							'applied'    => array( 'type' => 'boolean' ),
							'message'    => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => fn() => current_user_can( 'manage_options' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
					),
				)
			);
		};

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register();
		} elseif ( ! did_action( 'wp_abilities_api_init' ) ) {
			add_action( 'wp_abilities_api_init', $register );
		} else {
			$register();
		}
	}

	/**
	 * Resolve the login of the user who owns an agent.
	 *
	 * @param string $agent_slug Agent slug.
	 * @return string Owner's user_login, or empty string.
	 */
	private static function owner_login( string $agent_slug ): string {
		if ( '' === $agent_slug
			|| ! Intelligence_Runtime_Capabilities::has_data_machine()
			|| ! class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
			return '';
		}

		$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
		$agent       = $agents_repo->get_by_slug( $agent_slug );
		$owner_id    = (int) ( $agent['owner_id'] ?? 0 );
		if ( ! $owner_id ) {
			return '';
		}

		$owner = get_userdata( $owner_id );
		return $owner ? (string) $owner->user_login : '';
	}

	/**
	 * Execute discovery via the configured context server.
	 *
	 * @param array $input Ability input.
	 * @return array Discovery result.
	 */
	public static function execute( array $input ): array {
		$agent_slug = $input['agent_slug'] ?? '';
		$config     = Intelligence_Config::get( $agent_slug );
		$agent_slug = $config['agent_slug'] ?? $agent_slug;
		$username   = $input['username'] ?? self::owner_login( $agent_slug );
		$merge      = $input['merge'] ?? true;
		$apply      = $input['apply'] ?? true;
		$server_key = $input['server'] ?? '';

		if ( empty( $username ) ) {
			return array(
				'success' => false,
				'error'   => 'No username provided and no agent_slug in config. Run "wp intelligence setup" first.',
			);
		}

		$discover_callback = function ( McpClient $client, array $providers, string $srv_key = '' ) use ( $username, $agent_slug, $server_key ) {
			$effective_server_key = $srv_key ? $srv_key : $server_key;
			Intelligence_Sources::cache_providers( $providers, $agent_slug );

			$label = $srv_key ? "[{$srv_key}] " : '';
			self::log( "{$label}Connected. Discovered providers: " . implode( ', ', $providers ) );

			$discovered       = array(
				'team'          => '',
				'role'          => '',
				'subscriptions' => array(),
			);
			$providers_status = array();

			// Process profile-authoritative providers first for team/role.
			// Profile-shaped providers have structured people records; other providers
			// may have "team" or "role" in unrelated text.
			$profile_priority = (array) apply_filters( 'intelligence_discovery_profile_provider_priority', array() );
			$ordered          = array_merge(
				array_intersect( $profile_priority, $providers ),
				array_diff( $providers, $profile_priority )
			);

			foreach ( $ordered as $provider ) {
				self::log( "{$label}Loading provider: {$provider}..." );
				$provider_result               = self::discover_provider( $client, $username, $provider, $agent_slug, $effective_server_key );
				$providers_status[ $provider ] = $provider_result['status'];
				self::log( "{$label}  {$provider}: {$provider_result['status']}" );

				if ( ! empty( $provider_result['team'] ) && empty( $discovered['team'] ) ) {
					$discovered['team'] = $provider_result['team'];
				}
				if ( ! empty( $provider_result['role'] ) && empty( $discovered['role'] ) ) {
					$discovered['role'] = $provider_result['role'];
				}

				foreach ( $provider_result['subscriptions'] as $sub ) {
					$discovered['subscriptions'][] = $sub;
				}
			}

			return array(
				'success'          => true,
				'discovered'       => $discovered,
				'providers'        => $providers,
				'providers_status' => $providers_status,
			);
		};

		// Connect to a specific server or all servers.
		if ( ! empty( $server_key ) ) {
			$result = Intelligence_Context_Client::connect( $discover_callback, $agent_slug, $server_key );
		} else {
			$multi = Intelligence_Context_Client::connect_all( $discover_callback, $agent_slug );

			// Merge results from all servers into a single discovered set.
			$result = array(
				'success'          => true,
				'discovered'       => array(
					'team'          => '',
					'role'          => '',
					'subscriptions' => array(),
				),
				'providers'        => array(),
				'providers_status' => array(),
			);

			foreach ( ( $multi['results'] ?? array() ) as $sk => $sr ) {
				if ( empty( $sr['success'] ) ) {
					continue;
				}

				$sd   = is_array( $sr['discovered'] ?? null ) ? $sr['discovered'] : array();
				$team = (string) ( $sd['team'] ?? '' );
				$role = (string) ( $sd['role'] ?? '' );
				if ( '' !== $team && '' === $result['discovered']['team'] ) {
					$result['discovered']['team'] = $team;
				}
				if ( '' !== $role && '' === $result['discovered']['role'] ) {
					$result['discovered']['role'] = $role;
				}
				foreach ( $sd['subscriptions'] ?? array() as $sub ) {
					$result['discovered']['subscriptions'][] = $sub;
				}

				$result['providers'] = array_merge( $result['providers'], $sr['providers'] ?? array() );
				foreach ( $sr['providers_status'] ?? array() as $p => $s ) {
					$result['providers_status'][ $p ] = $s;
				}
			}

			// If all servers failed, return the multi result with error info.
			$any_success = false;
			foreach ( $multi['servers'] ?? array() as $s ) {
				if ( ! empty( $s['success'] ) ) {
					$any_success = true;
					break;
				}
			}
			if ( ! $any_success ) {
				return array(
					'success' => false,
					'error'   => 'All context servers failed.',
					'servers' => $multi['servers'] ?? array(),
				);
			}
		}

		if ( empty( $result['success'] ) ) {
			return $result;
		}

		$discovered = $result['discovered'];

		if ( $merge && ! empty( $config['subscriptions'] ) ) {
			// Replace subscriptions from discovered providers, keep the rest.
			$discovered_providers        = $result['providers'] ?? array();
			$discovered['subscriptions'] = self::merge_subscriptions(
				$config['subscriptions'],
				$discovered['subscriptions'],
				$discovered_providers
			);
		}

		$applied = false;

		if ( $apply && ! empty( array_filter( $discovered ) ) ) {
			$update_input = array( 'agent_slug' => $agent_slug );

			if ( ! empty( $discovered['team'] ) ) {
				$update_input['team'] = $discovered['team'];
			}
			if ( ! empty( $discovered['role'] ) ) {
				$update_input['role'] = $discovered['role'];
			}
			if ( ! empty( $discovered['subscriptions'] ) ) {
				$update_input['subscriptions'] = $discovered['subscriptions'];
			}

			if ( count( $update_input ) > 1 ) {
				Intelligence_UpdateConfigAbility::execute( $update_input );
				$applied = true;
			}
		}

		/**
		 * Fires after discovery completes.
		 *
		 * @param array  $discovered Discovered config data (team, role, subscriptions).
		 * @param string $username   Username that was looked up.
		 */
		do_action( 'intelligence_discovery_complete', $discovered, $username );

		return array(
			'success'          => true,
			'discovered'       => $discovered,
			'providers'        => $result['providers'] ?? array(),
			'providers_status' => $result['providers_status'],
			'applied'          => $applied,
			'message'          => self::build_summary( $discovered, $result['providers_status'], $applied ),
		);
	}

	/**
	 * Discover config from a single provider.
	 *
	 * Loads the provider's tools, tries profile/user tools for team/role,
	 * then tries list/membership tools for subscriptions. Works generically
	 * for any provider — no provider-specific branching.
	 *
	 * @param McpClient $client   Connected MCP client.
	 * @param string    $username Username to look up.
	 * @param string    $provider Provider name.
	 * @return array{team: string, role: string, subscriptions: array, status: string}
	 */
	private static function discover_provider( McpClient $client, string $username, string $provider, string $agent_slug = '', string $server_key = '' ): array {
		$result = array(
			'team'          => '',
			'role'          => '',
			'subscriptions' => array(),
			'status'        => 'no_tools',
		);

		$tools = Intelligence_Context_Client::load_provider( $client, $provider, 45.0, 2, $agent_slug, $server_key );

		if ( isset( $tools['error'] ) ) {
			$result['status'] = 'error: ' . $tools['error'];
			return $result;
		}

		if ( empty( $tools ) ) {
			return $result;
		}

		$result['status'] = 'attempted';

		// --- Profile / user tools: extract team and role ---
		$profile_tools = Intelligence_Context_Client::find_tools( $tools, array( 'lookup', 'search', 'profile', 'user', 'people' ) );

		if ( ! empty( $profile_tools ) ) {
			self::log( "  Checking profile tools for {$provider}..." );
			foreach ( $profile_tools as $tool ) {
				$name = $tool['name'] ?? '';
				if ( empty( $name ) ) {
					continue;
				}

				$params = self::build_tool_params( $tool, $username );
				$text   = Intelligence_Context_Client::execute_tool( $client, $provider, $name, $params, 30.0, $agent_slug, $server_key );
				if ( empty( $text ) || self::looks_like_error( $text ) ) {
					continue;
				}

				$team = self::extract_field( $text, array( 'team', 'division', 'group' ) );
				$role = self::extract_field( $text, array( 'role', 'title', 'position', 'job' ) );

				if ( ! empty( $team ) && empty( $result['team'] ) ) {
					$result['team'] = $team;
				}
				if ( ! empty( $role ) && empty( $result['role'] ) ) {
					$result['role'] = $role;
				}

				if ( ! empty( $result['team'] ) && ! empty( $result['role'] ) ) {
					break;
				}
			}
		}

		// --- List / membership tools: extract subscriptions ---
		$list_tools = Intelligence_Context_Client::find_tools( $tools, array( 'channel', 'list', 'starred', 'member', 'blog', 'follow', 'subscribe', 'site', 'project', 'repo', 'team' ) );

		if ( ! empty( $list_tools ) ) {
			self::log( "  Checking membership tools for {$provider}..." );
			foreach ( $list_tools as $tool ) {
				$name = $tool['name'] ?? '';
				if ( empty( $name ) ) {
					continue;
				}

				$params = self::build_tool_params( $tool, $username );
				$text   = Intelligence_Context_Client::execute_tool( $client, $provider, $name, $params, 30.0, $agent_slug, $server_key );
				if ( empty( $text ) || self::looks_like_error( $text ) ) {
					continue;
				}

				$sub_type = self::infer_subscription_type( $name );
				$items    = self::extract_list_items( $text );

				foreach ( $items as $item ) {
					$item = ltrim( $item, '#' );
					$item = sanitize_title( $item );
					if ( ! empty( $item ) && ! self::looks_like_error( $item ) && self::is_valid_target( $item ) ) {
						$result['subscriptions'][] = array(
							'provider' => $provider,
							'type'     => $sub_type,
							'target'   => $item,
						);
					}
				}

				if ( ! empty( $result['subscriptions'] ) ) {
					break;
				}
			}
		}

		if ( ! empty( $result['team'] ) || ! empty( $result['role'] ) || ! empty( $result['subscriptions'] ) ) {
			$result['status'] = 'found';
		}

		return $result;
	}

	/**
	 * Infer subscription type from a tool name.
	 *
	 * @param string $tool_name Tool name to analyze.
	 * @return string Subscription type (channel, blog, repo, etc.) or 'item' as fallback.
	 */
	private static function infer_subscription_type( string $tool_name ): string {
		$type_hints = array(
			'channel' => 'channel',
			'blog'    => 'blog',
			'site'    => 'blog',
			'repo'    => 'repo',
			'project' => 'project',
			'issue'   => 'issue',
			'team'    => 'team',
			'board'   => 'board',
		);

		/**
		 * Filters the keyword-to-type map used for subscription type inference.
		 *
		 * @param array $type_hints Map of keyword => subscription type.
		 */
		$type_hints = apply_filters( 'intelligence_subscription_type_hints', $type_hints );

		$name_lower = strtolower( $tool_name );
		foreach ( $type_hints as $hint => $type ) {
			if ( str_contains( $name_lower, $hint ) ) {
				return $type;
			}
		}

		return 'item';
	}

	/**
	 * Extract a field value from structured or unstructured text.
	 *
	 * Handles nested JSON responses like {"results": [{"team_group": "..."}]}
	 * by recursing into arrays and objects.
	 */
	private static function extract_field( string $text, array $labels ): string {
		$decoded = json_decode( $text, true );
		if ( is_array( $decoded ) ) {
			$value = self::find_field_recursive( $decoded, $labels );
			if ( ! empty( $value ) ) {
				return $value;
			}
		}

		// Fallback: regex on raw text.
		foreach ( $labels as $label ) {
			$pattern = '/\b' . preg_quote( $label, '/' ) . '\s*[:=]\s*(.+)/i';
			if ( preg_match( $pattern, $text, $matches ) ) {
				$value = trim( $matches[1] );
				$value = rtrim( $value, ',' );
				return $value;
			}
		}

		return '';
	}

	/**
	 * Recursively search a decoded JSON structure for a field matching any label.
	 *
	 * Checks keys with partial matching (e.g., "team" matches "team_group").
	 * Recurses into nested arrays and objects.
	 */
	private static function find_field_recursive( array $data, array $labels, int $depth = 0 ): string {
		if ( $depth > 5 ) {
			return '';
		}

		// Check direct keys at this level.
		foreach ( $labels as $label ) {
			$label_lower = strtolower( $label );
			foreach ( $data as $key => $value ) {
				if ( ! is_string( $key ) ) {
					continue;
				}
				// Exact match or key contains the label (e.g., "team_group" contains "team").
				if ( strtolower( $key ) === $label_lower || str_contains( strtolower( $key ), $label_lower ) ) {
					if ( is_string( $value ) && ! empty( trim( $value ) ) ) {
						return trim( $value );
					}
				}
			}
		}

		// Recurse into nested arrays/objects.
		foreach ( $data as $value ) {
			if ( is_array( $value ) ) {
				// If it's a list of objects, check the first one.
				if ( isset( $value[0] ) && is_array( $value[0] ) ) {
					$found = self::find_field_recursive( $value[0], $labels, $depth + 1 );
					if ( ! empty( $found ) ) {
						return $found;
					}
				} elseif ( ! isset( $value[0] ) ) {
					// Associative array — recurse.
					$found = self::find_field_recursive( $value, $labels, $depth + 1 );
					if ( ! empty( $found ) ) {
						return $found;
					}
				}
			}
		}

		return '';
	}

	/**
	 * Extract list items from a JSON response or plain text.
	 *
	 * Handles nested responses like {"channels": [...], "total": 196} by
	 * finding the first array value in the decoded JSON. Extracts name/title/slug
	 * from each item in the array.
	 */
	private static function extract_list_items( string $text): array {
		$decoded = json_decode( $text, true );
		if ( is_array( $decoded ) ) {
			$list = self::find_item_list( $decoded );
			if ( ! empty( $list ) ) {
				$items = array();
				foreach ( $list as $item ) {
					if ( is_string( $item ) ) {
						$items[] = trim( $item );
					} elseif ( is_array( $item ) ) {
						$value = $item['name'] ?? $item['title'] ?? $item['slug'] ?? $item['channel'] ?? $item['full_name'] ?? $item['id'] ?? '';
						if ( ! empty( $value ) && is_string( $value ) ) {
							$items[] = trim( $value );
						}
					}
				}
				if ( ! empty( $items ) ) {
					return $items;
				}
			}
		}

		// Fallback: line-based extraction from plain text.
		$lines = preg_split( '/\r?\n/', $text );
		if ( ! is_array( $lines ) ) {
			return array();
		}
		$items = array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			$line = preg_replace( '/^[-*\d.)\]]+\s*/', '', $line );
			$line = trim( $line );
			if ( ! empty( $line ) && strlen( $line ) < 100 ) {
				$items[] = $line;
			}
		}

		return $items;
	}

	/**
	 * Find the primary list of items in a decoded JSON response.
	 *
	 * Responses wrap data in named keys: {"channels": [...]}, {"items": [...]},
	 * {"results": [...]}, etc. This finds the first array value that looks like
	 * a list of items (array of objects or strings, not metadata).
	 */
	private static function find_item_list( array $decoded ): array {
		// If the decoded data is itself a list of items, return it directly.
		if ( isset( $decoded[0] ) ) {
			return $decoded;
		}

		// Look for known list keys first.
		$list_keys = array( 'results', 'items', 'channels', 'teams', 'projects', 'repos', 'repositories', 'members', 'users', 'blogs', 'sites', 'messages' );
		foreach ( $list_keys as $key ) {
			if ( isset( $decoded[ $key ] ) && is_array( $decoded[ $key ] ) && isset( $decoded[ $key ][0] ) ) {
				return $decoded[ $key ];
			}
		}

		// Fallback: find the first array value that looks like a list.
		foreach ( $decoded as $value ) {
			if ( is_array( $value ) && isset( $value[0] ) ) {
				return $value;
			}
		}

		return array();
	}

	/**
	 * Merge discovered subscriptions with existing ones.
	 *
	 * Replaces all existing subscriptions whose provider was part of this
	 * discovery run. Keeps subscriptions from providers that weren't
	 * discovered (other servers, manually added). This ensures re-running
	 * discovery replaces stale data without nuking unrelated subscriptions.
	 *
	 * @param array    $existing             Current subscriptions.
	 * @param array    $discovered           Newly discovered subscriptions.
	 * @param string[] $discovered_providers Providers that were part of this discovery.
	 * @return array Merged subscriptions.
	 */
	private static function merge_subscriptions( array $existing, array $discovered, array $discovered_providers = array() ): array {
		$merged = array();

		// Keep existing subscriptions whose provider was NOT discovered this run.
		foreach ( $existing as $sub ) {
			$provider = $sub['provider'] ?? '';
			if ( ! in_array( $provider, $discovered_providers, true ) ) {
				$merged[] = $sub;
			}
		}

		// Add all new discovered subscriptions.
		$seen = array();
		foreach ( $merged as $sub ) {
			$seen[ $sub['provider'] . ':' . $sub['type'] . ':' . $sub['target'] ] = true;
		}
		foreach ( $discovered as $sub ) {
			$key = $sub['provider'] . ':' . $sub['type'] . ':' . $sub['target'];
			if ( ! isset( $seen[ $key ] ) ) {
				$merged[]     = $sub;
				$seen[ $key ] = true;
			}
		}

		return $merged;
	}

	/**
	 * Build parameters for a tool call based on its input schema.
	 *
	 * Reads the tool's inputSchema to find which parameters it accepts,
	 * then maps the username to the correct parameter name. Tools may
	 * expect 'username', 'user_id', 'query', 'team_name', 'slug', etc.
	 *
	 * @param array  $tool     Tool definition with inputSchema.
	 * @param string $username Username to pass.
	 * @return array Parameters keyed by the schema's expected names.
	 */
	private static function build_tool_params( array $tool, string $username ): array {
		$schema = is_array( $tool['inputSchema'] ?? null ) ? $tool['inputSchema'] : array();
		$props  = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();

		// Determine required params.
		$required = is_array( $schema['required'] ?? null ) ? $schema['required'] : array();

		// No properties at all — call with empty params (tool returns user's own data).
		if ( empty( $props ) ) {
			return array();
		}

		$params = array();

		// Map username to whichever identity parameter the tool accepts.
		$identity_params = array( 'username', 'user', 'user_id', 'login', 'slug', 'name', 'query' );
		foreach ( $identity_params as $param_name ) {
			if ( isset( $props[ $param_name ] ) ) {
				$params[ $param_name ] = $username;
				break;
			}
		}

		// For team-oriented tools, also try team-specific params.
		if ( empty( $params ) ) {
			$team_params = array( 'team_name', 'team_slug', 'team', 'team_id' );
			foreach ( $team_params as $param_name ) {
				if ( isset( $props[ $param_name ] ) ) {
					// Can't fill team params with a username — skip this tool.
					return array();
				}
			}
		}

		// No identity param found but no required params either — call with empty.
		if ( empty( $params ) && empty( $required ) ) {
			return array();
		}

		// Can't fill required params — skip this tool.
		if ( empty( $params ) ) {
			$can_fill = false;
			foreach ( $required as $req ) {
				if ( in_array( $req, $identity_params, true ) ) {
					$can_fill = true;
					break;
				}
			}
			if ( ! $can_fill ) {
				return array();
			}
			return array( 'username' => $username );
		}

		return $params;
	}

	/**
	 * Check if text looks like an error message rather than data.
	 *
	 * @param string $text Text to check.
	 * @return bool True if the text looks like an error.
	 */
	private static function looks_like_error( string $text ): bool {
		$error_patterns = array(
			'error',
			'permission',
			'denied',
			'forbidden',
			'required',
			'invalid',
			'not found',
			'unauthorized',
			'does not have',
			'is a required property',
			'cannot be empty',
			'cannot be blank',
			'must be provided',
			'must be specified',
			'missing',
			'failed',
			'unable to',
			'no results',
			'not supported',
			'not available',
			'not authenticated',
			'not authorized',
		);

		$text_lower = strtolower( $text );
		foreach ( $error_patterns as $pattern ) {
			if ( str_contains( $text_lower, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if a subscription target looks like valid data vs garbage.
	 *
	 * Filters out timestamps, UUIDs, overly long slugs, and other
	 * machine-generated strings that aren't real subscription targets.
	 *
	 * @param string $target Sanitized target string.
	 * @return bool True if the target looks valid.
	 */
	private static function is_valid_target( string $target ): bool {
		// Too short or too long. Real subscription targets (channel names,
		// repo slugs, project names) are rarely over 50 chars after slugifying.
		if ( strlen( $target ) < 2 || strlen( $target ) > 50 ) {
			return false;
		}

		// Looks like a timestamp (e.g., "2026-04-13-131355-utc").
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}/', $target ) ) {
			return false;
		}

		// Looks like a UUID.
		if ( preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-/', $target ) ) {
			return false;
		}

		// Mostly hyphens with many segments — likely a slugified error message.
		$segments = explode( '-', $target );
		if ( count( $segments ) > 8 ) {
			return false;
		}

		// Looks like concatenated JSON keys (no hyphens, camelCase/lowercase run-on).
		// Real targets have natural word separators. Patterns like "resulttotal_count0"
		// or "queryjdoetotal_results0" are key dumps.
		if ( preg_match( '/^[a-z0-9_]{20,}$/', $target ) && ! preg_match( '/-/', $target ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Emit progress output when running under WP-CLI.
	 *
	 * This keeps Studio's inactivity timer from killing long-running
	 * discover operations by producing stdout between MCP calls.
	 *
	 * @param string $message Progress message.
	 */
	private static function log( string $message ): void {
		if ( class_exists( 'WP_CLI' ) ) {
			WP_CLI::log( $message );
		}
	}

	/**
	 * Build a human-readable summary of discovery results.
	 */
	private static function build_summary( array $discovered, array $providers_status, bool $applied ): string {
		$parts = array();

		if ( ! empty( $discovered['team'] ) ) {
			$parts[] = "Team: {$discovered['team']}";
		}
		if ( ! empty( $discovered['role'] ) ) {
			$parts[] = "Role: {$discovered['role']}";
		}

		$sub_count = count( $discovered['subscriptions'] ?? array() );
		if ( $sub_count > 0 ) {
			$parts[] = "{$sub_count} subscription(s)";
		}

		$failed = array();
		foreach ( $providers_status as $provider => $status ) {
			if ( in_array( $status, array( 'no_tools', 'unavailable' ), true ) ) {
				$failed[] = $provider;
			}
		}

		$summary = ! empty( $parts ) ? 'Discovered: ' . implode( ', ', $parts ) . '.' : 'No config discovered.';

		if ( $applied ) {
			$summary .= ' Applied to config.';
		}

		if ( ! empty( $failed ) ) {
			$summary .= ' Unavailable providers: ' . implode( ', ', $failed ) . '.';
		}

		return $summary;
	}
}
