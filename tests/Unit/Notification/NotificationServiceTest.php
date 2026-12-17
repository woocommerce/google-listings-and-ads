<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Notification;

use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\RefreshNotificationEvaluators;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\CachedNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\ClearableNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\CampaignNoSalesEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\PaidOrdersEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\ReadyButNoSalesEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\SalesNotGrowingEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationCacheKeys;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationService;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationSnoozeDurations;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\ResettableNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\SiteScopedNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\SuppressibleNotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\Options;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Automattic\WooCommerce\GoogleListingsAndAds\Tests\Framework\UnitTest;
use Automattic\WooCommerce\GoogleListingsAndAds\Vendor\League\Container\Container;
use Exception;
use PHPUnit\Framework\MockObject\MockObject;

defined( 'ABSPATH' ) || exit;

/**
 * Class NotificationServiceTest
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Unit\Notification
 */
class NotificationServiceTest extends UnitTest {

	/** @var MockObject|Container $container */
	protected $container;

	/** @var MockObject|RefreshNotificationEvaluators $refresh_job */
	protected $refresh_job;

	/** @var NotificationService $service */
	protected $service;

	/**
	 * Runs before each test is executed.
	 */
	public function setUp(): void {
		parent::setUp();

		$this->login_as_administrator();

		$this->container = $this->createMock( Container::class );

		$options = new Options();
		$options->set_wp_proxy_object( new WP() );

		$this->refresh_job = $this->createMock( RefreshNotificationEvaluators::class );
		$job_repository    = $this->createMock( JobRepository::class );
		$job_repository->method( 'get' )
			->with( RefreshNotificationEvaluators::class )
			->willReturn( $this->refresh_job );

		$this->service = new NotificationService( new WP(), $job_repository );
		$this->service->set_container( $this->container );
		$this->service->set_options_object( $options );
	}

