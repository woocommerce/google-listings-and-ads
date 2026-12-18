<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Notification;

use Automattic\WooCommerce\GoogleListingsAndAds\API\PermissionsTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Registerable;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\ContainerAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Internal\Interfaces\ContainerAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\RefreshNotificationEvaluators;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsAwareTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OptionsInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use Throwable;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Class NotificationService
 *
 * Evaluates notification conditions in a uniform, pluggable way. Evaluators are
 * resolved as a tagged collection via the container (mirrors NoteInitializer),
 * sorted by priority, and the triggered/dismissed state is persisted per user
 * or per site for site-scoped evaluators.
 *
 * ContainerAware used to access:
 * - NotificationEvaluatorInterface
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Notification
 */
class NotificationService implements ContainerAwareInterface, OptionsAwareInterface, Registerable, Service {

	use ContainerAwareTrait;
	use OptionsAwareTrait;
	use PermissionsTrait;

	/**
	 * The user_meta key under which per-user notifications state is stored.
	 */
	protected const STATE_META_KEY = 'gla_notifications_state';

	/**
	 * The current schema version of the persisted state.
	 */
	protected const SCHEMA_VERSION = 1;

	/**
	 * The key used to store the schema version inside the state array.
	 */
	protected const VERSION_KEY = '_version';

	/**
	 * @var WP
	 */
	protected $wp;

	/**
	 * @var JobRepository
	 */
	protected $job_repository;

	/**
	 * NotificationService constructor.
	 *
	 * @param WP            $wp
	 * @param JobRepository $job_repository
	 */
	public function __construct( WP $wp, JobRepository $job_repository ) {
		$this->wp             = $wp;
		$this->job_repository = $job_repository;
	}

	/**
	 * Register hooks for notification state management.
	 */
	public function register(): void {
		add_action( 'wp_login', [ $this, 'clear_login_scoped_dismissals' ], 10, 2 );

		foreach ( $this->get_evaluators() as $evaluator ) {
			if ( ! $evaluator instanceof ResettableNotificationEvaluatorInterface ) {
				continue;
			}

			$id = $evaluator->get_id();

			foreach ( $evaluator->get_reset_hooks() as $hook ) {
				add_action(
					$hook,
					function () use ( $id ): void {
						$this->reset( $id );
					}
				);
			}
		}
	}

