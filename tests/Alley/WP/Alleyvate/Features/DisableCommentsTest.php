<?php
/**
 * Class file for Test_Disable_Comments
 *
 * (c) Alley <info@alley.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * @package wp-alleyvate
 */

declare(strict_types=1);

namespace Alley\WP\Alleyvate\Features;

use Mantle\Testkit\Test_Case;
use Mantle\Testing\Concerns\{Admin_Screen, Refresh_Database};
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for fully disabling comment functionality.
 */
final class DisableCommentsTest extends Test_Case {
	use Concerns\RemoveMetaBox;
	use Admin_Screen;
	use Refresh_Database;

	/**
	 * Feature instance.
	 *
	 * @var Disable_Comments
	 */
	private Disable_Comments $feature;

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();

		// Turn off comment flood checking in order to run these tests.
		add_filter( 'wp_is_comment_flood', '__return_false', \PHP_INT_MAX );

		$this->feature = new Disable_Comments();

		// Ensure "comment_author_IP" is set to a valid value for the tests.
		// Without it, the tests will throw a notice.
		add_filter(
			'preprocess_comment',
			function ( $data ) {
				if ( ! isset( $data['comment_author_IP'] ) ) {
					$data['comment_author_IP'] = '127.0.0.1';
				}

				return $data;
			}
		);
	}

	/**
	 * Tear down.
	 */
	protected function tearDown(): void {
		parent::tearDown();

		// Turn on comment flood checking again.
		remove_filter( 'wp_is_comment_flood', '__return_false', \PHP_INT_MAX );
	}

	/**
	 * Test that the feature prevents fetching a count of comments via the
	 * get_comments function for unauthenticated users.
	 */
	public function test_get_comments_count_returns_empty(): void {
		$post_id = self::factory()->post->create();
		wp_insert_comment(
			[
				'comment_post_ID' => $post_id,
				'comment_content' => 'Lorem ipsum dolor sit amet.',
			]
		);
		$this->assertSame(
			1,
			get_comments(
				[
					'post_id' => $post_id,
					'count'   => true,
				]
			)
		);

		// Activate the disable comments feature.
		$this->feature->boot();

		// Authenticate a user.
		wp_set_current_user( self::factory()->user->create() );

		// Ensure that comments are still counted for authenticated users.
		$this->assertSame(
			1,
			get_comments(
				[
					'post_id' => $post_id,
					'count'   => true,
				]
			)
		);

		// Log out to test unauthenticated behavior.
		wp_set_current_user( 0 );

		// Ensure comment count is zero for unauthenticated users.
		$this->assertSame(
			0,
			get_comments(
				[
					'post_id' => $post_id,
					'count'   => true,
				]
			)
		);
	}

	/**
	 * Test that the feature prevents posting new comments for unauthenticated
	 * users.
	 */
	public function test_prevent_comment_posting(): void {
		$post_id = self::factory()->post->create();

		// Post a comment on the post and ensure that it posts correctly.
		$result_pre = wp_handle_comment_submission(
			[
				'author'            => 'Test Author',
				'comment_author_IP' => '127.0.0.1',
				'comment_parent'    => 0,
				'comment_post_ID'   => $post_id,
				'comment'           => 'Lorem ipsum dolor sit amet.',
				'email'             => 'user@example.org',
				'url'               => 'https://example.org',
			]
		);
		$this->assertNotWPError( $result_pre );

		// Activate the disable comments feature.
		$this->feature->boot();

		// Ensure that posting a comment still works for authenticated users.
		wp_set_current_user( self::factory()->user->create() );
		$result_auth = wp_handle_comment_submission(
			[
				'author'            => 'Auth User',
				'comment_author_IP' => '127.0.0.1',
				'comment_parent'    => 0,
				'comment_post_ID'   => $post_id,
				'comment'           => 'Lorem ipsum dolor sit amet.',
				'email'             => 'user@example.org',
				'url'               => 'https://example.org',
			]
		);
		$this->assertNotWPError( $result_auth );

		// Log out to test unauthenticated behavior.
		wp_set_current_user( 0 );

		// Ensure that posting a comment fails for unauthenticated users.
		$result_unauth = wp_handle_comment_submission(
			[
				'author'            => 'Testy McTesterson',
				'comment_author_IP' => '127.0.0.1',
				'comment_parent'    => 0,
				'comment_post_ID'   => $post_id,
				'comment'           => 'A new comment on a post with comments closed.',
				'email'             => 'testy@example.org',
				'url'               => 'https://example.org/testy',
			]
		);
		$this->assertWPError( $result_unauth );
	}

	/**
	 * Test that the Comments menu item is removed from the primary admin menu on the left and the admin bar.
	 */
	public function test_remove_comments_from_admin_menus(): void {
		// Reset admin menus.
		/* phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited */
		global $menu, $submenu;
		$menu    = [];
		$submenu = [];
		/* phpcs:enable */

		// Become admin and load the admin menu to build the $menu global.
		$this->acting_as( 'administrator' );
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/menu.php';

		// Ensure comments are in the menu before activating the feature.
		$this->assertNotEmpty( array_filter( $menu, fn( $item ) => 'edit-comments.php' === $item[2] ) );
		$this->assertSame( 'options-discussion.php', $submenu['options-general.php'][25][2] );

		// Removing the menu item happens on 'admin_menu', which has already occurred, so we need to call the callback directly.
		$this->feature::action__admin_menu();

		// Ensure comments have been removed from the menu.
		$this->assertEmpty( array_filter( $menu, fn( $item ) => 'edit-comments.php' === $item[2] ) );
		$this->assertArrayNotHasKey( 25, $submenu['options-general.php'] );

		// Clear the current screen global.
		unset( $GLOBALS['current_screen'] );
		$GLOBALS['wp']->main();

		// Build the admin bar menu and ensure comments are in it by default.
		_wp_admin_bar_init();

		global $wp_admin_bar;
		$this->assertInstanceOf( \WP_Admin_Bar::class, $wp_admin_bar );
		set_current_screen( 'dashboard' );
		do_action( 'admin_bar_menu', $wp_admin_bar ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
		$this->assertNotEmpty( $wp_admin_bar->get_node( 'comments' ) );

		// Removing the menu item happens on 'admin_bar_menu', which has already occurred, so we need to call the callback directly.
		$this->feature::action__admin_bar_menu( $wp_admin_bar );

		// Ensure the comments node was removed from the admin bar.
		$this->assertEmpty( $wp_admin_bar->get_node( 'comments' ) );
	}

	/**
	 * Test that the comments meta boxes are removed.
	 */
	public function test_remove_meta_boxes(): void {
		$this->assertMetaBoxRemoval(
			feature: $this->feature,
			id: 'commentsdiv',
			priority: 'core',
		);
	}

	/**
	 * Test that the feature removes post type support for comments.
	 */
	public function test_remove_post_type_support(): void {
		$post_id = self::factory()->post->create();

		// Ensure that the default is to enable comments on the 'post' post type.
		$this->assertTrue( post_type_supports( 'post', 'comments' ) );

		// Ensure the comment status is reported as open and the replies link exists out of the box.
		$result = rest_do_request( \sprintf( '/wp/v2/posts/%d', $post_id ) );
		$this->assertSame( 'open', $result->data['comment_status'] );
		$this->assertArrayHasKey( 'replies', $result->get_links() );

		// Removing post type support happens on 'init', which has already occurred, so we need to call the callback directly.
		$this->feature::action__init();

		// Ensure that the 'post' post type no longer supports comments.
		$this->assertFalse( post_type_supports( 'post', 'comments' ) );

		// Ensure the comment status is reported as closed and the replies link has been removed.
		$result = rest_do_request( \sprintf( '/wp/v2/posts/%d', $post_id ) );
		$this->assertSame( 'closed', $result->data['comment_status'] );
		$this->assertArrayNotHasKey( 'replies', $result->get_links() );
	}

	/**
	 * Test that the feature prevents access to REST routes related to comments
	 * by unauthenticated users.
	 */
	public function test_remove_rest_routes(): void {
		$post_id    = self::factory()->post->create();
		$comment_id = wp_insert_comment(
			[
				'comment_post_ID' => $post_id,
				'comment_content' => 'Lorem ipsum dolor sit amet.',
			]
		);

		// Ensure comment routes exist before the plugin is active.
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/wp/v2/comments', $routes );
		$this->assertArrayHasKey( '/wp/v2/comments/(?P<id>[\d]+)', $routes );

		// Ensure comment routes are successful before the plugin is active.
		$result_generic  = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$result_specific = rest_do_request( new \WP_REST_Request( 'GET', \sprintf( '/wp/v2/comments/%d', $comment_id ) ) );
		$this->assertSame( 200, $result_generic->get_status() );
		$this->assertSame( 200, $result_specific->get_status() );

		// Activate plugin.
		$this->feature->boot();

		// Authenticate a user.
		wp_set_current_user( self::factory()->user->create() );
		
		// Ensure comment routes still exist for authenticated users.
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/wp/v2/comments', $routes );
		$this->assertArrayHasKey( '/wp/v2/comments/(?P<id>[\d]+)', $routes );

		// Ensure comment routes are still successful for authenticated users.
		$result_generic  = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$result_specific = rest_do_request( new \WP_REST_Request( 'GET', \sprintf( '/wp/v2/comments/%d', $comment_id ) ) );
		$this->assertSame( 200, $result_generic->get_status() );
		$this->assertSame( 200, $result_specific->get_status() );

		// Log out to test unauthenticated behavior.
		wp_set_current_user( 0 );
		
		// Ensure comment routes still exist for an unauthenticated user.
		$routes = rest_get_server()->get_routes();
		$this->assertArrayHasKey( '/wp/v2/comments', $routes );
		$this->assertArrayHasKey( '/wp/v2/comments/(?P<id>[\d]+)', $routes );

		// Ensure comment routes 401.
		$result_generic  = rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/comments' ) );
		$result_specific = rest_do_request( new \WP_REST_Request( 'GET', \sprintf( '/wp/v2/comments/%d', $comment_id ) ) );
		$this->assertSame( 401, $result_generic->get_status() );
		$this->assertSame( 401, $result_specific->get_status() );
	}

	/**
	 * Test that the feature removes rewrite rules related to comments.
	 */
	public function test_remove_rewrite_rules(): void {
		// Ensure comments rewrite rules exist before activating the feature.
		$rewrite_rules = get_option( 'rewrite_rules' );
		$this->assertArrayHasKey( 'comments/feed/(feed|rdf|rss|rss2|atom)/?$', $rewrite_rules );
		$this->assertArrayHasKey( 'comments/(feed|rdf|rss|rss2|atom)/?$', $rewrite_rules );
		$this->assertArrayHasKey( 'comments/embed/?$', $rewrite_rules );
		$this->assertArrayHasKey( '[0-9]{4}/[0-9]{1,2}/[0-9]{1,2}/[^/]+/attachment/([^/]+)/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayHasKey( '([0-9]{4})/([0-9]{1,2})/([0-9]{1,2})/([^/]+)/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayHasKey( '[0-9]{4}/[0-9]{1,2}/[0-9]{1,2}/[^/]+/([^/]+)/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayHasKey( '([0-9]{4})/([0-9]{1,2})/([0-9]{1,2})/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayHasKey( '([0-9]{4})/([0-9]{1,2})/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayHasKey( '([0-9]{4})/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayHasKey( '.?.+?/attachment/([^/]+)/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayHasKey( '(.?.+?)/comment-page-([0-9]{1,})/?$', $rewrite_rules );

		// Activate feature.
		$this->feature->boot();

		// Flush the rewrite rules and load in our changes.
		flush_rewrite_rules( false ); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules
		$rewrite_rules = get_option( 'rewrite_rules' );

		// Ensure rewrite rules have been removed.
		$this->assertArrayNotHasKey( 'comments/feed/(feed|rdf|rss|rss2|atom)/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( 'comments/(feed|rdf|rss|rss2|atom)/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( 'comments/embed/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( '[0-9]{4}/[0-9]{1,2}/[0-9]{1,2}/[^/]+/attachment/([^/]+)/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( '([0-9]{4})/([0-9]{1,2})/([0-9]{1,2})/([^/]+)/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( '[0-9]{4}/[0-9]{1,2}/[0-9]{1,2}/[^/]+/([^/]+)/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( '([0-9]{4})/([0-9]{1,2})/([0-9]{1,2})/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( '([0-9]{4})/([0-9]{1,2})/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( '([0-9]{4})/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( '.?.+?/attachment/([^/]+)/comment-page-([0-9]{1,})/?$', $rewrite_rules );
		$this->assertArrayNotHasKey( '(.?.+?)/comment-page-([0-9]{1,})/?$', $rewrite_rules );
	}

	/**
	 * Test that the feature suppresses being able to fetch comments for posts
	 * for unauthenticated users.
	 */
	public function test_suppress_comment_fetch(): void {
		// Make a post and give it a comment, then ensure the comment is returned.
		$post_id = self::factory()->post->create();
		wp_insert_comment(
			[
				'comment_post_ID' => $post_id,
				'comment_content' => 'Lorem ipsum dolor sit amet.',
			]
		);
		$this->assertNotEmpty( get_comments( [ 'post_id' => $post_id ] ) );

		// Activate the disable comments feature.
		$this->feature->boot();

		// Authenticate a user.
		wp_set_current_user( self::factory()->user->create() );

		// Ensure that comments are still returned for authenticated users.
		$this->assertNotEmpty( get_comments( [ 'post_id' => $post_id ] ) );

		// Log out to test unauthenticated behavior.
		wp_set_current_user( 0 );

		// Ensure comments are suppressed.
		$this->assertEmpty( get_comments( [ 'post_id' => $post_id ] ) );
	}

	/**
	 * Test that the feature reports comment count as 0 for unauthenticated users.
	 */
	public function test_suppress_comments_number(): void {
		// Create a post and give it a comment.
		$post_id = self::factory()->post->create();
		wp_insert_comment(
			[
				'comment_post_ID' => $post_id,
				'comment_content' => 'Lorem ipsum dolor sit amet.',
			]
		);

		// Ensure that the get_comments_number function returns the correct comment count.
		$this->assertSame( 1, (int) get_comments_number( $post_id ) );

		// Activate the feature.
		$this->feature->boot();

		// Authenticate a user.
		wp_set_current_user( self::factory()->user->create() );

		// Ensure that the get_comments_number function still returns the correct comment count.
		$this->assertSame( 1, (int) get_comments_number( $post_id ) );

		// Log out to test unauthenticated behavior.
		wp_set_current_user( 0 );

		// Ensure the comments number is reported as 0.
		$this->assertSame( 0, (int) get_comments_number( $post_id ) );
	}

	/**
	 * Test that the comment screens redirect to the dashboard, and others don't.
	 *
	 * @param string $screen        Screen to request.
	 * @param bool   $is_redirected Whether the screen should redirect.
	 */
	#[DataProvider( 'data_admin_screens' )]
	public function test_comment_screens_redirect( string $screen, bool $is_redirected ): void {
		global $pagenow;

		$original = $pagenow;
		$pagenow  = $screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$location = null;

		// Stop before the feature exits.
		add_filter( 'wp_redirect', fn ( $url ) => throw new \RuntimeException( $url ) );

		try {
			Disable_Comments::action__admin_init();
		} catch ( \RuntimeException $e ) {
			$location = $e->getMessage();
		} finally {
			$pagenow = $original; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}

		$this->assertSame( $is_redirected ? admin_url() : null, $location );
	}

	/**
	 * Data provider for {@see self::test_comment_screens_redirect()}.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public static function data_admin_screens(): array {
		return [
			'list of comments'    => [ 'edit-comments.php', true ],
			'single comment'      => [ 'comment.php', true ],
			'discussion settings' => [ 'options-discussion.php', true ],
			'list of posts'       => [ 'edit.php', false ],
		];
	}
}
