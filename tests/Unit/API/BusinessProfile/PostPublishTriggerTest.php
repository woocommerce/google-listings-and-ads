<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\BusinessProfile;

use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\LocalPostService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\LocationService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\PostPublishTrigger;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\PostShareControl;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\SyncOutcome;
use Automattic\WooCommerce\GoogleListingsAndAds\Assets\AssetsHandlerInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\DeleteLocalPost;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\SendLocalPost;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Error;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Class PostPublishTriggerTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\API\BusinessProfile
 */
class PostPublishTriggerTest extends UnitTest {

	/** @var MockObject|LocalPostService $local_post_service */
	protected $local_post_service;

	/** @var MockObject|LocationService $location_service */
	protected $location_service;

	/** @var MockObject|SendLocalPost $send_local_post_job */
	protected $send_local_post_job;

	/** @var MockObject|DeleteLocalPost $delete_local_post_job */
	protected $delete_local_post_job;

	/** @var MockObject|JobRepository $job_repository */
	protected $job_repository;

	/** @var PostPublishTrigger $trigger */
	protected $trigger;

	/** @var bool Whether the stubbed has_empty_summary() reports an empty Summary. */
	protected $summary_is_empty = false;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->local_post_service = $this->createMock( LocalPostService::class );
		// Reads the real sharing toggle rather than a blanket true -- the REST-flow tests below
		// register the trigger for real, so a brand-new post's own wp_after_insert_post fires
		// before its meta is set; a blanket true would treat it as shareable then too, consuming
		// the per-request dedup guard before the test's own scenario even begins.
		$this->local_post_service->method( 'is_shareable' )->willReturnCallback(
			function ( WP_Post $post ) {
				return (bool) get_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
			}
		);
		$this->local_post_service->method( 'get_share_status' )->willReturn(
			[
				'is_shared'  => false,
				'search_url' => '',
			]
		);
		// Nothing to unshare by default -- the dedicated tests below set this up explicitly.
		$this->local_post_service->method( 'should_unshare' )->willReturn( false );
		$this->local_post_service->method( 'has_empty_summary' )->willReturnCallback(
			function () {
				return $this->summary_is_empty;
			}
		);

		// Still needed for register_share_meta()'s own PostShareControl, not for the trigger.
		$this->location_service = $this->createMock( LocationService::class );
		$this->location_service->method( 'get_selected_location' )->willReturn( [ 'title' => 'Jane\'s Bakery' ] );

		$this->send_local_post_job   = $this->createMock( SendLocalPost::class );
		$this->delete_local_post_job = $this->createMock( DeleteLocalPost::class );
		$this->job_repository        = $this->createMock( JobRepository::class );
		// willReturnMap(), not two separate with()/willReturn() stubs -- the latter doesn't
		// combine per-argument, the second call replaces the first regardless of argument.
		$this->job_repository->method( 'get' )->willReturnMap(
			[
				[ SendLocalPost::class, $this->send_local_post_job ],
				[ DeleteLocalPost::class, $this->delete_local_post_job ],
			]
		);