	/**
	 * Get the notifications that should currently be shown, ordered by priority (ascending).
	 *
	 * Cached evaluators report their stored result; when any of them is stale, one background
	 * refresh is scheduled instead of evaluating it during this request.
	 *
	 * Leaves out a suppressible notification while the condition of a notification that hides it
	 * is met. The left-out notification has no trigger time, so it shows as new once nothing hides it.
	 *
	 * @return array[] List of [ 'id' => string, 'triggered_at' => int ] entries.
	 */
	public function get_notifications(): array {
		if ( ! $this->can_manage() ) {
			return [];
		}

		$evaluators           = $this->get_evaluators();
		$user_state           = $this->get_user_state();
		$site_state           = $this->get_site_state();
		$user_state_changed   = false;
		$site_state_changed   = false;
		$needs_refresh        = false;
		$conditions_met       = [];
		$dismissed_evaluators = [];
		$shown_evaluators     = [];
		$notifications        = [];

		foreach ( $evaluators as $evaluator ) {
			$id          = $evaluator->get_id();
			$scope_state = $evaluator instanceof SiteScopedNotificationEvaluatorInterface ? $site_state : $user_state;

			if ( $this->is_dismissed( $evaluator, $scope_state[ $id ] ?? [] ) ) {
				$dismissed_evaluators[ $id ] = $evaluator;
				continue;
			}

			if ( $this->is_stale( $evaluator ) ) {
				$needs_refresh = true;
			}

			$conditions_met[ $id ] = $this->is_condition_met( $evaluator );

			if ( $conditions_met[ $id ] ) {
				$shown_evaluators[] = $evaluator;
			}
		}

		foreach ( $shown_evaluators as $evaluator ) {
			// A dismissed notification still hides others. Check its condition only when it would hide
			// this one, since checking a condition can be slow.
			foreach ( $this->get_unchecked_suppressors( $evaluator, $dismissed_evaluators, $conditions_met ) as $suppressing_id => $suppressor ) {
				if ( $this->is_stale( $suppressor ) ) {
					$needs_refresh = true;
				}

				$conditions_met[ $suppressing_id ] = $this->is_condition_met( $suppressor );
			}

			$id            = $evaluator->get_id();
			$site_scoped   = $evaluator instanceof SiteScopedNotificationEvaluatorInterface;
			$suppressed    = $this->is_suppressed( $evaluator, $conditions_met );
			$state_changed = false;

			if ( $site_scoped ) {
				$state = &$site_state;
			} else {
				$state = &$user_state;
			}

			if ( $suppressed && isset( $state[ $id ]['triggered_at'] ) ) {
				// Forget the trigger time, so the notification shows as new once nothing hides it.
				unset( $state[ $id ]['triggered_at'] );

				if ( empty( $state[ $id ] ) ) {
					unset( $state[ $id ] );
				}

				$state_changed = true;
			} elseif ( ! $suppressed && ! isset( $state[ $id ]['triggered_at'] ) ) {
				// Record the trigger time the first time the notification shows, and keep it while it shows.
				$state[ $id ]['triggered_at'] = time();
				$state_changed                = true;
			}

			if ( $state_changed && $site_scoped ) {
				$site_state_changed = true;
			} elseif ( $state_changed ) {
				$user_state_changed = true;
			}

			if ( ! $suppressed ) {
				$notifications[] = [
					'id'           => $id,
					'triggered_at' => $state[ $id ]['triggered_at'],
				];
			}

			unset( $state );
		}

		if ( $user_state_changed ) {
			$this->save_user_state( $user_state );
		}

		if ( $site_state_changed ) {
			$this->save_site_state( $site_state );
		}

		if ( $needs_refresh ) {
			$this->job_repository->get( RefreshNotificationEvaluators::class )->schedule();
		}

		return $notifications;
	}

	/**
	 * Recalculate the stored result of every cached evaluator that is missing or stale.
	 *
	 * Runs in the background job, where there is no current user, so it does no capability
	 * check. A failing evaluator is reported and skipped so the others are still refreshed.
	 *
	 * Each evaluator is refreshed after the evaluators that hide it. After a cleared or expired
	 * result, a hidden notification would otherwise show until their results are recalculated.
	 *
	 * @since 3.11.0
	 *
	 * @return void
	 */
	public function refresh_stale_evaluators(): void {
		foreach ( $this->get_evaluators_in_refresh_order() as $evaluator ) {
			if ( ! $evaluator instanceof CachedNotificationEvaluatorInterface || ! $evaluator->needs_refresh() ) {
				continue;
			}

			try {
				$evaluator->refresh();
			} catch ( Throwable $e ) {
				do_action( 'woocommerce_gla_exception', $e, __METHOD__ );
			}
		}
	}

	/**
	 * Replace every cached result with a hidden, stale placeholder, so each notification is
	 * recalculated.
	 *
	 * Called when a Google account is disconnected. Invalidating would keep the stale result
	 * visible until the background refresh runs, so the placeholder hides the notification right
	 * away and the next get_notifications() call schedules a refresh. It is stored rather than
	 * deleted so a refresh already running when the disconnect lands keeps it stale: deleting it
	 * would let that refresh write back the pre-disconnect result as fresh.
	 * Evaluators that keep their own cached data clear it too.
	 *
	 * @since 3.12.0
	 *
	 * @return void
	 */
	public function clear_cached_results(): void {
		foreach ( $this->get_evaluators() as $evaluator ) {
			if ( $evaluator instanceof CachedNotificationEvaluatorInterface ) {
				set_transient(
					NotificationCacheKeys::for_site( $evaluator->get_id() ),
					[
						'value'          => 0,
						'computed_at'    => 0,
						'invalidated_at' => time(),
					],
					CachedNotificationEvaluatorInterface::CACHE_EXPIRATION
				);
			}

			if ( $evaluator instanceof ClearableNotificationEvaluatorInterface ) {
				$evaluator->clear_cached_result();
			}
		}
	}