	public function test_returns_ids_in_priority_order() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-c', 30, true ),
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_evaluator( 'notification-b', 20, true ),
			]
		);

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-a', 'notification-b', 'notification-c' ], $ids );
	}

	public function test_excludes_notifications_that_should_not_show() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_evaluator( 'notification-b', 20, false ),
			]
		);

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-a' ], $ids );
	}

	public function test_evaluator_exception_skips_notification_and_logs_it() {
		$exception = new Exception( 'connection dropped' );
		$failing   = $this->createMock( NotificationEvaluatorInterface::class );
		$failing->method( 'get_id' )->willReturn( 'notification-b' );
		$failing->method( 'get_priority' )->willReturn( 20 );
		$failing->method( 'should_show' )->willThrowException( $exception );

		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$failing,
				$this->create_mocked_evaluator( 'notification-c', 30, true ),
			]
		);

		$logged = null;
		add_action(
			'woocommerce_gla_exception',
			function ( $e ) use ( &$logged ) {
				$logged = $e;
			}
		);

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-a', 'notification-c' ], $ids );
		$this->assertSame( $exception, $logged );
	}

	public function test_triggered_at_is_set_on_first_trigger_and_unchanged_afterwards() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
			]
		);

		$first  = $this->service->get_notifications();
		$second = $this->service->get_notifications();

		$this->assertNotEmpty( $first[0]['triggered_at'] );
		$this->assertIsInt( $first[0]['triggered_at'] );
		$this->assertEquals( $first[0]['triggered_at'], $second[0]['triggered_at'] );
	}

	public function test_dismissed_notification_absent_from_all_future_results() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_evaluator( 'notification-b', 20, true ),
			]
		);

		$this->service->dismiss( 'notification-a' );

		$first_ids  = wp_list_pluck( $this->service->get_notifications(), 'id' );
		$second_ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-b' ], $first_ids );
		$this->assertEquals( [ 'notification-b' ], $second_ids );
	}

	public function test_dismissing_one_id_does_not_affect_another() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_evaluator( 'notification-b', 20, true ),
			]
		);

		// Record a trigger for both notifications first.
		$initial      = $this->service->get_notifications();
		$triggered_at = wp_list_pluck( $initial, 'triggered_at', 'id' );

		$this->service->dismiss( 'notification-a' );

		$remaining = $this->service->get_notifications();

		$this->assertCount( 1, $remaining );
		$this->assertEquals( 'notification-b', $remaining[0]['id'] );
		$this->assertEquals( $triggered_at['notification-b'], $remaining[0]['triggered_at'] );
	}

	public function test_non_manage_woocommerce_user_returns_empty_array() {
		wp_set_current_user( 0 );

		$this->assertEquals( [], $this->service->get_notifications() );
	}

	public function test_returns_empty_array_when_no_evaluators_are_registered() {
		$this->container->method( 'has' )
			->with( NotificationEvaluatorInterface::class )
			->willReturn( false );

		$this->assertEquals( [], $this->service->get_notifications() );
	}

	public function test_has_returns_true_for_registered_evaluator_id() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
			]
		);

		$this->assertTrue( $this->service->has( 'notification-a' ) );
	}

	public function test_has_returns_false_for_unknown_id() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
			]
		);

		$this->assertFalse( $this->service->has( 'unknown-id' ) );
	}

	public function test_dismiss_unknown_id_does_not_persist_state() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
			]
		);

		$this->service->dismiss( 'unknown-id' );

		$state = get_user_meta( get_current_user_id(), 'gla_notifications_state', true );

		$this->assertFalse( isset( $state['unknown-id'] ) );
	}

	public function test_login_scoped_dismissal_stays_hidden_until_next_login() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true, NotificationSnoozeDurations::UNTIL_NEXT_LOGIN ),
			]
		);

		$this->service->get_notifications();
		$this->service->dismiss( 'notification-a' );

		$this->assertEquals( [], $this->service->get_notifications() );
	}

	public function test_login_scoped_dismissal_reappears_after_login() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true, NotificationSnoozeDurations::UNTIL_NEXT_LOGIN ),
			]
		);

		$this->service->get_notifications();
		$this->service->dismiss( 'notification-a' );

		$user = get_user_by( 'id', get_current_user_id() );
		$this->service->clear_login_scoped_dismissals( $user->user_login, $user );

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-a' ], $ids );
	}

	public function test_login_scoped_dismissal_clear_tolerates_missing_user_arg() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true, NotificationSnoozeDurations::UNTIL_NEXT_LOGIN ),
			]
		);

		$this->service->get_notifications();
		$this->service->dismiss( 'notification-a' );

		// Some plugins/login flows fire `wp_login` with only the username.
		$this->service->clear_login_scoped_dismissals( 'some_user_login' );

		$this->assertEquals( [], $this->service->get_notifications() );
	}

	public function test_login_scoped_clear_does_not_affect_permanent_dismissals() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_evaluator( 'notification-b', 20, true, NotificationSnoozeDurations::UNTIL_NEXT_LOGIN ),
			]
		);

		$this->service->get_notifications();
		$this->service->dismiss( 'notification-a' );
		$this->service->dismiss( 'notification-b' );

		$user = get_user_by( 'id', get_current_user_id() );
		$this->service->clear_login_scoped_dismissals( $user->user_login, $user );

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-b' ], $ids );
	}

	public function test_time_based_snooze_hides_until_duration_expires() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true, HOUR_IN_SECONDS ),
			]
		);

		$this->service->get_notifications();
		$this->service->dismiss( 'notification-a' );

		$this->assertEquals( [], $this->service->get_notifications() );

		$state                                    = get_user_meta( get_current_user_id(), 'gla_notifications_state', true );
		$state['notification-a']['snoozed_until'] = time() - 1;

		update_user_meta( get_current_user_id(), 'gla_notifications_state', $state );

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-a' ], $ids );
	}

	public function test_permanent_user_scoped_dismissal_does_not_hide_notification_from_another_user() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true, null ),
			]
		);

		$this->service->get_notifications();
		$this->service->dismiss( 'notification-a' );

		$this->assertEquals( [], $this->service->get_notifications() );

		$second_admin_id = $this->factory->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $second_admin_id );

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-a' ], $ids );
	}

	public function test_site_scoped_notification_persists_state_in_site_option() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'paid-orders', 10, true, null, true ),
			]
		);

		$this->service->get_notifications();

		$site_state = get_option( 'gla_' . OptionsInterface::NOTIFICATIONS_SITE_STATE, [] );
		$user_state = get_user_meta( get_current_user_id(), 'gla_notifications_state', true );

		$this->assertNotEmpty( $site_state['paid-orders']['triggered_at'] );
		$this->assertFalse( isset( $user_state['paid-orders'] ) );
	}

	public function test_site_scoped_dismiss_is_shared_across_users() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'paid-orders', 10, true, null, true ),
			]
		);

		$this->service->get_notifications();
		$this->service->dismiss( 'paid-orders' );

		$second_admin_id = $this->factory->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $second_admin_id );

		$this->assertEquals( [], $this->service->get_notifications() );
	}

	public function test_reset_shows_a_dismissed_notification_again_for_every_user() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
			]
		);

		$first_admin_id = get_current_user_id();
		$this->service->get_notifications();
		$this->service->dismiss( 'notification-a' );

		$second_admin_id = $this->factory->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $second_admin_id );
		$this->service->get_notifications();
		$this->service->dismiss( 'notification-a' );

		$this->service->reset( 'notification-a' );

		$this->assertEquals( [ 'notification-a' ], wp_list_pluck( $this->service->get_notifications(), 'id' ) );

		wp_set_current_user( $first_admin_id );
		$this->assertEquals( [ 'notification-a' ], wp_list_pluck( $this->service->get_notifications(), 'id' ) );
	}

	public function test_reset_records_a_new_trigger_time() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
			]
		);

		$this->service->get_notifications();

		$state                                   = get_user_meta( get_current_user_id(), 'gla_notifications_state', true );
		$state['notification-a']['triggered_at'] = 1;
		update_user_meta( get_current_user_id(), 'gla_notifications_state', $state );

		$this->service->reset( 'notification-a' );

		$this->assertGreaterThan( 1, $this->service->get_notifications()[0]['triggered_at'] );
	}

	public function test_reset_leaves_other_notifications_dismissed() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_evaluator( 'notification-b', 20, true ),
			]
		);

		$this->service->dismiss( 'notification-a' );
		$this->service->dismiss( 'notification-b' );

		$this->service->reset( 'notification-a' );

		$this->assertEquals( [ 'notification-a' ], wp_list_pluck( $this->service->get_notifications(), 'id' ) );
	}

	public function test_reset_shows_a_dismissed_site_scoped_notification_again() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'paid-orders', 10, true, null, true ),
			]
		);

		$this->service->get_notifications();
		$this->service->dismiss( 'paid-orders' );

		$this->service->reset( 'paid-orders' );

		$this->assertEquals( [ 'paid-orders' ], wp_list_pluck( $this->service->get_notifications(), 'id' ) );
	}

	public function test_register_resets_a_resettable_notification_when_its_reset_hook_fires() {
		$resettable = $this->createMock( ResettableNotificationEvaluatorInterface::class );
		$resettable->method( 'get_id' )->willReturn( 'notification-a' );
		$resettable->method( 'get_priority' )->willReturn( 10 );
		$resettable->method( 'should_show' )->willReturn( true );
		$resettable->method( 'get_snooze_duration' )->willReturn( null );
		$resettable->method( 'get_reset_hooks' )->willReturn( [ 'gla_test_condition_cleared' ] );

		$this->set_evaluators(
			[
				$resettable,
				$this->create_mocked_evaluator( 'notification-b', 20, true ),
			]
		);

		$this->service->register();
		$this->service->dismiss( 'notification-a' );
		$this->service->dismiss( 'notification-b' );

		do_action( 'gla_test_condition_cleared' );

		$this->assertEquals( [ 'notification-a' ], wp_list_pluck( $this->service->get_notifications(), 'id' ) );
	}

	public function test_reset_unknown_id_does_not_change_stored_state() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
			]
		);

		$this->service->dismiss( 'notification-a' );
		$before = get_user_meta( get_current_user_id(), 'gla_notifications_state', true );

		$this->service->reset( 'unknown' );

		$this->assertSame( $before, get_user_meta( get_current_user_id(), 'gla_notifications_state', true ) );
	}

	public function test_triggered_at_is_set_once_for_site_scoped_notifications() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'paid-orders', 10, true, null, true ),
			]
		);

		$first  = $this->service->get_notifications();
		$second = $this->service->get_notifications();

		$this->assertNotEmpty( $first[0]['triggered_at'] );
		$this->assertEquals( $first[0]['triggered_at'], $second[0]['triggered_at'] );
	}

	public function test_stale_cached_evaluator_schedules_one_refresh() {
		$this->set_evaluators(
			[
				$this->create_mocked_cached_evaluator( 'notification-a', 10, false, true ),
				$this->create_mocked_cached_evaluator( 'notification-b', 20, true, true ),
			]
		);

		$this->refresh_job->expects( $this->once() )->method( 'schedule' );

		$this->assertSame( [ 'notification-b' ], wp_list_pluck( $this->service->get_notifications(), 'id' ) );
	}

	public function test_fresh_cached_evaluators_do_not_schedule_a_refresh() {
		$this->set_evaluators(
			[
				$this->create_mocked_cached_evaluator( 'notification-a', 10, true, false ),
				$this->create_mocked_evaluator( 'notification-b', 20, true ),
			]
		);

		$this->refresh_job->expects( $this->never() )->method( 'schedule' );

		$this->service->get_notifications();
	}

	public function test_dismissed_stale_evaluator_does_not_schedule_a_refresh() {
		$this->set_evaluators( [ $this->create_mocked_cached_evaluator( 'notification-a', 10, true, true ) ] );

		$this->service->dismiss( 'notification-a' );

		$this->refresh_job->expects( $this->never() )->method( 'schedule' );

		$this->assertSame( [], $this->service->get_notifications() );
	}

	public function test_suppressed_notification_is_hidden_while_suppressing_condition_is_met() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
				$this->create_mocked_evaluator( 'notification-c', 30, true ),
			]
		);

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-a', 'notification-c' ], $ids );
	}

	public function test_suppressed_notification_shows_when_suppressing_condition_is_not_met() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, false ),
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
			]
		);

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-b' ], $ids );
	}

	public function test_suppressed_notification_shows_when_suppressing_id_is_not_registered() {
		$this->set_evaluators(
			[
				$this->create_mocked_suppressible_evaluator( 'notification-a', 10, true, [ 'notification-unknown' ] ),
			]
		);

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-a' ], $ids );
	}

	public function test_suppressed_notification_stays_hidden_while_suppressing_notification_is_dismissed() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true, HOUR_IN_SECONDS ),
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
			]
		);

		$this->service->dismiss( 'notification-a' );

		$this->assertSame( [], $this->service->get_notifications() );
	}

	public function test_dismissed_evaluator_is_not_checked_when_it_hides_nothing() {
		$dismissed = $this->create_unchecked_evaluator( 'notification-a', 10 );

		$this->set_evaluators(
			[
				$dismissed,
				$this->create_mocked_evaluator( 'notification-b', 20, true ),
			]
		);

		$this->service->dismiss( 'notification-a' );

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-b' ], $ids );
	}

	public function test_dismissed_suppressing_evaluator_is_not_checked_when_the_hidden_notification_would_not_show() {
		$dismissed = $this->create_unchecked_evaluator( 'notification-a', 10 );

		$this->set_evaluators(
			[
				$dismissed,
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, false, [ 'notification-a' ] ),
			]
		);

		$this->service->dismiss( 'notification-a' );

		$this->assertSame( [], $this->service->get_notifications() );
	}

	public function test_suppressed_notification_is_hidden_by_a_later_notification() {
		$this->set_evaluators(
			[
				$this->create_mocked_suppressible_evaluator( 'notification-a', 10, true, [ 'notification-c' ] ),
				$this->create_mocked_evaluator( 'notification-b', 20, true ),
				$this->create_mocked_evaluator( 'notification-c', 30, true ),
			]
		);

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-b', 'notification-c' ], $ids );
	}

	public function test_hidden_notification_still_hides_others() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
				$this->create_mocked_suppressible_evaluator( 'notification-c', 30, true, [ 'notification-b' ] ),
			]
		);

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-a' ], $ids );
	}

	public function test_suppressed_notification_records_no_trigger_time() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
			]
		);

		$this->service->get_notifications();

		$state = get_user_meta( get_current_user_id(), 'gla_notifications_state', true );

		$this->assertArrayHasKey( 'notification-a', $state );
		$this->assertArrayNotHasKey( 'notification-b', $state );
	}

	public function test_suppressed_notification_shows_as_new_once_nothing_hides_it() {
		$hiding_condition_met = true;

		$hiding = $this->createMock( NotificationEvaluatorInterface::class );
		$hiding->method( 'get_id' )->willReturn( 'notification-a' );
		$hiding->method( 'get_priority' )->willReturn( 10 );
		$hiding->method( 'get_snooze_duration' )->willReturn( null );
		$hiding->method( 'should_show' )->willReturnCallback(
			function () use ( &$hiding_condition_met ): bool {
				return $hiding_condition_met;
			}
		);

		$this->set_evaluators(
			[
				$hiding,
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
			]
		);

		// notification-b showed a day ago, before notification-a's condition was met.
		$shown_at = time() - DAY_IN_SECONDS;
		update_user_meta( get_current_user_id(), 'gla_notifications_state', [ 'notification-b' => [ 'triggered_at' => $shown_at ] ] );

		$this->service->get_notifications();

		$state = get_user_meta( get_current_user_id(), 'gla_notifications_state', true );
		$this->assertArrayNotHasKey( 'notification-b', $state );

		$hiding_condition_met = false;
		$notifications        = $this->service->get_notifications();

		$this->assertSame( 'notification-b', $notifications[0]['id'] );
		$this->assertGreaterThan( $shown_at, $notifications[0]['triggered_at'] );
	}

	public function test_suppressed_notification_keeps_the_rest_of_its_state() {
		$this->set_evaluators(
			[
				$this->create_mocked_evaluator( 'notification-a', 10, true ),
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
			]
		);

		$snoozed_until = time() - HOUR_IN_SECONDS;
		update_user_meta(
			get_current_user_id(),
			'gla_notifications_state',
			[
				'notification-b' => [
					'triggered_at'  => time() - DAY_IN_SECONDS,
					'snoozed_until' => $snoozed_until,
				],
			]
		);

		$this->service->get_notifications();

		$state = get_user_meta( get_current_user_id(), 'gla_notifications_state', true );

		$this->assertSame( [ 'snoozed_until' => $snoozed_until ], $state['notification-b'] );
	}

	public function test_suppressed_site_scoped_notification_loses_its_trigger_time() {
		$paid_orders = $this->create_stubbed_condition_evaluator( PaidOrdersEvaluator::class, '__return_true' );
		$paid_orders->refresh();

		$this->set_evaluators(
			[
				$paid_orders,
				$this->create_mocked_evaluator( 'sales-not-growing', 100, true ),
			]
		);

		update_option( 'gla_' . OptionsInterface::NOTIFICATIONS_SITE_STATE, [ 'paid-orders' => [ 'triggered_at' => time() - DAY_IN_SECONDS ] ] );

		$this->service->get_notifications();

		$site_state = get_option( 'gla_' . OptionsInterface::NOTIFICATIONS_SITE_STATE, [] );

		$this->assertArrayNotHasKey( 'paid-orders', $site_state );
	}

	public function test_failing_suppressing_evaluator_does_not_hide_others() {
		$failing = $this->createMock( NotificationEvaluatorInterface::class );
		$failing->method( 'get_id' )->willReturn( 'notification-a' );
		$failing->method( 'get_priority' )->willReturn( 10 );
		$failing->method( 'should_show' )->willThrowException( new Exception( 'connection dropped' ) );

		$this->set_evaluators(
			[
				$failing,
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
			]
		);

		$ids = wp_list_pluck( $this->service->get_notifications(), 'id' );

		$this->assertEquals( [ 'notification-b' ], $ids );
	}

	public function test_dismissed_stale_suppressing_evaluator_schedules_a_refresh() {
		$this->set_evaluators(
			[
				$this->create_mocked_cached_evaluator( 'notification-a', 10, true, true ),
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
			]
		);

		$this->service->dismiss( 'notification-a' );

		$this->refresh_job->expects( $this->once() )->method( 'schedule' );

		$this->assertSame( [], $this->service->get_notifications() );
	}

	public function test_refresh_stale_evaluators_refreshes_only_stale_cached_evaluators() {
		$stale = $this->create_mocked_cached_evaluator( 'notification-a', 10, false, true );
		$fresh = $this->create_mocked_cached_evaluator( 'notification-b', 20, false, false );
		$this->set_evaluators( [ $stale, $fresh, $this->create_mocked_evaluator( 'notification-c', 30, true ) ] );

		$stale->expects( $this->once() )->method( 'refresh' );
		$fresh->expects( $this->never() )->method( 'refresh' );

		$this->service->refresh_stale_evaluators();
	}

	public function test_refresh_stale_evaluators_runs_without_a_current_user() {
		wp_set_current_user( 0 );

		$stale = $this->create_mocked_cached_evaluator( 'notification-a', 10, false, true );
		$this->set_evaluators( [ $stale ] );

		$stale->expects( $this->once() )->method( 'refresh' );

		$this->service->refresh_stale_evaluators();
	}

	public function test_refresh_stale_evaluators_continues_after_a_failing_evaluator() {
		$failing = $this->create_mocked_cached_evaluator( 'notification-a', 10, false, true );
		$next    = $this->create_mocked_cached_evaluator( 'notification-b', 20, false, true );
		$this->set_evaluators( [ $failing, $next ] );

		$failing->method( 'refresh' )->willThrowException( new Exception( 'API error' ) );
		$next->expects( $this->once() )->method( 'refresh' );

		$reported = did_action( 'woocommerce_gla_exception' );

		$this->service->refresh_stale_evaluators();

		$this->assertSame( $reported + 1, did_action( 'woocommerce_gla_exception' ) );
	}

	public function test_hidden_notifications_stay_hidden_while_cleared_results_are_refreshed() {
		$page_loads = [];
		$condition  = function () use ( &$page_loads ): bool {
			// An admin page loads while the refresh is still running.
			$page_loads[] = wp_list_pluck( $this->service->get_notifications(), 'id' );
			return true;
		};

		$this->set_evaluators(
			[
				$this->create_stubbed_condition_evaluator( PaidOrdersEvaluator::class, $condition ),
				$this->create_stubbed_condition_evaluator( ReadyButNoSalesEvaluator::class, $condition ),
				$this->create_stubbed_condition_evaluator( SalesNotGrowingEvaluator::class, $condition ),
				$this->create_stubbed_condition_evaluator( CampaignNoSalesEvaluator::class, $condition ),
			]
		);

		$this->service->clear_cached_results();
		$this->service->refresh_stale_evaluators();

		$this->assertCount( 4, $page_loads );

		foreach ( $page_loads as $ids ) {
			$this->assertSame( [], array_diff( $ids, [ 'campaign-no-sales' ] ) );
		}

		$this->assertEquals( [ 'campaign-no-sales' ], wp_list_pluck( $this->service->get_notifications(), 'id' ) );
	}

	public function test_refresh_stale_evaluators_refreshes_an_evaluator_after_the_ones_that_hide_it() {
		$refreshed  = [];
		$evaluators = [];

		foreach ( [ PaidOrdersEvaluator::class, ReadyButNoSalesEvaluator::class, SalesNotGrowingEvaluator::class, CampaignNoSalesEvaluator::class ] as $class_name ) {
			$evaluators[] = $this->create_stubbed_condition_evaluator(
				$class_name,
				function () use ( &$refreshed, $class_name ): bool {
					$refreshed[] = $class_name;
					return true;
				}
			);
		}

		$this->set_evaluators( $evaluators );

		$this->service->refresh_stale_evaluators();

		$this->assertSame(
			[ CampaignNoSalesEvaluator::class, SalesNotGrowingEvaluator::class, PaidOrdersEvaluator::class, ReadyButNoSalesEvaluator::class ],
			$refreshed
		);
	}

	public function test_refresh_stale_evaluators_ignores_an_unregistered_hiding_id() {
		$stale = $this->create_mocked_cached_evaluator( 'notification-b', 20, false, true );

		$this->set_evaluators(
			[
				$this->create_mocked_suppressible_evaluator( 'notification-a', 10, true, [ 'notification-unknown' ] ),
				$stale,
			]
		);

		$stale->expects( $this->once() )->method( 'refresh' );

		$this->service->refresh_stale_evaluators();
	}

	public function test_refresh_stale_evaluators_tolerates_a_cycle_in_the_hiding_rules() {
		$stale = $this->create_mocked_cached_evaluator( 'notification-c', 30, false, true );

		$this->set_evaluators(
			[
				$this->create_mocked_suppressible_evaluator( 'notification-a', 10, true, [ 'notification-b' ] ),
				$this->create_mocked_suppressible_evaluator( 'notification-b', 20, true, [ 'notification-a' ] ),
				$stale,
			]
		);

		$stale->expects( $this->once() )->method( 'refresh' );

		$this->service->refresh_stale_evaluators();
	}

	public function test_clear_cached_results_hides_cached_results_until_refreshed() {
		$evaluator = $this->create_cached_evaluator( true );
		$this->set_evaluators( [ $evaluator ] );
		$evaluator->refresh();
		$this->assertTrue( $evaluator->should_show() );

		$this->service->clear_cached_results();

		$this->assertFalse( $evaluator->should_show() );
		$this->assertTrue( $evaluator->needs_refresh() );
	}

	public function test_clear_cached_results_during_a_refresh_keeps_the_result_stale() {
		$evaluator = $this->getMockBuilder( PaidOrdersEvaluator::class )
			->onlyMethods( [ 'evaluate_condition' ] )
			->getMock();
		$evaluator->method( 'evaluate_condition' )->willReturnCallback(
			function (): bool {
				// The account is disconnected while the evaluation is still running.
				$this->service->clear_cached_results();
				return true;
			}
		);
		$this->set_evaluators( [ $evaluator ] );

		$evaluator->refresh();

		$this->assertTrue( $evaluator->needs_refresh() );
	}

	public function test_clear_cached_results_leaves_non_cached_evaluators_alone() {
		$this->set_evaluators( [ $this->create_mocked_evaluator( 'notification-a', 10, true ) ] );
		set_transient( NotificationCacheKeys::for_site( 'notification-a' ), 1, HOUR_IN_SECONDS );

		$this->service->clear_cached_results();

		$this->assertSame( 1, get_transient( NotificationCacheKeys::for_site( 'notification-a' ) ) );
	}

	public function test_clear_cached_results_clears_evaluators_with_their_own_cache() {
		$evaluator = $this->createMock( ClearableNotificationEvaluatorInterface::class );
		$evaluator->method( 'get_priority' )->willReturn( 10 );
		$this->set_evaluators( [ $evaluator ] );

		$evaluator->expects( $this->once() )->method( 'clear_cached_result' );

		$this->service->clear_cached_results();
	}

	public function test_clear_cached_results_runs_without_a_current_user() {
		wp_set_current_user( 0 );

		$evaluator = $this->create_cached_evaluator( true );
		$this->set_evaluators( [ $evaluator ] );
		$evaluator->refresh();

		$this->service->clear_cached_results();

		$this->assertFalse( $evaluator->should_show() );
	}

	/**
	 * Have the mocked container return the given evaluators.
	 *
	 * @param NotificationEvaluatorInterface[] $evaluators
	 *
	 * @return void
	 */
	private function set_evaluators( array $evaluators ): void {
		$this->container->method( 'has' )
			->with( NotificationEvaluatorInterface::class )
			->willReturn( true );

		$this->container->method( 'get' )
			->with( NotificationEvaluatorInterface::class )
			->willReturn( $evaluators );
	}

	/**
	 * Create a mocked notification evaluator.
	 *
	 * @param string   $id          The notification ID.
	 * @param int      $priority    The notification priority.
	 * @param bool     $should_show Whether the condition is met.
	 * @param int|null $snooze      The snooze duration in seconds.
	 * @param bool     $site_scoped Whether state is stored site-wide.
	 *
	 * @return MockObject|NotificationEvaluatorInterface
	 */
	private function create_mocked_evaluator( string $id, int $priority, bool $should_show, ?int $snooze = null, bool $site_scoped = false ): MockObject {
		$interface = $site_scoped ? SiteScopedNotificationEvaluatorInterface::class : NotificationEvaluatorInterface::class;
		$evaluator = $this->createMock( $interface );
		$evaluator->method( 'get_id' )->willReturn( $id );
		$evaluator->method( 'get_priority' )->willReturn( $priority );
		$evaluator->method( 'should_show' )->willReturn( $should_show );
		$evaluator->method( 'get_snooze_duration' )->willReturn( $snooze );

		return $evaluator;
	}

	/**
	 * Create a mocked notification evaluator that other notifications can hide.
	 *
	 * @param string   $id            The notification ID.
	 * @param int      $priority      The notification priority.
	 * @param bool     $should_show   Whether the condition is met.
	 * @param string[] $suppressed_by IDs of the notifications that hide this one.
	 *
	 * @return MockObject|SuppressibleNotificationEvaluatorInterface
	 */
	private function create_mocked_suppressible_evaluator( string $id, int $priority, bool $should_show, array $suppressed_by ): MockObject {
		$evaluator = $this->createMock( SuppressibleNotificationEvaluatorInterface::class );
		$evaluator->method( 'get_id' )->willReturn( $id );
		$evaluator->method( 'get_priority' )->willReturn( $priority );
		$evaluator->method( 'should_show' )->willReturn( $should_show );
		$evaluator->method( 'get_snooze_duration' )->willReturn( null );
		$evaluator->method( 'get_suppressed_by' )->willReturn( $suppressed_by );

		return $evaluator;
	}

	/**
	 * Create a mocked notification evaluator whose condition must never be checked.
	 *
	 * @param string $id       The notification ID.
	 * @param int    $priority The notification priority.
	 *
	 * @return MockObject|NotificationEvaluatorInterface
	 */
	private function create_unchecked_evaluator( string $id, int $priority ): MockObject {
		$evaluator = $this->createMock( NotificationEvaluatorInterface::class );
		$evaluator->method( 'get_id' )->willReturn( $id );
		$evaluator->method( 'get_priority' )->willReturn( $priority );
		$evaluator->method( 'get_snooze_duration' )->willReturn( HOUR_IN_SECONDS );
		$evaluator->expects( $this->never() )->method( 'should_show' );

		return $evaluator;
	}

	/**
	 * Create a mocked cached notification evaluator.
	 *
	 * @param string $id            The notification ID.
	 * @param int    $priority      The notification priority.
	 * @param bool   $should_show   The stored result.
	 * @param bool   $needs_refresh Whether the stored result is missing or stale.
	 *
	 * @return MockObject|CachedNotificationEvaluatorInterface
	 */
	private function create_mocked_cached_evaluator( string $id, int $priority, bool $should_show, bool $needs_refresh ): MockObject {
		$evaluator = $this->createMock( CachedNotificationEvaluatorInterface::class );
		$evaluator->method( 'get_id' )->willReturn( $id );
		$evaluator->method( 'get_priority' )->willReturn( $priority );
		$evaluator->method( 'should_show' )->willReturn( $should_show );
		$evaluator->method( 'needs_refresh' )->willReturn( $needs_refresh );
		$evaluator->method( 'get_snooze_duration' )->willReturn( null );

		return $evaluator;
	}

	/**
	 * Create a cached evaluator that stores its result with the real trait, with its condition stubbed.
	 *
	 * @param bool $condition The condition result.
	 *
	 * @return MockObject|CachedNotificationEvaluatorInterface
	 */
	private function create_cached_evaluator( bool $condition ): MockObject {
		$evaluator = $this->getMockBuilder( PaidOrdersEvaluator::class )
			->onlyMethods( [ 'evaluate_condition' ] )
			->getMock();
		$evaluator->method( 'evaluate_condition' )->willReturn( $condition );

		return $evaluator;
	}

	/**
	 * Create a registered cached evaluator, with only its condition stubbed, so it keeps its real
	 * ID, priority, hiding rules and stored result.
	 *
	 * @param string   $class_name The evaluator class.
	 * @param callable $condition  Returns the condition result.
	 *
	 * @return MockObject|CachedNotificationEvaluatorInterface
	 */
	private function create_stubbed_condition_evaluator( string $class_name, callable $condition ): MockObject {
		$evaluator = $this->getMockBuilder( $class_name )
			->disableOriginalConstructor()
			->onlyMethods( [ 'evaluate_condition' ] )
			->getMock();
		$evaluator->method( 'evaluate_condition' )->willReturnCallback( $condition );

		return $evaluator;
	}
}
