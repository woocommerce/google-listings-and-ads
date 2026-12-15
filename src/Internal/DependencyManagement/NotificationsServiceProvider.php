<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Internal\DependencyManagement;

use Automattic\WooCommerce\GoogleListingsAndAds\Ads\AdsRecommendationsService;
use Automattic\WooCommerce\GoogleListingsAndAds\Ads\AdsService;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsCampaign;
use Automattic\WooCommerce\GoogleListingsAndAds\API\BusinessProfile\Connection as BusinessProfileConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AdsReport;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\Connection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\SearchConsole\Connection as SearchConsoleConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\API\TagManager\Connection as TagManagerConnection;
use Automattic\WooCommerce\GoogleListingsAndAds\Infrastructure\Service;
use Automattic\WooCommerce\GoogleListingsAndAds\Jobs\JobRepository;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\MerchantCenterService;
use Automattic\WooCommerce\GoogleListingsAndAds\MerchantCenter\TargetAudience;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\AbandonedOnboardingEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\BadgeWidgetEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\BusinessProfileAvailableEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\CampaignNoSalesEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\CollectReviewsEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\CouponsNotSyncedEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\CyoSurveyNoSpendEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\CyoSurveySpendEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\EnhancedConversionsOffEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\GoogleAccountDisconnectedEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\GoogleAccountNoAccessEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\MpnMigrationAvailableEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\NotOnboardedEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\PausedCampaignEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\ProductIssuesEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\ReadyButNoSalesEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\RecommendationsAvailableEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\SalesNotGrowingEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\SearchConsoleNotConnectedEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\SkippedCampaignCreationEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\SmallProductImagesEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\PaidOrdersEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\TagManagerAvailableEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\Evaluators\TrackingOffEvaluator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationCacheInvalidator;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationEvaluatorInterface;
use Automattic\WooCommerce\GoogleListingsAndAds\Notification\NotificationService;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\OnboardingCompleted;
use Automattic\WooCommerce\GoogleListingsAndAds\Options\ServiceBasedMerchantState;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\Attributes\AttributeManager;
use Automattic\WooCommerce\GoogleListingsAndAds\Product\ProductImageSizeAudit;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WC;
use Automattic\WooCommerce\GoogleListingsAndAds\Proxies\WP;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Class NotificationsServiceProvider
 *
 * Provides the notification service and its evaluators to the container. Keeping these
 * registrations in a dedicated provider stops CoreServiceProvider from growing unbounded
 * as new notifications are added.
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Internal\DependencyManagement
 */
class NotificationsServiceProvider extends AbstractServiceProvider {

	/**
	 * @var array
	 */
	protected $provides = [
		Service::class                            => true,
		NotificationEvaluatorInterface::class     => true,
		NotificationService::class                => true,
		NotificationCacheInvalidator::class       => true,
		AbandonedOnboardingEvaluator::class       => true,
		BadgeWidgetEvaluator::class               => true,
		BusinessProfileAvailableEvaluator::class  => true,
		CampaignNoSalesEvaluator::class           => true,
		CollectReviewsEvaluator::class            => true,
		CouponsNotSyncedEvaluator::class          => true,
		CyoSurveyNoSpendEvaluator::class          => true,
		CyoSurveySpendEvaluator::class            => true,
		EnhancedConversionsOffEvaluator::class    => true,
		GoogleAccountDisconnectedEvaluator::class => true,
		GoogleAccountNoAccessEvaluator::class     => true,
		MpnMigrationAvailableEvaluator::class     => true,
		NotOnboardedEvaluator::class              => true,
		PausedCampaignEvaluator::class            => true,
		ProductIssuesEvaluator::class             => true,
		ReadyButNoSalesEvaluator::class           => true,
		RecommendationsAvailableEvaluator::class  => true,
		SalesNotGrowingEvaluator::class           => true,
		SearchConsoleNotConnectedEvaluator::class => true,
		SkippedCampaignCreationEvaluator::class   => true,
		SmallProductImagesEvaluator::class        => true,
		PaidOrdersEvaluator::class                => true,
		TagManagerAvailableEvaluator::class       => true,
		TrackingOffEvaluator::class               => true,
	];

	/**
	 * Registers the notification services with the container.
	 */
	public function register(): void {
		$this->share_with_tags( NotificationService::class, WP::class, JobRepository::class );
		$this->share_with_tags( NotificationCacheInvalidator::class, JobRepository::class );
		$this->share_with_tags( GoogleAccountDisconnectedEvaluator::class, MerchantCenterService::class, AdsService::class );
		$this->share_with_tags( GoogleAccountNoAccessEvaluator::class, MerchantCenterService::class, AdsService::class, Connection::class );
		$this->share_with_tags( SkippedCampaignCreationEvaluator::class, AdsCampaign::class, OnboardingCompleted::class, ServiceBasedMerchantState::class );
		$this->share_with_tags( AbandonedOnboardingEvaluator::class, ServiceBasedMerchantState::class, OnboardingCompleted::class );
		$this->share_with_tags( NotOnboardedEvaluator::class, OnboardingCompleted::class );
		$this->share_with_tags( CollectReviewsEvaluator::class, OnboardingCompleted::class );
		$this->share_with_tags( BadgeWidgetEvaluator::class, OnboardingCompleted::class );
		$this->share_with_tags( EnhancedConversionsOffEvaluator::class );
		$this->share_with_tags( TrackingOffEvaluator::class );
		$this->share_with_tags( ProductIssuesEvaluator::class, ServiceBasedMerchantState::class );
		$this->share_with_tags( SmallProductImagesEvaluator::class, ServiceBasedMerchantState::class, ProductImageSizeAudit::class );
		$this->share_with_tags( MpnMigrationAvailableEvaluator::class, wpdb::class, ServiceBasedMerchantState::class, AttributeManager::class );
		$this->share_with_tags( PaidOrdersEvaluator::class );
		$this->share_with_tags( ReadyButNoSalesEvaluator::class, WC::class );
		$this->share_with_tags( CouponsNotSyncedEvaluator::class, MerchantCenterService::class, TargetAudience::class );
		$this->share_with_tags( SalesNotGrowingEvaluator::class );
		$this->share_with_tags( PausedCampaignEvaluator::class, AdsCampaign::class );
		$this->share_with_tags( CampaignNoSalesEvaluator::class, AdsCampaign::class, AdsReport::class, AdsRecommendationsService::class );
		$this->share_with_tags( RecommendationsAvailableEvaluator::class, AdsRecommendationsService::class, AdsCampaign::class );
		$this->share_with_tags( BusinessProfileAvailableEvaluator::class, BusinessProfileConnection::class, OnboardingCompleted::class );
		$this->share_with_tags( TagManagerAvailableEvaluator::class, TagManagerConnection::class, OnboardingCompleted::class );
		$this->share_with_tags( SearchConsoleNotConnectedEvaluator::class, SearchConsoleConnection::class, OnboardingCompleted::class );
		$this->share_with_tags( CyoSurveySpendEvaluator::class, OnboardingCompleted::class, AdsReport::class );
		$this->share_with_tags( CyoSurveyNoSpendEvaluator::class, OnboardingCompleted::class, AdsReport::class );
	}
}