	/**
	 * Whether the given ID belongs to a registered notification evaluator.
	 *
	 * @param string $id The notification ID.
	 *
	 * @return bool
	 */
	public function has( string $id ): bool {
		return null !== $this->find_evaluator( $id );
	}

	/**
	 * Dismiss a notification according to the evaluator's snooze configuration.
	 *
	 * Snoozable notifications are hidden until their snooze expires; all others are
	 * dismissed permanently. State is persisted per site for site-scoped evaluators,
	 * otherwise per user.
	 *
	 * @param string $id The notification ID to dismiss.
	 *
	 * @return void
	 */
	public function dismiss( string $id ): void {
		if ( ! $this->can_manage() ) {
			return;
		}

		$evaluator = $this->find_evaluator( $id );
		if ( null === $evaluator ) {
			return;
		}

		$site_scoped = $evaluator instanceof SiteScopedNotificationEvaluatorInterface;
		$state       = $site_scoped ? $this->get_site_state() : $this->get_user_state();
		$snooze      = $evaluator->get_snooze_duration();

		if ( is_int( $snooze ) && $snooze > 0 ) {
			$state[ $id ]['snoozed_until'] = time() + $snooze;
			unset( $state[ $id ]['dismissed'] );
		} else {
			$state[ $id ]['dismissed'] = true;
			unset( $state[ $id ]['snoozed_until'] );
		}

		if ( $site_scoped ) {
			$this->save_site_state( $state );
		} else {
			$this->save_user_state( $state );
		}
	}

	/**
	 * Clear a notification's stored state for every user, or for the site when it's site-scoped,
	 * so it shows again as a new notification the next time its condition is met.
	 *
	 * @param string $id The notification ID to reset.
	 *
	 * @return void
	 */
	public function reset( string $id ): void {
		$evaluator = $this->find_evaluator( $id );
		if ( null === $evaluator ) {
			return;
		}

		if ( $evaluator instanceof SiteScopedNotificationEvaluatorInterface ) {
			$state = $this->get_site_state();

			if ( isset( $state[ $id ] ) ) {
				unset( $state[ $id ] );
				$this->save_site_state( $state );
			}

			return;
		}

		$user_ids = $this->wp->get_users(
			[
				// Network-wide: the state is stored in user meta, which isn't scoped to one site, and a
				// user holding it isn't necessarily a member of the current site under multisite.
				'blog_id'  => 0,
				'meta_key' => self::STATE_META_KEY, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'fields'   => 'ID',
			]
		);

		foreach ( $user_ids as $user_id ) {
			$state = $this->get_state_for_user( (int) $user_id );

			if ( ! isset( $state[ $id ] ) ) {
				continue;
			}

			unset( $state[ $id ] );
			$this->save_state_for_user( (int) $user_id, $state );
		}
	}

	/**
	 * Clear login-scoped dismissals when a user logs in.
	 *
	 * Untyped and defaulted because some plugins/login flows fire `wp_login` with
	 * only the username; strict, required params here would fatal with an
	 * ArgumentCountError on that call shape.
	 *
	 * @param string       $user_login The user's login name.
	 * @param WP_User|null $user       The authenticated user.
	 *
	 * @return void
	 */
	public function clear_login_scoped_dismissals( $user_login = '', $user = null ): void {
		if ( ! $user instanceof WP_User ) {
			return;
		}

		$state = $this->get_state_for_user( $user->ID );

		if ( empty( $state ) ) {
			return;
		}

		$state_changed = false;

		foreach ( $this->get_evaluators() as $evaluator ) {
			if ( NotificationSnoozeDurations::UNTIL_NEXT_LOGIN !== $evaluator->get_snooze_duration() ) {
				continue;
			}

			$id = $evaluator->get_id();

			if ( empty( $state[ $id ]['dismissed'] ) ) {
				continue;
			}

			unset( $state[ $id ]['dismissed'] );
			$state_changed = true;
		}

		if ( $state_changed ) {
			$this->save_state_for_user( $user->ID, $state );
		}
	}

