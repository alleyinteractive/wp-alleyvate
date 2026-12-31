<?php
/**
 * Class file for Test_User_Enumeration_Restrictions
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

use Mantle\Testing\Concerns\Refresh_Database;
use Mantle\Testkit\Test_Case;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for the user enumeration restrictions feature.
 */
final class UserEnumerationRestrictionsTest extends Test_Case {
	use Refresh_Database;

	/**
	 * Feature instance.
	 *
	 * @var User_Enumeration_Restrictions
	 */
	private User_Enumeration_Restrictions $feature;

	/**
	 * Set up.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->feature = new User_Enumeration_Restrictions();
	}

	/**
	 * User should receive the given response code when accessing user routes.
	 *
	 * @param bool $logged_in       Whether a user is logged in.
	 * @param int  $expected_status Expected response code.
	 */
	#[DataProvider( 'dataprovider_rest_enumeration_by_user' )]
	public function test_rest_enumeration_by_user( bool $logged_in, int $expected_status ): void {
		/*
		 * Individual users can be read anonymously over the REST API only
		 * if they're the author of a post that is itself shown in REST.
		 */
		$post = self::factory()->post->create_and_get(
			[
				'post_author' => self::factory()->user->create(),
			]
		);

		$reqs = [
			new \WP_REST_Request( 'GET', '/wp/v2/users' ), // Collection.
			new \WP_REST_Request( 'GET', "/wp/v2/users/{$post->post_author}" ), // Item.
		];

		wp_set_current_user( 0 );

		foreach ( $reqs as $req ) {
			$res = rest_do_request( $req );

			if ( $res->get_status() !== 200 ) {
				$this->markTestSkipped(
					"Could not test feature because anonymous request for route {$req->get_route()} returned"
					. " HTTP {$res->get_status()} even though feature is not booted",
				);
			}
		}

		$this->feature->boot();

		if ( $logged_in ) {
			wp_set_current_user( self::factory()->user->create() );
		}

		foreach ( $reqs as $req ) {
			$res = rest_do_request( $req );

			$this->assertSame(
				$expected_status,
				$res->get_status(),
				"Route: {$req->get_route()}",
			);
		}
	}

	/**
	 * Data provider for the test_rest_enumeration_by_user test.
	 *
	 * @return array
	 */
	public static function dataprovider_rest_enumeration_by_user(): array {
		return [
			'logged-out user' => [ false, 401 ],
			'logged-in user'  => [ true, 200 ],
		];
	}

	/**
	 * Logged-out users should be blocked from every route that reads users, however it is
	 * spelled and whichever namespace it is in, and from no other routes.
	 *
	 * @param string $method          Request method.
	 * @param string $route           Route to request. '%d' is replaced with the ID of a published author.
	 * @param bool   $logged_in       Whether a user is logged in.
	 * @param int    $expected_status Expected response code.
	 */
	#[DataProvider( 'dataprovider_rest_enumeration_by_route' )]
	public function test_rest_enumeration_by_route( string $method, string $route, bool $logged_in, int $expected_status ): void {
		$post = self::factory()->post->create_and_get(
			[
				'post_author' => self::factory()->user->create(),
			]
		);

		// Fires 'rest_api_init', after which routes can be registered.
		rest_get_server();

		// A plugin's copy of the core users endpoint.
		$controller = new class() extends \WP_REST_Users_Controller {
			/**
			 * Constructor.
			 */
			public function __construct() {
				parent::__construct();

				$this->namespace = 'alleyvate-test/v1';
			}
		};
		$controller->register_routes();

		$req = new \WP_REST_Request( $method, sprintf( $route, $post->post_author ) );

		wp_set_current_user( 0 );

		$res = rest_do_request( $req );

		if ( $res->get_status() !== 200 ) {
			$this->markTestSkipped(
				"Could not test feature because anonymous {$method} request for route {$req->get_route()} returned"
				. " HTTP {$res->get_status()} even though feature is not booted",
			);
		}

		$this->feature->boot();

		if ( $logged_in ) {
			wp_set_current_user( self::factory()->user->create() );
		}

		$res = rest_do_request( $req );

		$this->assertSame( $expected_status, $res->get_status(), "Route: {$method} {$req->get_route()}" );
	}

	/**
	 * Data provider for the test_rest_enumeration_by_route test.
	 *
	 * @return array
	 */
	public static function dataprovider_rest_enumeration_by_route(): array {
		return [
			'mixed-case collection, logged out'  => [ 'GET', '/wp/v2/Users', false, 401 ],
			'mixed-case collection, logged in'   => [ 'GET', '/wp/v2/Users', true, 200 ],
			'mixed-case item, logged out'        => [ 'GET', '/wp/v2/uSers/%d', false, 401 ],
			'mixed-case item, logged in'         => [ 'GET', '/wp/v2/uSers/%d', true, 200 ],
			'plugin copy collection, logged out' => [ 'GET', '/alleyvate-test/v1/users', false, 401 ],
			'plugin copy collection, logged in'  => [ 'GET', '/alleyvate-test/v1/users', true, 200 ],
			'plugin copy item, logged out'       => [ 'GET', '/alleyvate-test/v1/users/%d', false, 401 ],
			'plugin copy item, logged in'        => [ 'GET', '/alleyvate-test/v1/users/%d', true, 200 ],
			'HEAD collection, logged out'        => [ 'HEAD', '/wp/v2/users', false, 401 ],
			'HEAD collection, logged in'         => [ 'HEAD', '/wp/v2/users', true, 200 ],
			'unrelated route, logged out'        => [ 'GET', '/wp/v2/posts', false, 200 ],
		];
	}
}
