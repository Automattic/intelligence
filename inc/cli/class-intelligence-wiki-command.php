<?php
/**
 * Intelligence — WP-CLI Wiki Command
 *
 * CLI surface for the per-verb wiki abilities introduced in 0.9.0.
 * Each subcommand delegates to exactly one Intelligence_Wiki_*_Ability class:
 * create, read, update, append, patch, replace-section, delete, list, tree,
 * search, move, upsert, chronology.
 *
 * @package Intelligence\Cli
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-cli-output.php';
require_once __DIR__ . '/class-intelligence-wiki-cli-input-resolver.php';
require_once __DIR__ . '/class-intelligence-wiki-cli-extended-commands.php';
require_once dirname( __DIR__ ) . '/wiki/class-intelligence-wiki-roots.php';

class Intelligence_Wiki_Command extends Intelligence_Wiki_Cli_Extended_Commands {

	/**
	 * Create a new wiki article.
	 *
	 * ## OPTIONS
	 *
	 * <title>
	 * : Article title.
	 *
	 * [--parent=<slug>]
	 * : Parent article slug, path, or ID. Omit for top-level.
	 *
	 * [--content=<markdown>]
	 * : Markdown content. Alternative to --file or STDIN.
	 *
	 * [--file=<path>]
	 * : Read content from a markdown file.
	 *
	 * [--status=<status>]
	 * : Post status for the new article. Defaults to the value of the
	 *   `intelligence_wiki_default_status` filter ("publish" out of the box).
	 *   Pass "private" to create a private/personal article.
	 *
	 * [--terms=<terms>]
	 * : Terms to assign as JSON {"wiki_category":["news"]} or shorthand wiki_category:news,wiki_tag:x.
	 *   Values may be term slugs or IDs.
	 *
	 * [--terms_mode=<mode>]
	 * : Term assignment mode (replace or merge). Creation assigns all supplied terms.
	 *
	 * [--create_missing_terms]
	 * : Create missing term slugs when permitted. Missing IDs are not created.
	 *
	 * [--allow-unregistered-root]
	 * : Allow creating under a top-level wiki root that is not registered in
	 *   the root metadata registry. By default, structured installs require
	 *   writes to land under a known root.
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
	 *     wp intelligence wiki create "Event" --parent=events --terms='{"wiki_category":["news"]}' --create_missing_terms
	 *     wp intelligence wiki create "Shared Wikis via Git" --parent=projects/architecture
	 *     wp intelligence wiki create "WooPayments Disputes" --parent=woocommerce --file=disputes.md
	 *     wp intelligence wiki create "Personal Note" --status=private --parent=notes --allow-unregistered-root
	 *     echo "## Overview" | wp intelligence wiki create "New Article" --allow-unregistered-root
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function create( $args, $assoc_args ) {
		$title   = $args[0];
		$content = $this->resolve_content( $assoc_args );
		$format  = $assoc_args['format'] ?? 'text';

		$input = array(
			'title'   => $title,
			'content' => $content,
		);

		if ( ! empty( $assoc_args['parent'] ) ) {
			$input['parent'] = $assoc_args['parent'];
		}

		if ( isset( $assoc_args['status'] ) ) {
			$input['status'] = $assoc_args['status'];
		}

		self::guard_registered_root_write(
			! empty( $assoc_args['parent'] ) ? (string) $assoc_args['parent'] : sanitize_title( $title ),
			$assoc_args,
			'create'
		);

		$input  = array_merge( $input, array_intersect_key( $assoc_args, array_flip( array( 'terms', 'terms_mode', 'create_missing_terms' ) ) ) );
		$result = Intelligence_Wiki_Create_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( $result['success'] ) {
			WP_CLI::success( $result['message'] );
			if ( isset( $result['article'] ) ) {
				WP_CLI::log( "  ID:   {$result['article']['id']}" );
				WP_CLI::log( "  Path: {$result['article']['path']}" );
			}
		} else {
			WP_CLI::error( self::mutation_failure_message( $result, $title ) );
		}
	}

	/**
	 * Read a wiki article.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Article slug, path (e.g. "architecture/shared-wikis"), or ID.
	 *
	 * [--status=<status>]
	 * : Post status to use when listing children. Defaults to "any" for CLI
	 *   (the caller is already an admin/owner, so private/draft articles are
	 *   visible by default). Pass a specific status like "publish" or
	 *   "private" to narrow the lookup.
	 *
	 * [--verbose]
	 * : Also print the human-friendly metadata banner (title, path, ID,
	 *   modified timestamp, parent, children) before the article body. By
	 *   default `read` emits nothing but the raw markdown so that
	 *   `read | filter | update --content=-` round-trips cleanly.
	 *
	 * [--history]
	 * : Print who made each change (the person, and the bot if one was acting)
	 *   instead of the article body. With `--format=json`, adds `history` to
	 *   the article.
	 *
	 * [--format=<format>]
	 * : Output format. Default emits raw markdown to stdout — the
	 *   scriptable shape, and a zero-transformation companion to
	 *   `wiki update --content=...`. Use `--verbose` with the default for
	 *   human-readable metadata. Use `json` when you need the structured
	 *   article envelope (children, parent_title, etc.).
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki read shared-wikis-via-git
	 *     wp intelligence wiki read architecture/shared-wikis-via-git
	 *     wp intelligence wiki read 30 > body.md
	 *     wp intelligence wiki read release-notes --verbose
	 *     wp intelligence wiki read release-notes --history
	 *     wp intelligence wiki read my-article --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function read( $args, $assoc_args ) {
		$format  = $assoc_args['format'] ?? 'text';
		$verbose = ! empty( $assoc_args['verbose'] );

		$input = array(
			'slug'   => $args[0],
			'status' => $assoc_args['status'] ?? 'any',
		);
		if ( ! empty( $assoc_args['history'] ) ) {
			$input['include_history'] = true;
		}

		$result = Intelligence_Wiki_Read_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] );
			return;
		}

		$article = $result['article'];

		if ( isset( $article['history'] ) ) {
			foreach ( $article['history'] as $entry ) {
				WP_CLI::log( "{$entry['date']}  " . Intelligence_Wiki_Attribution::describe( $entry ) );
			}
			return;
		}

		// Human banner is opt-in — default output is pure markdown so
		// pipes and redirects Just Work.
		if ( $verbose ) {
			WP_CLI::log( '' );
			WP_CLI::log( "  # {$article['title']}" );
			WP_CLI::log( "  Path: {$article['path']}  |  ID: {$article['id']}  |  Modified: {$article['modified']}" );
			if ( isset( $article['last_editor'] ) ) {
				WP_CLI::log( '  Last edited by: ' . Intelligence_Wiki_Attribution::describe( $article['last_editor'] ) );
			}

			if ( $article['parent_title'] ) {
				WP_CLI::log( "  Parent: {$article['parent_title']}" );
			}

			if ( ! empty( $article['children'] ) ) {
				WP_CLI::log( '' );
				WP_CLI::log( '  Children:' );
				foreach ( $article['children'] as $child ) {
					WP_CLI::log( "    - {$child['title']} ({$child['slug']})" );
				}
			}

			WP_CLI::log( '' );
		}

		WP_CLI::log( (string) ( $article['content'] ?? '' ) );
	}

	/**
	 * Update a wiki article.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Article slug, path, or ID.
	 *
	 * [--title=<title>]
	 * : New title.
	 *
	 * [--content=<markdown>]
	 * : New markdown content. Alternative to --file or STDIN.
	 *
	 * [--file=<path>]
	 * : Read new content from a markdown file.
	 *
	 * [--parent=<slug>]
	 * : New parent slug, path, or ID. Use "0" for top-level.
	 *
	 * [--status=<status>]
	 * : Update the post status (e.g. "publish", "private", "draft"). Use this
	 *   to promote a private article to public or vice versa without touching
	 *   content.
	 *
	 * [--terms=<terms>]
	 * : Terms to assign as JSON {"wiki_category":["news"]} or shorthand wiki_category:news,wiki_tag:x.
	 *   Values may be term slugs or IDs.
	 *
	 * [--terms_mode=<mode>]
	 * : Replace or merge terms for the supplied taxonomies.
	 * ---
	 * default: replace
	 * options:
	 *   - replace
	 *   - merge
	 * ---
	 *
	 * [--create_missing_terms]
	 * : Create missing term slugs when permitted. Missing IDs are not created.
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
	 *     wp intelligence wiki update events/event --title="Event" --terms='wiki_category:news,wiki_tag:x' --terms_mode=merge
	 *     wp intelligence wiki update jane-requirements --file=updated.md
	 *     wp intelligence wiki update 12 --title="Jane's Requirements (Updated)"
	 *     wp intelligence wiki update release-notes --status=publish
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function update( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';
		$input  = array(
			'slug' => $args[0],
		);

		if ( isset( $assoc_args['title'] ) ) {
			$input['title'] = $assoc_args['title'];
		}

		$content = $this->resolve_content( $assoc_args );
		if ( ! empty( $content ) ) {
			$input['content'] = $content;
		}

		if ( isset( $assoc_args['parent'] ) ) {
			$input['parent'] = $assoc_args['parent'];
		}

		if ( isset( $assoc_args['status'] ) ) {
			$input['status'] = $assoc_args['status'];
		}

		// Must provide at least one thing to update.
		if ( ! isset( $input['title'] ) && ! isset( $input['content'] ) && ! isset( $input['parent'] ) && ! isset( $input['status'] ) ) {
			WP_CLI::error( 'Provide at least one of --title, --content, --file, --parent, or --status to update.' );
			return;
		}

		$input  = array_merge( $input, array_intersect_key( $assoc_args, array_flip( array( 'terms', 'terms_mode', 'create_missing_terms' ) ) ) );
		$result = Intelligence_Wiki_Update_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( $result['success'] ) {
			WP_CLI::success( $result['message'] );
		} else {
			WP_CLI::error( self::mutation_failure_message( $result, $args[0] ) );
		}
	}

	/**
	 * Append markdown to the end of an existing wiki article.
	 *
	 * Additive: does not rewrite the rest of the article, so shell quoting
	 * and JSON escaping can only damage the appended chunk, not the whole
	 * body. Good for running logs, changelog entries, and running-update
	 * sections on long reference docs.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Article slug, path, or ID.
	 *
	 * [--content=<markdown>]
	 * : Markdown to append. Alternative to --file or STDIN.
	 *
	 * [--file=<path>]
	 * : Read content to append from a markdown file.
	 *
	 * [--separator=<string>]
	 * : Separator inserted between existing and appended markdown.
	 *   Defaults to one blank line. Pass "\n" for a single newline join.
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
	 *     wp intelligence wiki append daily/2026-04-24 --content="- fixed the thing"
	 *     wp intelligence wiki append running-log --file=new-entries.md
	 *     echo "- new log entry" | wp intelligence wiki append running-log
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function append( $args, $assoc_args ) {
		$format  = $assoc_args['format'] ?? 'text';
		$content = $this->resolve_content( $assoc_args );

		if ( '' === $content ) {
			WP_CLI::error( 'Provide content to append via --content, --file, or STDIN.' );
			return;
		}

		$input = array(
			'slug'    => $args[0],
			'content' => $content,
		);

		if ( array_key_exists( 'separator', $assoc_args ) ) {
			$input['separator'] = (string) $assoc_args['separator'];
		}

		$result = Intelligence_Wiki_Append_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( self::mutation_failure_message( $result, $args[0], 'Append failed.' ) );
			return;
		}

		WP_CLI::success( $result['message'] );
		if ( isset( $result['article'] ) ) {
			WP_CLI::log( "  ID:   {$result['article']['id']}" );
			WP_CLI::log( "  Path: {$result['article']['path']}" );
		}
	}

	/**
	 * Surgically find-and-replace a unique substring in a wiki article.
	 *
	 * Pure str_replace against the article's markdown — no regex, no
	 * interpolation, newlines match literally. The `find` string must
	 * appear exactly once in the body. Zero-match and multi-match both
	 * error loudly, forcing callers to pass enough surrounding context
	 * to make the match unique. This is the safest uniqueness contract
	 * we can enforce without a user-in-the-loop confirmation step.
	 *
	 * For multi-line find/replace strings, prefer --find-file / --replace-file
	 * over inline flags: shell quoting of newlines is a minefield and
	 * a wrong `find` corrupts content in non-obvious ways.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Article slug, path, or ID.
	 *
	 * [--find=<string>]
	 * : Inline substring to match. Required unless --find-file is passed.
	 *   Must appear exactly once in the article body.
	 *
	 * [--find-file=<path>]
	 * : Read the find string from a file. Preferred for multi-line finds
	 *   to avoid shell-quoting pitfalls. Alternative to --find.
	 *
	 * [--replace=<string>]
	 * : Inline replacement string. Required unless --replace-file is passed.
	 *   Pass an empty string (--replace='') to delete the matched text.
	 *   Omitting --replace entirely is an error — a forgotten flag must
	 *   never become a silent deletion.
	 *
	 * [--replace-file=<path>]
	 * : Read the replacement string from a file. Alternative to --replace.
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
	 *     # One-liner find/replace
	 *     wp intelligence wiki patch running-log --find="- old entry" --replace="- new entry"
	 *
	 *     # Multi-line patch via files (recommended for anything with newlines)
	 *     wp intelligence wiki patch projects/intelligence --find-file=before.md --replace-file=after.md
	 *
	 *     # Delete a line (explicit empty replace)
	 *     wp intelligence wiki patch running-log --find="- stale note\n" --replace=''
	 *
	 *     # Pipe-style: preview failure on ambiguity
	 *     wp intelligence wiki patch weekly-report --find="TODO" --replace="DONE" --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function patch( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';

		$find = $this->resolve_pair_value( $assoc_args, 'find', 'find-file' );
		if ( is_wp_error( $find ) ) {
			WP_CLI::error( $find->get_error_message() );
			return;
		}

		$replace = $this->resolve_pair_value( $assoc_args, 'replace', 'replace-file' );
		if ( is_wp_error( $replace ) ) {
			WP_CLI::error( $replace->get_error_message() );
			return;
		}

		$input = array(
			'slug'    => $args[0],
			'find'    => $find,
			'replace' => $replace,
		);

		$result = Intelligence_Wiki_Patch_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			$msg = self::mutation_failure_message( $result, $args[0], 'Patch failed.' );
			if ( isset( $result['occurrences'] ) ) {
				$msg .= " (occurrences: {$result['occurrences']})";
			}
			WP_CLI::error( $msg );
			return;
		}

		WP_CLI::success( $result['message'] );
		if ( isset( $result['article'] ) ) {
			WP_CLI::log( "  ID:   {$result['article']['id']}" );
			WP_CLI::log( "  Path: {$result['article']['path']}" );
		}
	}

	/**
	 * Replace the body under a unique ATX heading in a wiki article.
	 *
	 * The section spans from the matched heading line up to (but not
	 * including) the next heading of the same-or-higher level, or
	 * end-of-file — whichever comes first. The heading line itself is
	 * preserved; only the body beneath it is replaced.
	 *
	 * The `--heading` string must include `#` level markers
	 * (e.g. `## People`) — missing them is rejected so a level guess
	 * can never silently clobber the wrong section. Match is case-
	 * sensitive and full-line, with CRLF / trailing-whitespace
	 * tolerance. Heading must appear exactly once.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Article slug, path, or ID.
	 *
	 * --heading=<heading>
	 * : Full heading line including `#` markers (e.g. "## People"). Must
	 *   appear exactly once in the article body.
	 *
	 * [--content=<markdown>]
	 * : New section body (everything after the heading line). Empty
	 *   string leaves just the heading. Alternative to --file or STDIN.
	 *
	 * [--file=<path>]
	 * : Read the new section body from a markdown file.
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
	 *     # Replace the People section with a new bullet list
	 *     wp intelligence wiki replace-section projects/my-project \
	 *         --heading='## People' --content="- alice\n- bob"
	 *
	 *     # Replace via file
	 *     wp intelligence wiki replace-section weekly-status \
	 *         --heading='### Open PRs' --file=open-prs.md
	 *
	 *     # Pipe new content in
	 *     echo "All clear." | wp intelligence wiki replace-section on-call \
	 *         --heading='## Incidents'
	 *
	 *     # Strip a section to just its heading
	 *     wp intelligence wiki replace-section reference-doc \
	 *         --heading='## TODO' --content=''
	 *
	 * @subcommand replace-section
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function replace_section( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';

		if ( ! isset( $assoc_args['heading'] ) ) {
			WP_CLI::error( '--heading is required for replace-section. Pass the full heading with # markers, e.g. --heading="## People".' );
			return;
		}

		// Reuse resolve_content() for --content / --file / STDIN, but
		// empty content is valid (strip section to heading-only), so we
		// differentiate "empty string" from "never provided".
		$content_explicit = array_key_exists( 'content', $assoc_args );
		$content          = $content_explicit
			? (string) $assoc_args['content']
			: $this->resolve_content( $assoc_args );

		$input = array(
			'slug'    => $args[0],
			'heading' => (string) $assoc_args['heading'],
			'content' => $content,
		);

		$result = Intelligence_Wiki_Replace_Section_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			$msg = self::mutation_failure_message( $result, $args[0], 'Replace-section failed.' );
			if ( isset( $result['occurrences'] ) ) {
				$msg .= " (occurrences: {$result['occurrences']})";
			}
			WP_CLI::error( $msg );
			return;
		}

		WP_CLI::success( $result['message'] );
		if ( isset( $result['article'] ) ) {
			WP_CLI::log( "  ID:            {$result['article']['id']}" );
			WP_CLI::log( "  Path:          {$result['article']['path']}" );
			WP_CLI::log( "  Heading line:  {$result['section_start_line']}" );
			WP_CLI::log( "  Lines replaced: {$result['replaced_lines']}" );
		}
	}

	/**
	 * Delete (trash) a wiki article.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Article slug, path, or ID.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki delete old-article
	 *     wp intelligence wiki delete 42
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function delete( $args, $assoc_args ) {
		unset( $assoc_args );
		$result = Intelligence_Wiki_Delete_Ability::execute( array(
			'slug' => $args[0],
		) );

		if ( $result['success'] ) {
			WP_CLI::success( $result['message'] );
		} else {
			WP_CLI::error( self::mutation_failure_message( $result, $args[0] ) );
		}
	}

	/**
	 * List wiki articles with optional agent/pipeline provenance filters.
	 *
	 * Complements `tree` (hierarchical) and `search` (relevance-ranked) by
	 * returning a flat paginated window with per-article provenance showing
	 * which Data Machine agent + pipeline produced each article. Provenance
	 * is derived from the `_datamachine_post_flow_id` post meta stamped by
	 * DM's PostTracking — human-authored articles show as "-".
	 *
	 * ## OPTIONS
	 *
	 * [--agent=<slug_or_id>]
	 * : Filter to articles produced by pipelines belonging to this Data Machine
	 *   agent. Accepts agent slug or numeric agent ID.
	 *
	 * [--pipeline=<name_or_id>]
	 * : Filter to articles produced by a specific Data Machine pipeline.
	 *   Accepts pipeline name (case-insensitive exact match) or numeric pipeline ID.
	 *
	 * [--status=<status>]
	 * : Post status to include. Defaults to "any" for CLI (the caller is
	 *   already an admin/owner). Pass a specific status like "publish" or
	 *   "private" to narrow the list.
	 *
	 * [--limit=<number>]
	 * : Max results. Default: 20. Capped at 100.
	 *
	 * [--offset=<number>]
	 * : Pagination offset. Default: 0.
	 *
	 * [--orderby=<field>]
	 * : Sort field.
	 * ---
	 * default: modified
	 * options:
	 *   - modified
	 *   - title
	 *   - created
	 * ---
	 *
	 * [--terms=<terms>]
	 * : Filter by terms as JSON {"wiki_category":["news"]} or shorthand wiki_category:news,wiki_tag:x.
	 *   Values may be term slugs or IDs.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki list --terms='{"wiki_category":["news"]}'
	 *
	 *     # Most recent 20 articles across the whole wiki
	 *     wp intelligence wiki list
	 *
	 *     # Articles produced by a specific agent
	 *     wp intelligence wiki list --agent=my-domain-wiki
	 *
	 *     # Articles produced by a specific pipeline
	 *     wp intelligence wiki list --pipeline=jane-wiki
	 *
	 *     # Agent + pipeline (narrowest — intersection)
	 *     wp intelligence wiki list --agent=my-domain-wiki --pipeline=my-domain-history
	 *
	 *     # Tabular output for terminal scanning
	 *     wp intelligence wiki list --format=table --limit=50
	 *
	 *     # JSON for scripting
	 *     wp intelligence wiki list --agent=my-domain-wiki --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';
		$input  = array(
			'status' => $assoc_args['status'] ?? 'any',
		);

		foreach ( array( 'agent', 'pipeline', 'limit', 'offset', 'orderby' ) as $key ) {
			if ( isset( $assoc_args[ $key ] ) ) {
				$input[ $key ] = $assoc_args[ $key ];
			}
		}

		if ( isset( $assoc_args['terms'] ) ) {
			$input['terms'] = $assoc_args['terms'];
		}
		$result = Intelligence_Wiki_List_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['message'] ?? 'Wiki list failed.' );
			return;
		}

		$filter_desc = $result['filters']['description'] ?? '';

		if ( empty( $result['results'] ) ) {
			$suffix = '' !== $filter_desc ? " ({$filter_desc})" : '';
			WP_CLI::log( "No wiki articles{$suffix}." );
			return;
		}

		if ( 'table' === $format ) {
			$rows = array();
			foreach ( $result['results'] as $article ) {
				$prov   = $article['provenance'];
				$rows[] = array(
					'id'       => $article['id'],
					'title'    => $article['title'],
					'path'     => $article['path'],
					'agent'    => $prov['agent_slug'] ? $prov['agent_slug'] : '-',
					'pipeline' => $prov['pipeline_name'] ? $prov['pipeline_name'] : '-',
					'modified' => $article['modified'],
				);
			}
			\WP_CLI\Utils\format_items(
				'table',
				$rows,
				array( 'id', 'title', 'path', 'agent', 'pipeline', 'modified' )
			);
			return;
		}

		// Default text output.
		WP_CLI::log( '' );
		$header = '' !== $filter_desc
			? "Wiki articles ({$filter_desc}, {$result['count']})"
			: "Wiki articles ({$result['count']})";
		WP_CLI::log( "  {$header}" );
		WP_CLI::log( '  ' . str_repeat( '─', 40 ) );

		foreach ( $result['results'] as $article ) {
			$prov  = $article['provenance'];
			$badge = '';
			if ( ! empty( $prov['agent_slug'] ) && ! empty( $prov['pipeline_name'] ) ) {
				$badge = " [{$prov['agent_slug']} → {$prov['pipeline_name']}]";
			} elseif ( ! empty( $prov['agent_slug'] ) ) {
				$badge = " [{$prov['agent_slug']}]";
			} elseif ( ! empty( $prov['pipeline_name'] ) ) {
				$badge = " [{$prov['pipeline_name']}]";
			}

			WP_CLI::log( '' );
			WP_CLI::log( "  {$article['title']}{$badge}" );
			WP_CLI::log( "  Path: {$article['path']}  |  ID: {$article['id']}  |  Modified: {$article['modified']}" );
		}

		WP_CLI::log( '' );
	}

	/**
	 * Display the wiki article tree.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Post status to include in the tree. Defaults to "any" for CLI (the
	 *   caller is already an admin/owner). Pass a specific status like
	 *   "publish" or "private" to narrow the tree.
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
	 *     wp intelligence wiki tree
	 *     wp intelligence wiki tree --format=json
	 *     wp intelligence wiki tree --status=publish
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function tree( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';
		$input  = array(
			'status' => $assoc_args['status'] ?? 'any',
		);

		$result = Intelligence_Wiki_Tree_Ability::execute( $input );
		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] );
		}

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['tree'] ) ) {
			WP_CLI::log( 'Wiki is empty.' );
			return;
		}

		WP_CLI::log( '' );
		WP_CLI::log( "  Wiki ({$result['count']} articles)" );
		WP_CLI::log( '  ' . str_repeat( '─', 40 ) );
		WP_CLI::log( '' );

		// Indent the tree text.
		$lines = explode( "\n", $result['tree_text'] );
		foreach ( $lines as $line ) {
			WP_CLI::log( '  ' . $line );
		}

		WP_CLI::log( '' );
	}

	/**
	 * Search known local wiki articles without querying remote sources.
	 *
	 * ## OPTIONS
	 *
	 * <query>
	 * : Search query. This command only queries the local WordPress wiki; use
	 *   `wp intelligence search <query>` for federated source discovery.
	 *
	 * [--limit=<number>]
	 * : Max results. Default: 20.
	 *
	 * [--status=<status>]
	 * : Post status to search within. Defaults to "any" for CLI (the caller
	 *   is already an admin/owner). Pass a specific status like "publish" to
	 *   narrow the search.
	 *
	 * [--terms=<terms>]
	 * : Filter by terms as JSON {"wiki_category":["news"]} or shorthand wiki_category:news,wiki_tag:x.
	 *   Values may be term slugs or IDs.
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
	 *     wp intelligence wiki search "event" --terms='wiki_category:news,wiki_tag:x'
	 *     wp intelligence wiki search "git sync"
	 *     wp intelligence wiki search "jane" --limit=5
	 *     wp intelligence wiki search "release" --status=publish
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function search( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';
		$input  = array(
			'query'  => $args[0],
			'status' => $assoc_args['status'] ?? 'any',
		);

		if ( isset( $assoc_args['limit'] ) ) {
			$input['limit'] = (int) $assoc_args['limit'];
		}

		if ( isset( $assoc_args['terms'] ) ) {
			$input['terms'] = $assoc_args['terms'];
		}
		$result = Intelligence_Wiki_Search_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] );
			return;
		}

		if ( empty( $result['results'] ) ) {
			WP_CLI::log( "No results for \"{$result['query']}\"." );
			return;
		}

		WP_CLI::log( '' );
		WP_CLI::log( "  Search: \"{$result['query']}\" ({$result['count']} results)" );
		WP_CLI::log( '  ' . str_repeat( '─', 40 ) );

		foreach ( $result['results'] as $article ) {
			WP_CLI::log( '' );
			WP_CLI::log( "  {$article['title']}" );
			WP_CLI::log( "  Path: {$article['path']}  |  ID: {$article['id']}" );
			if ( ! empty( $article['snippet'] ) ) {
				// Compact snippet for display.
				$snippet = preg_replace( '/\s+/', ' ', $article['snippet'] );
				WP_CLI::log( "  > {$snippet}" );
			}
		}

		WP_CLI::log( '' );
	}

	/**
	 * Move a wiki article to a new parent.
	 *
	 * ## OPTIONS
	 *
	 * <slug>
	 * : Article slug, path, or ID.
	 *
	 * --parent=<slug>
	 * : New parent slug, path, or ID. Use "0" for top-level.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki move open-questions --parent=strategy
	 *     wp intelligence wiki move 15 --parent=0
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function move( $args, $assoc_args ) {
		if ( ! isset( $assoc_args['parent'] ) ) {
			WP_CLI::error( '--parent is required for move.' );
			return;
		}

		$result = Intelligence_Wiki_Move_Ability::execute( array(
			'slug'   => $args[0],
			'parent' => $assoc_args['parent'],
		) );

		if ( $result['success'] ) {
			WP_CLI::success( $result['message'] );
		} else {
			WP_CLI::error( self::mutation_failure_message( $result, $args[0] ) );
		}
	}

	/**
	 * Reparent many wiki articles in one call.
	 *
	 * Reads a JSON array of `{ slug, parent }` objects from --file or
	 * STDIN. Per-item error handling — one bad slug does not abort the
	 * batch. Multi-segment slash paths in `parent` auto-create missing
	 * intermediate nodes (same semantics as `wiki move`).
	 *
	 * ## OPTIONS
	 *
	 * [--file=<path>]
	 * : Path to a JSON file containing the moves array. Alternative to STDIN.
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
	 *     # From a file
	 *     wp intelligence wiki move-batch --file=moves.json
	 *
	 *     # From stdin
	 *     echo '[{"slug":"old-thing","parent":"woocommerce/apis"}]' | wp intelligence wiki move-batch
	 *
	 * @subcommand move-batch
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function move_batch( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';

		if ( ! empty( $assoc_args['file'] ) ) {
			$path = (string) $assoc_args['file'];
			if ( ! is_readable( $path ) ) {
				WP_CLI::error( "Cannot read file: {$path}" );
				return;
			}
			$raw = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP-CLI local input file.
		} else {
			$raw = '';
			$fh  = fopen( 'php://stdin', 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- WP-CLI stdin stream.
			if ( $fh ) {
				while ( ! feof( $fh ) ) {
					$chunk = fread( $fh, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- WP-CLI stdin stream.
					if ( false === $chunk ) {
						break;
					}
					$raw .= $chunk;
				}
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- WP-CLI stdin stream.
			}
		}

		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			WP_CLI::error( 'No input — pass --file=<path> or pipe a JSON moves array to STDIN.' );
			return;
		}

		$decoded = json_decode( $raw, true );
		if ( ! is_array( $decoded ) ) {
			WP_CLI::error( 'Input must be a JSON array of { slug, parent } objects.' );
			return;
		}

		$result = Intelligence_Wiki_Move_Batch_Ability::execute( array( 'moves' => $decoded ) );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			$message = self::mutation_failure_message( $result, 'each affected article' );
			WP_CLI::error( $message );
			return;
		}

		WP_CLI::success( $result['message'] );

		foreach ( $result['results'] ?? array() as $item ) {
			$slug   = (string) ( $item['slug'] ?? '' );
			$action = (string) ( $item['action'] ?? '' );
			if ( 'error' === $action ) {
				WP_CLI::log( "  [error]     {$slug} — " . (string) ( $item['reason'] ?? '' ) );
			} elseif ( 'no_change' === $action ) {
				WP_CLI::log( "  [no_change] {$slug}" );
			} else {
				WP_CLI::log( "  [moved]     {$slug}" );
			}
		}
	}

	/**
	 * Find-or-create-or-update a wiki article.
	 *
	 * Resolves identity from --slug (explicit) or from the title + --parent scope.
	 * Creates if missing, updates if content differs, reports no_change if identical.
	 * Designed for pipeline and automation use where callers don't want to write
	 * a search-then-update dance themselves.
	 *
	 * ## OPTIONS
	 *
	 * <title>
	 * : Article title.
	 *
	 * [--slug=<slug>]
	 * : Explicit slug, path, or ID to match against. If omitted, identity is
	 *   derived from the title within the --parent scope.
	 *
	 * [--parent=<slug>]
	 * : Parent article slug, path, or ID. Omit for top-level.
	 *
	 * [--content=<markdown>]
	 * : Markdown content. Alternative to --file or STDIN.
	 *
	 * [--file=<path>]
	 * : Read content from a markdown file.
	 *
	 * [--status=<status>]
	 * : Post status to apply when creating or updating. Defaults to the value
	 *   of the `intelligence_wiki_default_status` filter on create, and leaves
	 *   the existing status alone on update unless explicitly passed.
	 *
	 * [--terms=<terms>]
	 * : Terms to assign as JSON {"wiki_category":["news"]} or shorthand wiki_category:news,wiki_tag:x.
	 *   Values may be term slugs or IDs.
	 *
	 * [--terms_mode=<mode>]
	 * : Replace or merge terms for the supplied taxonomies when updating.
	 * ---
	 * default: merge
	 * options:
	 *   - replace
	 *   - merge
	 * ---
	 *
	 * [--create_missing_terms]
	 * : Create missing term slugs when permitted. Missing IDs are not created.
	 *
	 * [--allow-unregistered-root]
	 * : Allow upserting under a top-level wiki root that is not registered in
	 *   the root metadata registry. By default, structured installs require
	 *   writes to land under a known root.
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
	 *     wp intelligence wiki upsert "Event" --parent=events --content="Details" --terms='wiki_category:news,wiki_tag:x' --terms_mode=merge --create_missing_terms
	 *
	 *     # First run creates, second run with same content is no_change,
	 *     # third run with different content updates.
	 *     wp intelligence wiki upsert "Jane's Priorities" --parent=people/jane-doe --file=priorities.md
	 *
	 *     # Pipeline-style upsert keyed by explicit slug.
	 *     echo "..." | wp intelligence wiki upsert "Briefing 2026-04-17" --slug=briefings/2026-04-17
	 *
	 *     # Upsert a private daily note.
	 *     wp intelligence wiki upsert "Daily 2026-04-19" --slug=daily/2026-04-19 --status=private --file=today.md --allow-unregistered-root
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function upsert( $args, $assoc_args ) {
		$title   = $args[0];
		$content = $this->resolve_content( $assoc_args );
		$format  = $assoc_args['format'] ?? 'text';

		$input = array(
			'title'   => $title,
			'content' => $content,
		);

		if ( ! empty( $assoc_args['slug'] ) ) {
			$input['slug'] = $assoc_args['slug'];
		}

		if ( ! empty( $assoc_args['parent'] ) ) {
			$input['parent'] = $assoc_args['parent'];
		}

		if ( isset( $assoc_args['status'] ) ) {
			$input['status'] = $assoc_args['status'];
		}

		self::guard_registered_root_write(
			self::upsert_target_path_for_guard( $title, $assoc_args ),
			$assoc_args,
			'upsert'
		);

		$input  = array_merge( $input, array_intersect_key( $assoc_args, array_flip( array( 'terms', 'terms_mode', 'create_missing_terms' ) ) ) );
		$result = Intelligence_Wiki_Upsert_Ability::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( self::mutation_failure_message( $result, $input['slug'] ?? $title, 'Upsert failed.' ) );
			return;
		}

		$action = $result['action'] ?? 'unknown';
		$label  = match ( $action ) {
			'created'   => 'Created',
			'updated'   => 'Updated',
			'no_change' => 'No change',
			default     => ucfirst( $action ),
		};

		$msg = $result['message'] ?? "{$label}: {$title}";
		WP_CLI::success( "[{$action}] {$msg}" );

		if ( isset( $result['article'] ) ) {
			WP_CLI::log( "  ID:   {$result['article']['id']}" );
			WP_CLI::log( "  Path: {$result['article']['path']}" );
		}
	}

	/**
	 * Add a media library file to the wiki as one article.
	 *
	 * Stores the file's full text, a heading for each PDF page and a link to
	 * the file. An unchanged file returns its existing article; a changed file
	 * updates it. Nothing is written when the full text cannot be extracted.
	 *
	 * ## OPTIONS
	 *
	 * <attachment-id>
	 * : Media library attachment ID of a PDF, plain text or markdown file.
	 *
	 * [--title=<title>]
	 * : Article title. Defaults to the attachment title.
	 *
	 * [--parent=<slug>]
	 * : Parent article slug, path, or ID. Omit for top-level.
	 *
	 * [--status=<status>]
	 * : Post status to apply when creating or updating. Defaults to the value
	 *   of the `intelligence_wiki_default_status` filter on create, and leaves
	 *   the existing status alone on update unless explicitly passed.
	 *
	 * [--terms=<terms>]
	 * : Terms to assign as JSON {"wiki_category":["news"]} or shorthand wiki_category:news,wiki_tag:x.
	 *   Values may be term slugs or IDs.
	 *
	 * [--terms_mode=<mode>]
	 * : Replace or merge terms for the supplied taxonomies when updating.
	 * ---
	 * default: merge
	 * options:
	 *   - replace
	 *   - merge
	 * ---
	 *
	 * [--create_missing_terms]
	 * : Create missing term slugs when permitted. Missing IDs are not created.
	 *
	 * [--allow-unregistered-root]
	 * : Allow a new article under a top-level wiki root that is not registered
	 *   in the root metadata registry.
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
	 *     wp intelligence wiki add-document 123 --parent=handbook
	 *     wp intelligence wiki add-document 123 --terms='wiki_category:policies'
	 *
	 * @subcommand add-document
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function add_document( $args, $assoc_args ) {
		$attachment_id = (int) $args[0];
		$input         = array_merge(
			array( 'attachment_id' => $attachment_id ),
			array_intersect_key( $assoc_args, array_flip( array( 'title', 'parent', 'status', 'terms', 'terms_mode', 'create_missing_terms' ) ) )
		);

		// An existing article keeps its place unless --parent moves it.
		if ( ! empty( $input['parent'] ) || ! Intelligence_Wiki_Add_Document_Ability::find_article( $attachment_id ) instanceof WP_Post ) {
			$title = (string) ( $input['title'] ?? get_post_field( 'post_title', $attachment_id ) );
			self::guard_registered_root_write( self::upsert_target_path_for_guard( $title, $assoc_args ), $assoc_args, 'add-document' );
		}

		$result = Intelligence_Wiki_Add_Document_Ability::execute( $input );

		if ( 'json' === ( $assoc_args['format'] ?? 'text' ) ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			if ( empty( $result['success'] ) ) {
				WP_CLI::halt( 1 );
			}
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( self::mutation_failure_message( $result, (string) ( $result['post_id'] ?? '' ), 'Adding the document failed.' ) );
			return;
		}

		WP_CLI::success( "[{$result['action']}] {$result['message']}" );
		WP_CLI::log( "  ID:   {$result['article']['id']}" );
		WP_CLI::log( "  Path: {$result['article']['path']}" );
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Resolve content from --content, --file, or STDIN.
	 *
	 * @param array $assoc_args Named arguments.
	 * @return string Content string.
	 */
	private function resolve_content( array $assoc_args ): string {
		// Explicit content flag.
		if ( ! empty( $assoc_args['content'] ) ) {
			return $assoc_args['content'];
		}

		// Read from file.
		if ( ! empty( $assoc_args['file'] ) ) {
			$path = self::resolve_cli_file_path( (string) $assoc_args['file'] );
			if ( ! file_exists( $path ) ) {
				WP_CLI::error( Intelligence_Wiki_Cli_Input_Resolver::file_not_found_message( (string) $assoc_args['file'], $path ) );
				return '';
			}
			return (string) file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP-CLI local input file.
		}

		// Try STDIN (non-blocking check).
		$stdin = Intelligence_Wiki_Cli_Input_Resolver::read_stdin();
		if ( ! empty( $stdin ) ) {
			return $stdin;
		}

		return '';
	}

	/**
	 * Resolve the path-like target a manual upsert intends to write under.
	 *
	 * @param string $title      Article title.
	 * @param array  $assoc_args CLI flags.
	 */
	private static function upsert_target_path_for_guard( string $title, array $assoc_args ): string {
		if ( ! empty( $assoc_args['parent'] ) ) {
			return (string) $assoc_args['parent'];
		}

		if ( ! empty( $assoc_args['slug'] ) ) {
			return (string) $assoc_args['slug'];
		}

		return sanitize_title( $title );
	}

	/**
	 * Prevent accidental manual writes into unregistered top-level wiki roots.
	 *
	 * Ability/API callers keep their existing contracts; this is a CLI operator
	 * preflight for structured wiki installs that have registered roots. Its
	 * purpose is to catch typos and prevent accidentally inventing a new
	 * top-level area — a root that already holds at least one wiki article is
	 * neither, so it is treated as registered even when the bundle-declared
	 * root registry does not know about it.
	 *
	 * @param string $target_path Path, parent ref, slug, or ID being written to.
	 * @param array  $assoc_args  CLI flags.
	 * @param string $verb        CLI verb name.
	 */
	private static function guard_registered_root_write( string $target_path, array $assoc_args, string $verb ): void {
		if ( ! empty( $assoc_args['allow-unregistered-root'] ) ) {
			return;
		}

		$target_path = trim( $target_path );
		if ( '' === $target_path || ( is_numeric( $target_path ) && '0' !== $target_path ) ) {
			return;
		}

		$roots = Intelligence_Wiki_Roots::all();
		if ( empty( $roots ) ) {
			return;
		}

		$root_slug = '0' === $target_path ? '' : self::root_slug_from_path( $target_path );
		if ( '' !== $root_slug && ( isset( $roots[ $root_slug ] ) || self::root_slug_has_existing_article( $root_slug ) ) ) {
			return;
		}

		$known = implode( ', ', array_keys( $roots ) );
		WP_CLI::error( sprintf(
			'Wiki %s would write under an unregistered top-level root `%s`. Choose an existing root with --parent=<root/path> or a path-like --slug=<root/path>, or pass --allow-unregistered-root to create a new top-level area intentionally. Registered roots: %s',
			$verb,
			'' !== $root_slug ? $root_slug : '(top-level)',
			$known
		) );
	}

	/**
	 * Determine whether a top-level wiki root slug already holds at least one
	 * wiki article, regardless of post status.
	 *
	 * A single indexed existence check (`post_parent = 0 AND post_name = ...`)
	 * per guard call — never per known root or per existing article, so this
	 * stays O(1) relative to install size and adds no N+1 query per write.
	 *
	 * @param string $root_slug Top-level root slug.
	 */
	private static function root_slug_has_existing_article( string $root_slug ): bool {
		if ( '' === $root_slug ) {
			return false;
		}

		global $wpdb;
		if ( ! $wpdb instanceof wpdb ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Single indexed existence check for a CLI preflight; WP_Query would hydrate a full post object for a boolean.
		$found = $wpdb->get_var(
			$wpdb->prepare( "SELECT 1 FROM {$wpdb->posts} WHERE post_type = 'wiki' AND post_parent = 0 AND post_name = %s AND post_status <> 'auto-draft' LIMIT 1", $root_slug ) // @phpstan-ignore argument.type
		);

		return null !== $found;
	}

	/**
	 * Extract a normalized first path segment from a wiki path/ref.
	 *
	 * @param string $path Candidate path.
	 */
	private static function root_slug_from_path( string $path ): string {
		$path = trim( $path, "/ \t\n\r\0\x0B" );
		if ( '' === $path ) {
			return '';
		}

		$parts = explode( '/', $path );
		return sanitize_title( (string) $parts[0] );
	}

	/**
	 * Resolve a paired inline/file flag for `wiki patch`.
	 *
	 * For each of find/replace, the CLI accepts either an inline flag
	 * (--find, --replace) or a file flag (--find-file, --replace-file).
	 * Exactly one must be provided — passing both is ambiguous, passing
	 * neither is an error.
	 *
	 * Empty string is allowed from the inline flag (--replace='' is the
	 * explicit-deletion idiom). An omitted inline flag with no file
	 * alternative errors so a forgotten flag cannot silently become a
	 * no-op or a deletion.
	 *
	 * @param array  $assoc_args Named arguments.
	 * @param string $inline_key Name of the inline flag.
	 * @param string $file_key   Name of the file flag.
	 * @return string|\WP_Error Resolved value on success, WP_Error on misuse.
	 */
	private function resolve_pair_value( array $assoc_args, string $inline_key, string $file_key ) {
		$has_inline = array_key_exists( $inline_key, $assoc_args );
		$has_file   = ! empty( $assoc_args[ $file_key ] );

		if ( $has_inline && $has_file ) {
			return new \WP_Error(
				'ambiguous_flags',
				"Pass either --{$inline_key} or --{$file_key}, not both."
			);
		}

		if ( $has_inline ) {
			return (string) $assoc_args[ $inline_key ];
		}

		if ( $has_file ) {
			$path = self::resolve_cli_file_path( (string) $assoc_args[ $file_key ] );
			if ( ! file_exists( $path ) ) {
				return new \WP_Error( 'file_not_found', Intelligence_Wiki_Cli_Input_Resolver::file_not_found_message( (string) $assoc_args[ $file_key ], $path ) );
			}
			$contents = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- WP-CLI local input file.
			if ( false === $contents ) {
				return new \WP_Error( 'file_unreadable', "Could not read file: {$path}" );
			}
			return (string) $contents;
		}

		return new \WP_Error(
			'missing_flag',
			"Provide either --{$inline_key}=... or --{$file_key}=<path>."
		);
	}

	/**
	 * Add safe recovery direction for an ambiguous durable write result.
	 *
	 * @param array  $result Mutation result.
	 * @param string $slug   Article reference supplied to the command.
	 * @param string $fallback Default failure message.
	 */
	private static function mutation_failure_message( array $result, string $slug, string $fallback = 'Wiki mutation failed.' ): string {
		$message = (string) ( $result['message'] ?? $fallback );
		if ( 'unknown' !== ( $result['outcome'] ?? '' ) || ! empty( $result['retry_safe'] ) ) {
			return $message;
		}

		return $message . sprintf( ' The write outcome is unknown; run `wp intelligence wiki read %s --format=json` and verify the intended change before retrying.', escapeshellarg( $slug ) );
	}

	/**
	 * Apply the wiki content allowlist to stored wiki pages and revisions.
	 *
	 * Runs the same sanitisers as the wiki write filter over existing
	 * post_content, post_title (plain text), and post_excerpt, in batches. Unchanged rows are skipped and changed rows
	 * keep their modified date. A completed run marks the background backfill
	 * as done.
	 *
	 * ## OPTIONS
	 *
	 * [--dry-run]
	 * : Report which rows would change without writing.
	 *
	 * [--batch-size=<n>]
	 * : Rows per batch (1-1000).
	 * ---
	 * default: 100
	 * ---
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
	 *     wp intelligence wiki sanitize-content --dry-run
	 *     wp intelligence wiki sanitize-content --batch-size=500
	 *
	 * @subcommand sanitize-content
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function sanitize_content( $args, $assoc_args ) {
		unset( $args );

		if ( ! class_exists( 'Intelligence_Wiki_Content_Backfill' ) ) {
			WP_CLI::error( 'Wiki content backfill is unavailable.' );
			return;
		}

		$dry_run    = ! empty( $assoc_args['dry-run'] );
		$batch_size = max( 1, min( Intelligence_Wiki_Content_Backfill::MAX_BATCH_SIZE, (int) ( $assoc_args['batch-size'] ?? Intelligence_Wiki_Content_Backfill::DEFAULT_BATCH_SIZE ) ) );
		$format     = $assoc_args['format'] ?? 'text';
		$progress   = static function ( array $report ): void {
			Intelligence_CLI_Output::progress( sprintf( 'Batch through ID %d: scanned %d, changed %d.', $report['last_id'], $report['scanned'], $report['changed'] ) );
		};

		$totals            = Intelligence_Wiki_Content_Backfill::run_all( $batch_size, $dry_run, $progress );
		$totals['dry_run'] = $dry_run;

		if ( 'json' === $format ) {
			WP_CLI::log( (string) Intelligence_CLI_Output::encode_json( $totals ) );
			return;
		}

		if ( $dry_run ) {
			WP_CLI::success( sprintf( 'Dry run: %d of %d row(s) would change.', $totals['changed'], $totals['scanned'] ) );
			return;
		}

		WP_CLI::success( sprintf( 'Sanitised %d of %d row(s) (%d changed).', $totals['updated'], $totals['scanned'], $totals['changed'] ) );
	}

	/**
	 * Resolve a CLI file path, including Studio host-path mappings.
	 *
	 * Studio runs WP-CLI inside a virtual WordPress filesystem. Operators and
	 * agents often pass host absolute paths from the surrounding macOS process;
	 * when that path points inside the configured Studio site, translate it back
	 * to the runtime ABSPATH before checking existence.
	 *
	 * @param string $path Operator-supplied path.
	 * @return string Runtime-readable path when it can be resolved.
	 */
	public static function resolve_cli_file_path( string $path ): string {
		return Intelligence_Wiki_Cli_Input_Resolver::resolve_file_path( $path );
	}
}