	/**
	 * Get all registered notification evaluators, ordered by priority (ascending).
	 *
	 * @return NotificationEvaluatorInterface[]
	 */
	protected function get_evaluators(): array {
		if ( ! $this->container->has( NotificationEvaluatorInterface::class ) ) {
			return [];
		}

		$evaluators = $this->container->get( NotificationEvaluatorInterface::class );

		usort(
			$evaluators,
			static function ( NotificationEvaluatorInterface $a, NotificationEvaluatorInterface $b ): int {
				return $a->get_priority() <=> $b->get_priority();
			}
		);

		return $evaluators;
	}

	/**
	 * Get all registered notification evaluators, each one after the evaluators that hide it and
	 * otherwise in priority order.
	 *
	 * @return NotificationEvaluatorInterface[]
	 */
	private function get_evaluators_in_refresh_order(): array {
		$evaluators = [];

		foreach ( $this->get_evaluators() as $evaluator ) {
			$evaluators[ $evaluator->get_id() ] = $evaluator;
		}

		$ordered = [];
		$visited = [];

		foreach ( $evaluators as $evaluator ) {
			$this->add_in_refresh_order( $evaluator, $evaluators, $ordered, $visited );
		}

		return $ordered;
	}

	/**
	 * Add the evaluator to the refresh order, after the evaluators that hide it.
	 *
	 * An evaluator is visited once, so a cycle in the hiding rules can't recurse forever.
	 *
	 * @param NotificationEvaluatorInterface   $evaluator  The notification evaluator.
	 * @param NotificationEvaluatorInterface[] $evaluators All evaluators, keyed by ID.
	 * @param NotificationEvaluatorInterface[] $ordered    The evaluators in refresh order so far.
	 * @param bool[]                           $visited    The visited evaluators, keyed by ID.
	 *
	 * @return void
	 */
	private function add_in_refresh_order( NotificationEvaluatorInterface $evaluator, array $evaluators, array &$ordered, array &$visited ): void {
		$id = $evaluator->get_id();

		if ( isset( $visited[ $id ] ) ) {
			return;
		}

		$visited[ $id ] = true;

		if ( $evaluator instanceof SuppressibleNotificationEvaluatorInterface ) {
			foreach ( $evaluator->get_suppressed_by() as $suppressing_id ) {
				if ( isset( $evaluators[ $suppressing_id ] ) ) {
					$this->add_in_refresh_order( $evaluators[ $suppressing_id ], $evaluators, $ordered, $visited );
				}
			}
		}

		$ordered[] = $evaluator;
	}

	/**
	 * Whether the notification's condition is met.
	 *
	 * A notification is optional, so failing to evaluate one must never break the admin page.
	 *
	 * @param NotificationEvaluatorInterface $evaluator The notification evaluator.
	 *
	 * @return bool
	 */
	private function is_condition_met( NotificationEvaluatorInterface $evaluator ): bool {
		try {
			return $evaluator->should_show();
		} catch ( Throwable $e ) {
			do_action( 'woocommerce_gla_exception', $e, __METHOD__ );
			return false;
		}
	}

	/**
	 * Whether the evaluator's stored result is missing or stale.
	 *
	 * @param NotificationEvaluatorInterface $evaluator The notification evaluator.
	 *
	 * @return bool
	 */
	private function is_stale( NotificationEvaluatorInterface $evaluator ): bool {
		return $evaluator instanceof CachedNotificationEvaluatorInterface && $evaluator->needs_refresh();
	}

	/**
	 * Get the dismissed evaluators that hide the notification and whose condition isn't checked yet.
	 *
	 * @param NotificationEvaluatorInterface   $evaluator            The notification evaluator.
	 * @param NotificationEvaluatorInterface[] $dismissed_evaluators The dismissed evaluators, keyed by ID.
	 * @param bool[]                           $conditions_met       Whether each checked notification's condition is met, keyed by ID.
	 *
	 * @return NotificationEvaluatorInterface[] The evaluators, keyed by ID.
	 */
	private function get_unchecked_suppressors( NotificationEvaluatorInterface $evaluator, array $dismissed_evaluators, array $conditions_met ): array {
		if ( ! $evaluator instanceof SuppressibleNotificationEvaluatorInterface ) {
			return [];
		}

		$suppressors = array_intersect_key( $dismissed_evaluators, array_flip( $evaluator->get_suppressed_by() ) );

		return array_diff_key( $suppressors, $conditions_met );
	}

