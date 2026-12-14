<?php
/**
 * Tests for CaptchaFox API request validation.
 *
 * @package captchafox
 */

namespace CaptchaFox\Tests;

use CaptchaFox\Helper\CaptchaFox;
use CaptchaFox\Helper\Request;
use CaptchaFox\Helper\Analytics;
use CaptchaFox\Plugins\FluentForms\CaptchaFoxElement;
use CaptchaFox\Plugins\NinjaForms\CaptchaFoxField;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RequestValidationTest extends TestCase {

	/**
	 * File that error_log() writes to during a test.
	 *
	 * @var string
	 */
	private $log_file;

	protected function setUp(): void {
		cf_test_reset();
		cf_test_set_option( 'captchafox_security', [ 'field_statistics' => '1' ] );
		cf_test_set_option( 'captchafox_options', [ 'field_secret' => 'secret-of-the-site' ] );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';

		$this->log_file = tempnam( sys_get_temp_dir(), 'cf-log' );
	}

	protected function tearDown(): void {
		unlink( $this->log_file );
		cf_test_reset();
	}

	/**
	 * Send error_log() to the test's file. PHPUnit redirects the log around each test method and restores it after.
	 */
	private function capture_log() {
		ini_set( 'error_log', $this->log_file );
	}

	/**
	 * Turn blocking on an outage on or off.
	 *
	 * @param bool $block Whether an outage rejects the request.
	 */
	private function set_block_on_outage( $block ) {
		cf_test_set_option( 'captchafox_security', [
			'field_statistics'      => '1',
			'field_block_on_outage' => $block ? '1' : '',
		] );
	}

	public static function outages(): array {
		return [
			'network error' => [ new \WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ), 'request failed: cURL error 6: Could not resolve host' ],
			'timeout'       => [ new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 'request failed: cURL error 28: Operation timed out' ],
			'HTTP 502'      => [ [ 'body' => '', 'response' => [ 'code' => 502 ] ], 'HTTP status 502' ],
			'HTTP 503'      => [ [ 'body' => '', 'response' => [ 'code' => 503 ] ], 'HTTP status 503' ],
			'HTTP 504'      => [ [ 'body' => '', 'response' => [ 'code' => 504 ] ], 'HTTP status 504' ],
		];
	}

	public static function unusable_answers(): array {
		return [
			'HTTP 500'          => [ [ 'body' => '{"error":"ReplyError"}', 'response' => [ 'code' => 500 ] ], 'HTTP status 500' ],
			'HTTP 404'          => [ [ 'body' => '{"success":true}', 'response' => [ 'code' => 404 ] ], 'HTTP status 404' ],
			'HTTP 413'          => [ [ 'body' => '', 'response' => [ 'code' => 413 ] ], 'HTTP status 413' ],
			'HTTP 429'          => [ [ 'body' => '', 'response' => [ 'code' => 429 ] ], 'HTTP status 429' ],
			'HTTP 302'          => [ [ 'body' => '{"success":true}', 'response' => [ 'code' => 302 ] ], 'HTTP status 302' ],
			'no JSON'           => [ [ 'body' => 'not-json', 'response' => [ 'code' => 200 ] ], 'answer without a boolean success' ],
			'JSON array'        => [ [ 'body' => '[{"success":true}]', 'response' => [ 'code' => 200 ] ], 'answer without a boolean success' ],
			'no success'        => [ [ 'body' => '{"error-codes":[]}', 'response' => [ 'code' => 200 ] ], 'answer without a boolean success' ],
			'success as string' => [ [ 'body' => '{"success":"true"}', 'response' => [ 'code' => 200 ] ], 'answer without a boolean success' ],
			'success as number' => [ [ 'body' => '{"success":1}', 'response' => [ 'code' => 200 ] ], 'answer without a boolean success' ],
		];
	}

	public function test_validate_returns_success_object_for_api_pass() {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = [
			'body'     => '{"success":true}',
			'response' => [ 'code' => 200 ],
		];

		$result = Request::validate( 'token', 'test-form' );

		$this->assertTrue( $result->success );
		$this->assertSame( [], $result->errors );
		$this->assertSame( 1, Analytics::get_stats()['passed'] );
	}

	public function test_validate_sends_with_a_timeout_of_five_seconds() {
		$this->capture_log();
		Request::validate( 'token' );

		$this->assertCount( 1, $GLOBALS['cf_test_remote_post_calls'] );
		$this->assertSame( 5, $GLOBALS['cf_test_remote_post_calls'][0][1]['timeout'] );
	}

	#[DataProvider( 'outages' )]
	public function test_outage_passes_and_is_logged_by_default( $answer, $cause ) {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = $answer;

		$result = Request::validate( 'the-token', 'test-form' );

		$this->assertTrue( $result->success );
		$this->assertSame( 1, Analytics::get_stats()['reasons']['api_error'] );

		$log = file_get_contents( $this->log_file );
		$this->assertStringContainsString( 'CaptchaFox: siteverify could not be reached (source: test-form): ' . $cause, $log );
		$this->assertSame( 1, substr_count( trim( $log ), "\n" ) + 1 );
		$this->assertStringNotContainsString( 'secret-of-the-site', $log );
		$this->assertStringNotContainsString( 'the-token', $log );
		$this->assertStringNotContainsString( '203.0.113.10', $log );
	}

	#[DataProvider( 'outages' )]
	public function test_outage_is_rejected_when_blocking_is_on( $answer, $cause ) {
		$this->capture_log();
		$this->set_block_on_outage( true );
		$GLOBALS['cf_test_remote_post_response'] = $answer;

		$result = Request::validate( 'the-token', 'test-form' );

		$this->assertFalse( $result->success );
		$this->assertSame( [ 'api_error' ], $result->errors );
		$this->assertSame( 1, Analytics::get_stats()['reasons']['api_error'] );
		$this->assertStringContainsString( $cause, file_get_contents( $this->log_file ) );
	}

	#[DataProvider( 'unusable_answers' )]
	public function test_unusable_answer_is_rejected_and_logged_whatever_the_setting( $answer, $cause ) {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = $answer;

		$this->set_block_on_outage( false );
		$off = Request::validate( 'the-token', 'test-form' );

		$this->set_block_on_outage( true );
		$on = Request::validate( 'the-token', 'test-form' );

		$this->assertFalse( $off->success );
		$this->assertSame( [ 'api_error' ], $off->errors );
		$this->assertFalse( $on->success );
		$this->assertSame( 2, Analytics::get_stats()['reasons']['api_error'] );

		$log = file_get_contents( $this->log_file );
		$this->assertSame( 2, substr_count( $log, 'CaptchaFox: siteverify gave no usable answer, the request is rejected (source: test-form): ' . $cause ) );
		$this->assertSame( 2, substr_count( trim( $log ), "\n" ) + 1 );
		$this->assertStringNotContainsString( 'secret-of-the-site', $log );
		$this->assertStringNotContainsString( 'the-token', $log );
		$this->assertStringNotContainsString( '203.0.113.10', $log );
	}

	public function test_outage_passes_when_blocking_is_off() {
		$this->capture_log();
		$this->set_block_on_outage( false );
		$GLOBALS['cf_test_remote_post_response'] = new \WP_Error( 'http_request_failed', 'timeout' );

		$this->assertTrue( Request::validate( 'token' )->success );
	}

	public function test_validate_returns_captcha_errors_for_api_rejection() {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = [
			'body'     => '{"success":false,"error-codes":["invalid-input-response"]}',
			'response' => [ 'code' => 200 ],
		];

		$result = Request::validate( 'token' );

		$this->assertFalse( $result->success );
		$this->assertSame( [ 'invalid-input-response' ], $result->errors );
		$this->assertSame( 1, Analytics::get_stats()['reasons']['captcha'] );
		$this->assertSame( '', file_get_contents( $this->log_file ) );
	}

	public function test_api_rejection_is_rejected_whatever_the_outage_setting() {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = [
			'body'     => '{"success":false}',
			'response' => [ 'code' => 200 ],
		];

		$this->set_block_on_outage( false );
		$this->assertFalse( Request::validate( 'token' )->success );

		$this->set_block_on_outage( true );
		$this->assertFalse( Request::validate( 'token' )->success );
	}

	public function test_empty_token_is_rejected_without_a_request() {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = new \WP_Error( 'http_request_failed', 'timeout' );

		$result = Request::validate( '', 'test-form' );

		$this->assertFalse( $result->success );
		$this->assertSame( [ 'missing-input-response' ], $result->errors );
		$this->assertSame( [], $GLOBALS['cf_test_remote_post_calls'] );
		$this->assertSame( 1, Analytics::get_stats()['reasons']['captcha'] );
	}

	public function test_empty_token_is_rejected_whatever_the_outage_setting() {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = new \WP_Error( 'http_request_failed', 'timeout' );

		$this->set_block_on_outage( false );
		$this->assertFalse( Request::validate( '  ' )->success );

		$this->set_block_on_outage( true );
		$this->assertFalse( Request::validate( '' )->success );

		$this->assertSame( [], $GLOBALS['cf_test_remote_post_calls'] );
	}

	public function test_validate_post_rejects_a_missing_token_without_a_request() {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = new \WP_Error( 'http_request_failed', 'timeout' );

		$this->assertFalse( Request::validate_post( 'test-form' ) );
		$this->assertSame( [], $GLOBALS['cf_test_remote_post_calls'] );
	}

	public function test_validate_post_rejects_a_token_that_is_no_string() {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = new \WP_Error( 'http_request_failed', 'timeout' );
		$_POST['cf-captcha-response']            = [ 'token' ];

		$this->assertFalse( Request::validate_post( 'test-form' ) );
		$this->assertSame( [], $GLOBALS['cf_test_remote_post_calls'] );
	}

	public function test_validate_post_passes_a_token_on_an_outage_by_default() {
		$this->capture_log();
		$GLOBALS['cf_test_remote_post_response'] = new \WP_Error( 'http_request_failed', 'timeout' );
		$_POST['cf-captcha-response']            = 'token';

		$this->assertTrue( Request::validate_post( 'test-form' ) );
	}

	public function test_honeypot_rejects_before_siteverify_on_an_outage() {
		$this->capture_log();
		cf_test_set_option( 'captchafox_security', [ 'field_honeypot' => '1' ] );
		$_POST[ CaptchaFox::HONEYPOT_NAME ]      = 'i am a bot';
		$GLOBALS['cf_test_remote_post_response'] = new \WP_Error( 'http_request_failed', 'timeout' );

		$result = Request::validate( 'token' );

		$this->assertFalse( $result->success );
		$this->assertSame( [ 'honeypot' ], $result->errors );
		$this->assertSame( [], $GLOBALS['cf_test_remote_post_calls'] );
	}

	public function test_denylist_rejects_before_siteverify_on_an_outage() {
		$this->capture_log();
		cf_test_set_option( 'captchafox_security', [ 'field_denylist' => '203.0.113.10' ] );
		$GLOBALS['cf_test_remote_post_response'] = new \WP_Error( 'http_request_failed', 'timeout' );

		$result = Request::validate( 'token' );

		$this->assertFalse( $result->success );
		$this->assertSame( [ 'ip_denied' ], $result->errors );
		$this->assertSame( [], $GLOBALS['cf_test_remote_post_calls'] );
	}

	public function test_min_time_rejects_before_siteverify_on_an_outage() {
		$this->capture_log();
		cf_test_set_option( 'captchafox_security', [ 'field_min_time' => 60 ] );
		$_POST[ CaptchaFox::TIMESTAMP_NAME ]     = 'forged.token';
		$GLOBALS['cf_test_remote_post_response'] = new \WP_Error( 'http_request_failed', 'timeout' );

		$result = Request::validate( 'token' );

		$this->assertFalse( $result->success );
		$this->assertSame( [ 'min_time' ], $result->errors );
		$this->assertSame( [], $GLOBALS['cf_test_remote_post_calls'] );
	}

	public function test_fluent_forms_rejects_a_token_that_is_no_string() {
		$this->capture_log();
		$element = ( new \ReflectionClass( CaptchaFoxElement::class ) )->newInstanceWithoutConstructor();

		$errors = $element->verify( [], [ 'name' => 'cf-captcha-response' ], [ 'cf-captcha-response' => [ 'token' ] ], [], [] );

		$this->assertNotEmpty( $errors );
		$this->assertSame( [], $GLOBALS['cf_test_remote_post_calls'] );
	}

	public function test_ninja_forms_rejects_a_token_that_is_no_string() {
		$this->capture_log();
		$field = ( new \ReflectionClass( CaptchaFoxField::class ) )->newInstanceWithoutConstructor();

		$this->assertNotEmpty( $field->validate( [ 'value' => [ 'token' ] ], [] ) );
		$this->assertSame( [], $GLOBALS['cf_test_remote_post_calls'] );
	}
}
