<?php
/**
 * Smoke: attachments of wiki pages follow their page's read policy.
 *
 * Covers the shared `read_post` mapping (attachments and revisions resolve
 * through their wiki parent), attachment queries (`/wp/v2/media` list and
 * `?parent=`, media modal), single media reads, oEmbed, canonical redirects,
 * and attachment links. Principals who may read (or edit) the parent keep
 * every attachment.
 *
 *   php tests/access/wiki-attachments-read-policy-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once dirname( __DIR__ ) . '/support/wiki-related-access-harness.php';

echo "=== wiki-attachments-read-policy-smoke ===\n";
intel_related_require_policy();

/**
 * Run the_posts over the attachment fixtures and return the kept IDs.
 *
 * @param WP_Query|null $query Query.
 * @return int[]
 */
function intel_attachments_visible( ?WP_Query $query = null ): array {
	$posts = array( get_post( 6 ), get_post( 8 ), get_post( 12 ), get_post( 20 ) );
	return array_map( static fn( WP_Post $post ): int => $post->ID, apply_filters( 'the_posts', $posts, $query ?? new WP_Query() ) );
}

$attachments_controller = array( new WP_REST_Attachments_Controller(), 'get_item' );

foreach ( array( 'private', 'public' ) as $visibility ) {
	echo "\n[{$visibility}] principals without wiki read access\n";
	foreach ( array( 'anonymous', 'subscriber' ) as $principal ) {
		intel_related_as( $principal, $visibility );

		intel_related_assert( ! current_user_can( 'read_post', 5 ), "{$principal}: read_post denied for the restricted page" );
		intel_related_assert( ! current_user_can( 'read_post', 6 ), "{$principal}: read_post denied for its attachment" );
		intel_related_assert( ! current_user_can( 'read_post', 13 ), "{$principal}: read_post denied for its revision" );
		intel_related_assert( ! current_user_can( 'read_page', 6 ), "{$principal}: read_page denied for its attachment" );
		intel_related_assert( ! current_user_can( 'read_post', 12 ), "{$principal}: read_post denied for a draft page attachment" );
		intel_related_assert( current_user_can( 'read_post', 20 ), "{$principal}: regular posts are untouched" );

		$visible = intel_attachments_visible();
		intel_related_assert( ! in_array( 6, $visible, true ) && ! in_array( 12, $visible, true ), "{$principal}: attachment queries omit attachments of unreadable pages" );
		intel_related_assert( in_array( 20, $visible, true ), "{$principal}: attachment queries keep other posts" );

		$query               = new WP_Query( array( 'post_parent' => 5 ) );
		$query->found_posts  = 1;
		$query->main         = true;
		$query->singular     = true;
		$posts               = apply_filters( 'the_posts', array( get_post( 6 ) ), $query );
		intel_related_assert( array() === $posts && 0 === $query->found_posts, "{$principal}: found_posts omits dropped attachments" );
		intel_related_assert( true === $query->get( Intelligence_Wiki_Private_Access::BLOCKED_QUERY_VAR ), "{$principal}: an attachment page of an unreadable page resolves to 404" );

		$result = apply_filters( 'rest_dispatch_request', null, new WP_REST_Request( array( 'id' => '6' ) ), '/wp/v2/media/(?P<id>[\d]+)', array( 'callback' => $attachments_controller ) );
		intel_related_assert( $result instanceof WP_Error && 'rest_post_invalid_id' === $result->get_error_code(), "{$principal}: single media read is refused as not found" );

		intel_related_assert( false === apply_filters( 'is_post_embeddable', true, get_post( 6 ) ), "{$principal}: attachment is not oEmbed-able" );

		$GLOBALS['intel_query_vars'] = array( 'attachment_id' => 6 );
		intel_related_assert( false === apply_filters( 'redirect_canonical', 'https://example.test/wiki/project-nightingale/nightingale-scan/', 'https://example.test/?attachment_id=6' ), "{$principal}: no canonical redirect to the page path" );
		$GLOBALS['intel_query_vars'] = array();

		$link = apply_filters( 'attachment_link', 'https://example.test/wiki/project-nightingale/nightingale-scan/', 6 );
		intel_related_assert( ! str_contains( $link, 'project-nightingale' ), "{$principal}: attachment link omits the page path" );
	}

	echo "\n[{$visibility}] readable pages and privileged principals\n";
	intel_related_as( 'anonymous', $visibility );
	$readable = 'public' === $visibility;
	intel_related_assert( $readable === current_user_can( 'read_post', 8 ), "anonymous: attachment of a readable page follows the visibility mode ({$visibility})" );
	intel_related_assert( $readable === in_array( 8, intel_attachments_visible(), true ), 'anonymous: readable page attachment kept only when the wiki is readable' );

	foreach ( array( 'team member', 'administrator' ) as $principal ) {
		intel_related_as( $principal, $visibility );
		intel_related_assert( current_user_can( 'read_post', 6 ), "{$principal}: reads the attachment" );
		intel_related_assert( array( 6, 8, 12, 20 ) === intel_attachments_visible(), "{$principal}: keeps every attachment" );
		$result = apply_filters( 'rest_dispatch_request', null, new WP_REST_Request( array( 'id' => '6' ) ), '/wp/v2/media/(?P<id>[\d]+)', array( 'callback' => $attachments_controller ) );
		intel_related_assert( null === $result, "{$principal}: single media read proceeds" );
		intel_related_assert( true === apply_filters( 'is_post_embeddable', true, get_post( 6 ) ), "{$principal}: attachment stays oEmbed-able" );
		intel_related_assert( str_contains( apply_filters( 'attachment_link', 'https://example.test/wiki/project-nightingale/nightingale-scan/', 6 ), 'project-nightingale' ), "{$principal}: attachment link unchanged" );
	}
}

echo "\n=== wiki-attachments-read-policy-smoke: ALL PASS ===\n";