	/**
	 * Whether the notification is hidden by another notification whose condition is met.
	 *
	 * @param NotificationEvaluatorInterface $evaluator      The notification evaluator.
	 * @param bool[]                         $conditions_met Whether each checked notification's condition is met, keyed by ID.
	 *
	 * @return bool
	 */
	private function is_suppressed( NotificationEvaluatorInterface $evaluator, array $conditions_met ): bool {
		if ( ! $evaluator instanceof SuppressibleNotificationEvaluatorInterface ) {
			return false;
		}

		foreach ( $evaluator->get_suppressed_by() as $id ) {
			if ( ! empty( $conditions_met[ $id ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Find a registered evaluator by notification ID.
	 *
	 * @param string $id The notification ID.
	 *
	 * @return NotificationEvaluatorInterface|null
	 */
	protected function find_evaluator( string $id ): ?NotificationEvaluatorInterface {
		foreach ( $this->get_evaluators() as $evaluator ) {
			if ( $evaluator->get_id() === $id ) {
				return $evaluator;
			}
		}

		return null;
	}

	/**
	 * Whether a notification is currently dismissed for the given persisted state entry.
	 *
	 * @param NotificationEvaluatorInterface $evaluator The notification evaluator.
	 * @param array                          $entry     The persisted state entry for the notification.
	 *
	 * @return bool
	 */
	protected function is_dismissed( NotificationEvaluatorInterface $evaluator, array $entry ): bool {
		$snooze = $evaluator->get_snooze_duration();

		if ( is_int( $snooze ) && $snooze > 0 ) {
			return ! empty( $entry['snoozed_until'] ) && time() < (int) $entry['snoozed_until'];
		}

		return ! empty( $entry['dismissed'] );
	}

	/**
	 * Read the persisted notifications state for the current user.
	 *
	 * @return array
	 */
	protected function get_user_state(): array {
		return $this->get_state_for_user( $this->wp->get_current_user_id() );
	}

	/**
	 * Persist the notifications state for the current user.
	 *
	 * @param array $state The state to persist.
	 *
	 * @return void
	 */
	protected function save_user_state( array $state ): void {
		$this->save_state_for_user( $this->wp->get_current_user_id(), $state );
	}

	/**
	 * Read the persisted notifications state for a user.
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return array
	 */
	protected function get_state_for_user( int $user_id ): array {
		$state = $this->wp->get_user_meta( $user_id, self::STATE_META_KEY );

		if ( ! is_array( $state ) || empty( $state ) ) {
			return [ self::VERSION_KEY => self::SCHEMA_VERSION ];
		}

		return $state;
	}

	/**
	 * Persist the notifications state for a user.
	 *
	 * @param int   $user_id The user ID.
	 * @param array $state   The state to persist.
	 *
	 * @return void
	 */
	protected function save_state_for_user( int $user_id, array $state ): void {
		$state[ self::VERSION_KEY ] = self::SCHEMA_VERSION;

		$this->wp->update_user_meta( $user_id, self::STATE_META_KEY, $state );
	}

	/**
	 * Read the persisted site-wide notifications state.
	 *
	 * @return array
	 */
	protected function get_site_state(): array {
		$state = $this->options->get( OptionsInterface::NOTIFICATIONS_SITE_STATE, [] );

		if ( ! is_array( $state ) || empty( $state ) ) {
			return [ self::VERSION_KEY => self::SCHEMA_VERSION ];
		}

		return $state;
	}

	/**
	 * Persist the site-wide notifications state.
	 *
	 * @param array $state The state to persist.
	 *
	 * @return void
	 */
	protected function save_site_state( array $state ): void {
		$state[ self::VERSION_KEY ] = self::SCHEMA_VERSION;

		$this->options->update( OptionsInterface::NOTIFICATIONS_SITE_STATE, $state );
	}
}