		$this->trigger = new PostPublishTrigger( $this->local_post_service, $this->job_repository );
	}

	public function test_register_hooks_wp_after_insert_post_to_publish_to_business_profile() {
		$this->trigger->register();

		$this->assertSame(
			10,
			has_action( 'wp_after_insert_post', [ $this->trigger, 'publish_to_business_profile' ] )
		);
	}

	public function test_schedules_a_shared_post_on_a_genuine_publish() {
		$post        = $this->create_shared_post();
		$post_before = $this->factory()->post->create_and_get( [ 'post_status' => 'draft' ] );

		$this->local_post_service->expects( $this->once() )->method( 'set_sync_outcome' )->with( $post->ID, SyncOutcome::QUEUED );
		$this->send_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ [ $post->ID ] ] );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @dataProvider data_provider_non_publish_transitions
	 *
	 * @param string $new_status
	 * @param string $old_status
	 */
	public function test_does_not_schedule_on_a_transition_that_is_not_a_genuine_publish( string $new_status, string $old_status ) {
		$post = $this->create_post_with_status( $new_status, [ 'post_type' => 'post' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( $old_status );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @return array
	 */
	public function data_provider_non_publish_transitions(): array {
		return [
			'into draft'              => [ 'draft', 'auto-draft' ],
			'into pending'            => [ 'pending', 'draft' ],
			'into future (scheduled)' => [ 'future', 'draft' ],
			'into private'            => [ 'private', 'draft' ],
		];
	}

	public function test_schedules_a_scheduled_posts_automatic_publish_the_same_way_as_a_manual_publish() {
		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'future' );

		$this->send_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ [ $post->ID ] ] );

		// wp_publish_post(), run by WP-Cron for a scheduled post, fires wp_after_insert_post the
		// same way wp_insert_post() does for a manual publish -- no separate code path to trigger.
		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	public function test_schedules_only_once_even_when_the_hook_fires_more_than_once_for_one_publish_action() {
		$post        = $this->create_shared_post();
		$post_before = $this->factory()->post->create_and_get( [ 'post_status' => 'draft' ] );

		$this->send_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ [ $post->ID ] ] );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * A fresh mock is needed, not a re-stub of setUp()'s shared one -- method()->willReturn()
	 * keeps whichever stub was configured first, same as the is_shareable() tests below.
	 *
	 * @param array $stored_result The stored result `get_stored_result()` returns.
	 *
	 * @return MockObject|LocalPostService
	 */
	private function mock_local_post_service_that_should_unshare( array $stored_result = [] ) {
		$local_post_service = $this->createMock( LocalPostService::class );
		$local_post_service->method( 'should_unshare' )->willReturn( true );
		$local_post_service->method( 'get_stored_result' )->willReturn( $stored_result );

		return $local_post_service;
	}

	public function test_schedules_removal_when_sharing_is_switched_off_on_an_already_shared_post() {
		$result                   = [
			'account_id'     => '111',
			'location_id'    => '222',
			'google_post_id' => '333',
		];
		$this->local_post_service = $this->mock_local_post_service_that_should_unshare( $result );
		$this->trigger            = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_post_with_status( 'publish' );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );
		$this->delete_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ $post->ID, $result ] );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * The editors show the removal as pending, and keep checking its status, while it's queued.
	 */
	public function test_marks_a_scheduled_removal_as_queued() {
		$this->local_post_service = $this->mock_local_post_service_that_should_unshare();
		$this->trigger            = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_post_with_status( 'publish' );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->local_post_service->expects( $this->once() )
			->method( 'set_sync_outcome' )
			->with( $post->ID, SyncOutcome::UNSHARE_QUEUED );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	public function test_does_not_propagate_an_exception_from_scheduling_a_removal_and_reports_it() {
		$this->local_post_service = $this->mock_local_post_service_that_should_unshare();
		$this->trigger            = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_post_with_status( 'publish' );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->delete_local_post_job->method( 'schedule' )->willThrowException( new RuntimeException( 'Error saving action.' ) );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertSame( 1, did_action( 'woocommerce_gla_exception' ) );
	}

	public function test_schedules_removal_only_once_even_when_the_hook_fires_more_than_once_for_one_save() {
		$this->local_post_service = $this->mock_local_post_service_that_should_unshare();
		$this->trigger            = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_post_with_status( 'publish' );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->delete_local_post_job->expects( $this->once() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * Same race `sends_on_save()` already guards against -- the block editor's own follow-up
	 * meta-box-loader request would otherwise schedule a second removal for the same save.
	 */
	public function test_does_not_schedule_removal_during_the_block_editors_follow_up_meta_box_save() {
		$this->local_post_service = $this->mock_local_post_service_that_should_unshare();
		$this->trigger            = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_post_with_status( 'publish' );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->delete_local_post_job->expects( $this->never() )->method( 'schedule' );

		$_GET['meta-box-loader'] = '1';
		try {
			$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
		} finally {
			unset( $_GET['meta-box-loader'] );
		}
	}

	/**
	 * Covers every reason LocalPostService::is_shareable() can say no -- no location connected,
	 * an unsupported post type, or sharing switched off -- since the trigger no longer tells them
	 * apart itself; each has its own direct coverage in LocalPostServiceTest.
	 */
	public function test_does_not_schedule_a_post_that_is_not_shareable() {
		$this->local_post_service = $this->createMock( LocalPostService::class );
		$this->local_post_service->method( 'is_shareable' )->willReturn( false );
		$this->trigger = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_shared_post();
		$post_before = $this->factory()->post->create_and_get( [ 'post_status' => 'draft' ] );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	public function test_does_not_schedule_a_post_that_is_already_shared() {
		$this->local_post_service = $this->createMock( LocalPostService::class );
		$this->local_post_service->method( 'is_shareable' )->willReturn( true );
		$this->local_post_service->method( 'get_share_status' )->willReturn(
			[
				'is_shared'  => true,
				'search_url' => 'https://g.page/r/abc',
			]
		);
		$this->trigger = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_shared_post();
		$post_before = $this->factory()->post->create_and_get( [ 'post_status' => 'draft' ] );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * A status round-trip (unpublish then republish) skips sends_on_save()'s own protection and
	 * reaches handle_publish() directly, the same path a genuine first publish takes. Google
	 * accepting a post without a usable post ID leaves is_shared() false with nothing to show it
	 * was already handled -- without its own check here, this would schedule a duplicate create.
	 */
	public function test_does_not_schedule_a_post_that_already_reached_google_without_a_result() {
		$this->local_post_service = $this->createMock( LocalPostService::class );
		$this->local_post_service->method( 'is_shareable' )->willReturn( true );
		$this->local_post_service->method( 'get_share_status' )->willReturn(
			[
				'is_shared'  => false,
				'search_url' => '',
			]
		);
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => SyncOutcome::SENT_PENDING_VERIFICATION,
				'message' => '',
			]
		);
		$this->trigger = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_shared_post();
		$post_before = $this->factory()->post->create_and_get( [ 'post_status' => 'draft' ] );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @dataProvider data_provider_failure_outcomes
	 *
	 * @param string $outcome
	 */
	public function test_retries_the_schedule_when_a_published_post_is_saved_after_a_failure( string $outcome ) {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => $outcome,
				'message' => '',
			]
		);
		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ [ $post->ID ] ] );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @return array
	 */
	public function data_provider_failure_outcomes(): array {
		return [
			'request failure'      => [ SyncOutcome::REQUEST_FAILURE ],
			'content rejection'    => [ SyncOutcome::CONTENT_REJECTION ],
			'account restriction'  => [ SyncOutcome::ACCOUNT_RESTRICTION ],
			'account disconnected' => [ SyncOutcome::ACCOUNT_DISCONNECTED ],
			'not found'            => [ SyncOutcome::NOT_FOUND ],
			'empty summary'        => [ SyncOutcome::EMPTY_SUMMARY ],
		];
	}

	/**
	 * Google rejects a post with no text, so sharing is skipped rather than attempted -- the post
	 * still publishes, but nothing is sent or scheduled.
	 */
	public function test_does_not_schedule_and_stores_an_empty_summary_outcome_when_the_summary_is_empty() {
		$this->summary_is_empty = true;

		$post        = $this->create_shared_post();
		$post_before = $this->factory()->post->create_and_get( [ 'post_status' => 'draft' ] );

		$this->local_post_service->expects( $this->once() )->method( 'set_sync_outcome' )->with( $post->ID, SyncOutcome::EMPTY_SUMMARY );
		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @dataProvider data_provider_outcomes_that_are_not_retried
	 *
	 * @param string $outcome
	 */
	public function test_does_not_reschedule_when_a_published_post_is_saved_after_an_outcome_that_is_not_a_failure( string $outcome ) {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => $outcome,
				'message' => '',
			]
		);
		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * A post whose removal is pending or failed, with sharing switched back on: staying on Google
	 * is what the merchant wants now, so the removal's outcome no longer applies.
	 *
	 * @dataProvider data_provider_unshare_outcomes
	 *
	 * @param string $outcome
	 */
	public function test_clears_a_removals_outcome_once_sharing_is_back_on( string $outcome ) {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => $outcome,
				'message' => '',
			]
		);
		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->local_post_service->expects( $this->once() )->method( 'clear_sync_outcome' )->with( $post->ID );
		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );
		$this->delete_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @return array
	 */
	public function data_provider_unshare_outcomes(): array {
		return [
			'unshare queued'                        => [ SyncOutcome::UNSHARE_QUEUED ],
			'unshare failure'                       => [ SyncOutcome::UNSHARE_FAILURE ],
			'unshare failure, account disconnected' => [ SyncOutcome::UNSHARE_ACCOUNT_DISCONNECTED ],
		];
	}

	/**
	 * @return array
	 */
	public function data_provider_outcomes_that_are_not_retried(): array {
		return [
			'success'                   => [ SyncOutcome::SUCCESS ],
			'sent pending verification' => [ SyncOutcome::SENT_PENDING_VERIFICATION ],
		];
	}

	public function test_does_not_reschedule_a_queued_post_while_its_send_job_is_still_pending() {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => SyncOutcome::QUEUED,
				'message' => '',
			]
		);
		$this->send_local_post_job->method( 'can_schedule' )->willReturn( false );
		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * The motivating case: the job that was supposed to resolve a queued outcome died or was
	 * cancelled before it could, leaving nothing left to finish the send. Without this, the post
	 * would stay "queued" forever -- no error, no way to retry other than unpublishing.
	 */
	public function test_reschedules_a_queued_post_once_its_send_job_is_no_longer_pending() {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => SyncOutcome::QUEUED,
				'message' => '',
			]
		);
		$this->send_local_post_job->method( 'can_schedule' )->willReturn( true );
		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ [ $post->ID ] ] );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	public function test_schedules_a_published_post_saved_without_any_earlier_send() {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn( null );
		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ [ $post->ID ] ] );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	public function test_does_not_schedule_a_published_post_saved_without_any_earlier_send_once_sharing_is_off() {
		// method()->willReturn() keeps whichever stub was configured first, so a disqualifying
		// is_shareable() needs its own mock rather than re-stubbing setUp()'s shared one.
		$this->local_post_service = $this->createMock( LocalPostService::class );
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn( null );
		$this->local_post_service->method( 'is_shareable' )->willReturn( false );
		$this->trigger = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	public function test_does_not_make_a_first_schedule_during_the_block_editors_follow_up_meta_box_save() {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn( null );
		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$_GET['meta-box-loader'] = '1';
		try {
			$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
		} finally {
			unset( $_GET['meta-box-loader'] );
		}
	}

	public function test_does_not_retry_during_the_block_editors_follow_up_meta_box_save() {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => SyncOutcome::REQUEST_FAILURE,
				'message' => '',
			]
		);
		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$_GET['meta-box-loader'] = '1';
		try {
			$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
		} finally {
			unset( $_GET['meta-box-loader'] );
		}
	}

	/**
	 * @dataProvider data_provider_failure_outcomes
	 *
	 * @param string $outcome
	 */
	public function test_does_not_retry_a_failed_schedule_once_sharing_is_switched_off( string $outcome ) {
		// method()->willReturn() keeps whichever stub was configured first, so a disqualifying
		// is_shareable() needs its own mock rather than re-stubbing setUp()'s shared one.
		$this->local_post_service = $this->createMock( LocalPostService::class );
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => $outcome,
				'message' => '',
			]
		);
		$this->local_post_service->method( 'is_shareable' )->willReturn( false );
		$this->trigger = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @dataProvider data_provider_failure_outcomes
	 *
	 * @param string $outcome
	 */
	public function test_clears_a_failure_once_sharing_is_switched_off( string $outcome ) {
		// method()->willReturn() keeps whichever stub was configured first, so a disqualifying
		// is_shareable() needs its own mock rather than re-stubbing setUp()'s shared one.
		$this->local_post_service = $this->createMock( LocalPostService::class );
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => $outcome,
				'message' => '',
			]
		);
		$this->local_post_service->method( 'is_shareable' )->willReturn( false );
		$this->trigger = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post        = $this->create_shared_post();
		$post_before = $this->create_post_with_status( 'publish' );

		$this->local_post_service->expects( $this->once() )->method( 'clear_sync_outcome' )->with( $post->ID );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @dataProvider data_provider_failure_outcomes
	 *
	 * @param string $outcome
	 */
	public function test_clears_a_failure_when_a_post_is_saved_without_being_published( string $outcome ) {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => $outcome,
				'message' => '',
			]
		);
		$post = $this->create_post_with_status( 'future', [ 'post_type' => 'post' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->local_post_service->expects( $this->once() )->method( 'clear_sync_outcome' )->with( $post->ID );
		$this->local_post_service->expects( $this->never() )->method( 'set_sync_outcome' );
		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	public function test_ignores_a_revision_saved_alongside_its_post() {
		$post_id     = $this->factory()->post->create( [ 'post_status' => 'publish' ] );
		$revision_id = $this->factory()->post->create(
			[
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_parent' => $post_id,
			]
		);
		$revision    = get_post( $revision_id );

		$this->local_post_service->expects( $this->never() )->method( 'get_sync_outcome' );
		$this->local_post_service->expects( $this->never() )->method( 'clear_sync_outcome' );
		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $revision_id, $revision, false, null );
	}

	/**
	 * @dataProvider data_provider_outcomes_that_are_not_failures
	 *
	 * @param string $outcome
	 */
	public function test_keeps_an_outcome_that_is_not_a_failure_when_a_post_is_saved_without_being_published( string $outcome ) {
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => $outcome,
				'message' => '',
			]
		);
		$post        = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->local_post_service->expects( $this->never() )->method( 'clear_sync_outcome' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @return array
	 */
	public function data_provider_outcomes_that_are_not_failures(): array {
		return [
			'queued'                                => [ SyncOutcome::QUEUED ],
			'success'                               => [ SyncOutcome::SUCCESS ],
			'sent pending verification'             => [ SyncOutcome::SENT_PENDING_VERIFICATION ],
			'sent location restricted'              => [ SyncOutcome::SENT_LOCATION_RESTRICTED ],
			'unshare queued'                        => [ SyncOutcome::UNSHARE_QUEUED ],
			'unshare failure'                       => [ SyncOutcome::UNSHARE_FAILURE ],
			'unshare failure, account disconnected' => [ SyncOutcome::UNSHARE_ACCOUNT_DISCONNECTED ],
		];
	}

	/**
	 * A published post given a future date is saved as scheduled, so the save sends nothing and
	 * the empty Summary failure from its earlier publish no longer applies.
	 */
	public function test_a_rest_update_that_schedules_a_published_post_clears_its_empty_summary_failure() {
		$this->register_share_meta();
		$this->login_as_administrator();
		$post_id = $this->factory()->post->create( [ 'post_status' => 'publish' ] );
		update_post_meta( $post_id, PostShareControl::SHARE_META_KEY, true );
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => SyncOutcome::EMPTY_SUMMARY,
				'message' => '',
			]
		);
		// Registered only now, so creating the post above doesn't run the trigger.
		$this->trigger->register();

		$this->local_post_service->expects( $this->once() )->method( 'clear_sync_outcome' )->with( $post_id );
		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$request = new WP_REST_Request( 'POST', "/wp/v2/posts/{$post_id}" );
		$request->set_body_params(
			[
				'status' => 'publish',
				'date'   => gmdate( 'Y-m-d\TH:i:s', time() + DAY_IN_SECONDS ),
			]
		);
		rest_do_request( $request );

		$this->assertSame( 'future', get_post_status( $post_id ) );
	}

	public function test_a_rest_update_retries_a_failed_schedule_once() {
		$this->trigger->register();
		$this->register_share_meta();
		$this->login_as_administrator();
		$post_id = $this->factory()->post->create( [ 'post_status' => 'publish' ] );
		update_post_meta( $post_id, PostShareControl::SHARE_META_KEY, true );
		$this->local_post_service->method( 'get_sync_outcome' )->willReturn(
			[
				'outcome' => SyncOutcome::CONTENT_REJECTION,
				'message' => '',
			]
		);

		$this->send_local_post_job->expects( $this->once() )->method( 'schedule' );

		$request = new WP_REST_Request( 'POST', "/wp/v2/posts/{$post_id}" );
		$request->set_body_params( [ 'title' => 'Edited title' ] );
		rest_do_request( $request );
	}

	public function test_does_not_propagate_an_exception_from_scheduling_and_reports_it() {
		$post        = $this->create_shared_post();
		$post_before = $this->factory()->post->create_and_get( [ 'post_status' => 'draft' ] );
		$exception   = new RuntimeException( 'Error saving action.' );

		$this->send_local_post_job->method( 'schedule' )->willThrowException( $exception );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertSame( 1, did_action( 'woocommerce_gla_exception' ) );
	}

	public function test_does_not_propagate_an_error_from_scheduling_and_reports_it_by_message() {
		$post        = $this->create_shared_post();
		$post_before = $this->factory()->post->create_and_get( [ 'post_status' => 'draft' ] );

		$this->send_local_post_job->method( 'schedule' )->willThrowException( new Error( 'Scheduler unavailable.' ) );

		$messages = [];
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( &$messages ) {
				$messages[] = $message;
			}
		);

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertSame( [ 'Scheduler unavailable.' ], $messages );
	}

	public function test_publishing_a_shared_post_succeeds_without_waiting_on_google() {
		$this->trigger->register();
		$this->register_share_meta();
		$this->login_as_administrator();
		$post_id = $this->factory()->post->create( [ 'post_status' => 'draft' ] );
		update_post_meta( $post_id, PostShareControl::SHARE_META_KEY, true );

		$request = new WP_REST_Request( 'POST', "/wp/v2/posts/{$post_id}" );
		$request->set_body_params( [ 'status' => 'publish' ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	public function test_schedules_a_post_whose_sharing_toggle_is_saved_in_the_same_rest_request_as_the_publish() {
		$this->trigger->register();
		$this->register_share_meta();
		$this->login_as_administrator();
		$post_id = $this->factory()->post->create( [ 'post_status' => 'draft' ] );

		$this->send_local_post_job->expects( $this->once() )->method( 'schedule' );

		// The block editor's own save shape -- status and meta in one REST request -- is what
		// actually exercises the fix; wp_update_post()'s meta_input writes too early to catch it.
		$request = new WP_REST_Request( 'POST', "/wp/v2/posts/{$post_id}" );
		$request->set_body_params(
			[
				'status' => 'publish',
				'meta'   => [ PostShareControl::SHARE_META_KEY => true ],
			]
		);
		rest_do_request( $request );
	}

	/**
	 * A fresh mock with a stored result and last outcome, for the unpublish tests -- see
	 * mock_local_post_service_that_should_unshare() for why a fresh mock is needed.
	 *
	 * @param array      $stored_result The stored result `get_stored_result()` returns.
	 * @param array|null $last_outcome  The outcome `get_sync_outcome()` returns.
	 *
	 * @return MockObject|LocalPostService
	 */
	private function mock_local_post_service_with_stored_result( array $stored_result, ?array $last_outcome = null ) {
		$local_post_service = $this->createMock( LocalPostService::class );
		$local_post_service->method( 'get_stored_result' )->willReturn( $stored_result );
		$local_post_service->method( 'get_sync_outcome' )->willReturn( $last_outcome );

		return $local_post_service;
	}

	/**
	 * Use a trigger whose service reports a complete stored result -- a post that's live on
	 * Google -- and the given last outcome.
	 *
	 * @param array|null $last_outcome
	 */
	private function use_trigger_for_a_post_live_on_google( ?array $last_outcome = null ): void {
		$this->local_post_service = $this->mock_local_post_service_with_stored_result( $this->complete_result(), $last_outcome );
		$this->trigger            = new PostPublishTrigger( $this->local_post_service, $this->job_repository );
	}

	/**
	 * @return array
	 */
	private function complete_result(): array {
		return [
			'account_id'     => '111',
			'location_id'    => '222',
			'google_post_id' => '333',
		];
	}

	/**
	 * @dataProvider data_provider_statuses_that_are_not_public
	 *
	 * @param string $status
	 */
	public function test_schedules_removal_when_a_post_live_on_google_is_unpublished( string $status ) {
		$this->use_trigger_for_a_post_live_on_google();

		$post = $this->create_post_with_status( $status, [ 'post_type' => 'post' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->local_post_service->expects( $this->once() )
			->method( 'set_sync_outcome' )
			->with( $post->ID, SyncOutcome::UNSHARE_QUEUED );
		$this->delete_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ $post->ID, $this->complete_result() ] );
		$this->send_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * @return array
	 */
	public function data_provider_statuses_that_are_not_public(): array {
		return [
			'draft'              => [ 'draft' ],
			'pending'            => [ 'pending' ],
			'private'            => [ 'private' ],
			'future (scheduled)' => [ 'future' ],
		];
	}

	/**
	 * Publishing the post again mustn't share it until the merchant switches sharing back on.
	 */
	public function test_switches_sharing_off_when_a_post_live_on_google_is_unpublished() {
		$this->use_trigger_for_a_post_live_on_google();

		$post = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertFalse( (bool) get_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true ) );
	}

	/**
	 * PostDeleteTrigger schedules a trashed post's removal itself.
	 */
	public function test_does_not_schedule_removal_when_a_post_live_on_google_is_trashed() {
		$this->use_trigger_for_a_post_live_on_google();

		$post = $this->create_post_with_status( 'trash', [ 'post_type' => 'post' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->local_post_service->expects( $this->never() )->method( 'set_sync_outcome' );
		$this->delete_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertTrue( (bool) get_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true ) );
	}

	public function test_does_not_schedule_removal_when_a_post_never_shared_is_unpublished() {
		$this->local_post_service = $this->mock_local_post_service_with_stored_result( [] );
		$this->trigger            = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$post = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->local_post_service->expects( $this->never() )->method( 'set_sync_outcome' );
		$this->delete_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertTrue( (bool) get_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true ) );
	}

	public function test_does_not_schedule_removal_for_an_unpublished_post_of_an_unsupported_post_type() {
		$this->use_trigger_for_a_post_live_on_google();

		$post = $this->create_post_with_status( 'draft', [ 'post_type' => 'page' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( 'publish', [ 'post_type' => 'page' ] );

		$this->delete_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertTrue( (bool) get_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true ) );
	}

	/**
	 * Saving a draft whose removal is pending or failed retries the removal, the way the failure
	 * message tells the merchant to, but keeps the sharing toggle as the merchant left it.
	 *
	 * @dataProvider data_provider_unshare_outcomes
	 *
	 * @param string $outcome
	 */
	public function test_saving_an_unpublished_post_retries_its_pending_or_failed_removal( string $outcome ) {
		$this->use_trigger_for_a_post_live_on_google(
			[
				'outcome' => $outcome,
				'message' => '',
			]
		);

		$post = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( 'draft' );

		$this->local_post_service->expects( $this->once() )
			->method( 'set_sync_outcome' )
			->with( $post->ID, SyncOutcome::UNSHARE_QUEUED );
		$this->delete_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ $post->ID, $this->complete_result() ] );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertTrue( (bool) get_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true ) );
	}

	/**
	 * A post restored from the trash comes back as a draft with its last outcome cleared, even
	 * when its removal failed and it's still on Google -- restoring it must not remove it again.
	 */
	public function test_does_not_schedule_removal_for_a_draft_saved_without_a_pending_removal() {
		$this->use_trigger_for_a_post_live_on_google();

		$post = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( 'trash' );

		$this->local_post_service->expects( $this->never() )->method( 'set_sync_outcome' );
		$this->delete_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertTrue( (bool) get_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true ) );
	}

	public function test_does_not_schedule_removal_for_a_draft_inserted_without_an_earlier_version() {
		$this->use_trigger_for_a_post_live_on_google();

		$post = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );

		$this->delete_local_post_job->expects( $this->never() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, false, null );
	}

	/**
	 * A failed send isn't a removal: saving the draft clears it, as before, and removes nothing.
	 */
	public function test_does_not_schedule_removal_for_a_draft_saved_after_a_failed_send() {
		$this->use_trigger_for_a_post_live_on_google(
			[
				'outcome' => SyncOutcome::REQUEST_FAILURE,
				'message' => '',
			]
		);

		$post        = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		$post_before = $this->create_post_with_status( 'draft' );

		$this->delete_local_post_job->expects( $this->never() )->method( 'schedule' );
		$this->local_post_service->expects( $this->once() )->method( 'clear_sync_outcome' )->with( $post->ID );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	public function test_does_not_schedule_removal_of_an_unpublished_post_during_the_block_editors_follow_up_meta_box_save() {
		$this->use_trigger_for_a_post_live_on_google();

		$post = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->delete_local_post_job->expects( $this->never() )->method( 'schedule' );

		$_GET['meta-box-loader'] = '1';
		try {
			$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
		} finally {
			unset( $_GET['meta-box-loader'] );
		}

		$this->assertTrue( (bool) get_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true ) );
	}

	public function test_schedules_removal_of_an_unpublished_post_only_once_even_when_the_hook_fires_more_than_once() {
		$this->use_trigger_for_a_post_live_on_google();

		$post        = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->delete_local_post_job->expects( $this->once() )->method( 'schedule' );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );
	}

	/**
	 * WP-CLI or another plugin can publish a post and unpublish it again within one request --
	 * the publish's own guard mustn't stop the removal from being scheduled.
	 */
	public function test_schedules_removal_of_a_post_unpublished_in_the_same_request_it_was_published_in() {
		// The publish genuinely schedules a send, so it takes the publish's own per-request guard.
		$this->local_post_service = $this->createMock( LocalPostService::class );
		$this->local_post_service->method( 'is_shareable' )->willReturn( true );
		$this->local_post_service->method( 'get_share_status' )->willReturn(
			[
				'is_shared'  => false,
				'search_url' => '',
			]
		);
		$this->local_post_service->method( 'get_stored_result' )->willReturn( $this->complete_result() );
		$this->trigger = new PostPublishTrigger( $this->local_post_service, $this->job_repository );

		$published = $this->create_post_with_status( 'publish', [ 'post_type' => 'post' ] );
		update_post_meta( $published->ID, PostShareControl::SHARE_META_KEY, true );

		$this->send_local_post_job->expects( $this->once() )->method( 'schedule' );
		$this->trigger->publish_to_business_profile( $published->ID, $published, true, $this->create_post_with_status( 'draft' ) );

		$this->delete_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ $published->ID, $this->complete_result() ] );

		$unpublished              = clone $published;
		$unpublished->post_status = 'draft';
		$this->trigger->publish_to_business_profile( $published->ID, $unpublished, true, $published );
	}

	public function test_does_not_propagate_an_exception_from_scheduling_an_unpublished_posts_removal_and_reports_it() {
		$this->use_trigger_for_a_post_live_on_google();

		$post        = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->delete_local_post_job->method( 'schedule' )->willThrowException( new RuntimeException( 'Error saving action.' ) );

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertSame( 1, did_action( 'woocommerce_gla_exception' ) );
	}

	public function test_does_not_propagate_an_error_from_scheduling_an_unpublished_posts_removal_and_reports_it_by_message() {
		$this->use_trigger_for_a_post_live_on_google();

		$post        = $this->create_post_with_status( 'draft', [ 'post_type' => 'post' ] );
		$post_before = $this->create_post_with_status( 'publish' );

		$this->delete_local_post_job->method( 'schedule' )->willThrowException( new Error( 'Scheduler unavailable.' ) );

		$messages = [];
		add_action(
			'woocommerce_gla_error',
			function ( $message ) use ( &$messages ) {
				$messages[] = $message;
			}
		);

		$this->trigger->publish_to_business_profile( $post->ID, $post, true, $post_before );

		$this->assertSame( [ 'Scheduler unavailable.' ], $messages );
	}

	/**
	 * The block editor's "Switch to draft" is a REST update; its response must already show
	 * sharing switched off, so the editor doesn't keep showing the toggle on.
	 */
	public function test_a_rest_switch_to_draft_schedules_removal_and_returns_sharing_switched_off() {
		$this->use_trigger_for_a_post_live_on_google();
		$this->trigger->register();
		$this->register_share_meta();
		$this->login_as_administrator();
		$post_id = $this->factory()->post->create( [ 'post_status' => 'publish' ] );
		update_post_meta( $post_id, PostShareControl::SHARE_META_KEY, true );

		$this->delete_local_post_job->expects( $this->once() )->method( 'schedule' )->with( [ $post_id, $this->complete_result() ] );

		$request = new WP_REST_Request( 'POST', "/wp/v2/posts/{$post_id}" );
		$request->set_param( 'context', 'edit' );
		$request->set_body_params( [ 'status' => 'draft' ] );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
		$this->assertFalse( $response->get_data()['meta'][ PostShareControl::SHARE_META_KEY ] );
	}

	/**
	 * Register the share meta's REST schema, as PostShareControl does on `init`, so a REST
	 * request can write it.
	 */
	private function register_share_meta(): void {
		( new PostShareControl(
			$this->createMock( AssetsHandlerInterface::class ),
			$this->local_post_service,
			$this->location_service,
			$this->createMock( OptionsInterface::class )
		) )->register_post_meta();
	}

	/**
	 * Create a post of a supported type with the sharing toggle switched on.
	 *
	 * @return WP_Post
	 */
	private function create_shared_post(): WP_Post {
		$post = $this->factory()->post->create_and_get(
			[
				'post_type'   => 'post',
				'post_status' => 'publish',
			]
		);
		update_post_meta( $post->ID, PostShareControl::SHARE_META_KEY, true );

		return $post;
	}

	/**
	 * Create a post with a given status. A `future` status needs a future `post_date`, or
	 * wp_insert_post() silently publishes it immediately instead.
	 *
	 * @param string $status
	 * @param array  $args Additional factory args.
	 *
	 * @return WP_Post
	 */
	private function create_post_with_status( string $status, array $args = [] ): WP_Post {
		if ( 'future' === $status ) {
			$args['post_date'] = gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS );
		}

		return $this->factory()->post->create_and_get( array_merge( [ 'post_status' => $status ], $args ) );
	}
}
