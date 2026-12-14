<?php
/**
 * Tests for the lost password forms of WordPress and WooCommerce.
 *
 * @package captchafox
 */

namespace CaptchaFox\Tests;

use CaptchaFox\Plugins\Woocommerce\LostPassword as WoocommerceLostPassword;
use CaptchaFox\Plugins\Wordpress\LostPassword as WordpressLostPassword;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WP_Error;

class LostPasswordTest extends TestCase {

	protected function setUp(): void {
		cf_test_reset();
		cf_test_set_option( 'captchafox_options', [ 'field_secret' => 'secret' ] );
		$_SERVER['REMOTE_ADDR']    = '203.0.113.10';
		$_POST['wc_reset_password'] = 'true';
	}

	protected function tearDown(): void {
		cf_test_reset();
	}

	public static function forms() {
		return [
			'WordPress'   => [ WordpressLostPassword::class ],
			'WooCommerce' => [ WoocommerceLostPassword::class ],
		];
	}

	#[DataProvider( 'forms' )]
	public function test_request_without_token_is_refused( $form ) {
		$errors = new WP_Error();

		( new \ReflectionClass( $form ) )->newInstanceWithoutConstructor()->verify( $errors );

		$this->assertSame( [ 'invalid_captcha' ], $errors->get_error_codes() );
	}

	#[DataProvider( 'forms' )]
	public function test_request_with_failing_answer_is_refused( $form ) {
		$_POST['cf-captcha-response']            = 'token';
		$GLOBALS['cf_test_remote_post_response'] = [
			'body'     => '{"success":false,"error-codes":["timeout-or-duplicate"]}',
			'response' => [ 'code' => 200 ],
		];
		$errors = new WP_Error();

		( new \ReflectionClass( $form ) )->newInstanceWithoutConstructor()->verify( $errors );

		$this->assertSame( [ 'invalid_captcha' ], $errors->get_error_codes() );
	}

	#[DataProvider( 'forms' )]
	public function test_request_with_passing_answer_is_not_refused( $form ) {
		$_POST['cf-captcha-response'] = 'token';
		$errors = new WP_Error();

		( new \ReflectionClass( $form ) )->newInstanceWithoutConstructor()->verify( $errors );

		$this->assertSame( [], $errors->get_error_codes() );
	}

	public function test_woocommerce_ignores_requests_of_other_forms() {
		unset( $_POST['wc_reset_password'] );
		$errors = new WP_Error();

		( new \ReflectionClass( WoocommerceLostPassword::class ) )->newInstanceWithoutConstructor()->verify( $errors );

		$this->assertSame( [], $errors->get_error_codes() );
	}

	public function test_wordpress_checks_only_requests_of_the_login_page() {
		$form = ( new \ReflectionClass( WordpressLostPassword::class ) )->newInstanceWithoutConstructor();

		$form->setup();
		$this->assertNotContains( [ 'lostpassword_post', [ $form, 'verify' ] ], $GLOBALS['cf_test_actions'] );
		$this->assertContains( [ 'login_form_lostpassword', [ $form, 'listen' ] ], $GLOBALS['cf_test_actions'] );
		$this->assertContains( [ 'login_form_retrievepassword', [ $form, 'listen' ] ], $GLOBALS['cf_test_actions'] );

		$form->listen();
		$this->assertContains( [ 'lostpassword_post', [ $form, 'verify' ] ], $GLOBALS['cf_test_actions'] );
	}
}
