<?php
declare( strict_types=1 );

namespace Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait;

use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\AssetFieldType;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\CallToActionType;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\CampaignStatus;
use Automattic\WooCommerce\GoogleListingsAndAds\API\Google\CampaignType;
use Automattic\WooCommerce\GoogleListingsAndAds\API\MicroTrait;
use Automattic\WooCommerce\GoogleListingsAndAds\Google\Ads\GoogleAdsClient;
use Exception;
use Google\Ads\GoogleAds\Util\V23\ResourceNames;
use Google\Ads\GoogleAds\V23\Common\LocationInfo;
use Google\Ads\GoogleAds\V23\Common\Metrics;
use Google\Ads\GoogleAds\V23\Common\Segments;
use Google\Ads\GoogleAds\V23\Common\TagSnippet;
use Google\Ads\GoogleAds\V23\Common\ImageAsset;
use Google\Ads\GoogleAds\V23\Common\TextAsset;
use Google\Ads\GoogleAds\V23\Common\CallToActionAsset;
use Google\Ads\GoogleAds\V23\Common\ImageDimension;
use Google\Ads\GoogleAds\V23\Common\YoutubeVideoAsset;
use Google\Ads\GoogleAds\V23\Enums\AccessRoleEnum\AccessRole;
use Google\Ads\GoogleAds\V23\Enums\CampaignStatusEnum\CampaignStatus as AdsCampaignStatus;
use Google\Ads\GoogleAds\V23\Enums\AdvertisingChannelTypeEnum\AdvertisingChannelType as AdsCampaignType;
use Google\Ads\GoogleAds\V23\Enums\AssetTypeEnum\AssetType;
use Google\Ads\GoogleAds\V23\Enums\TrackingCodePageFormatEnum\TrackingCodePageFormat;
use Google\Ads\GoogleAds\V23\Enums\TrackingCodeTypeEnum\TrackingCodeType;
use Google\Ads\GoogleAds\V23\Resources\BillingSetup;
use Google\Ads\GoogleAds\V23\Resources\Campaign;
use Google\Ads\GoogleAds\V23\Resources\Label;
use Google\Ads\GoogleAds\V23\Resources\Asset;
use Google\Ads\GoogleAds\V23\Resources\AssetGroup;
use Google\Ads\GoogleAds\V23\Resources\AssetGroupAsset;
use Google\Ads\GoogleAds\V23\Services\AssetGroupAssetOperation;
use Google\Ads\GoogleAds\V23\Resources\CampaignBudget;
use Google\Ads\GoogleAds\V23\Resources\CampaignCriterion;
use Google\Ads\GoogleAds\V23\Resources\Campaign\ShoppingSetting;
use Google\Ads\GoogleAds\V23\Resources\ConversionAction;
use Google\Ads\GoogleAds\V23\Resources\Customer;
use Google\Ads\GoogleAds\V23\Resources\CustomerUserAccess;
use Google\Ads\GoogleAds\V23\Resources\GeoTargetConstant;
use Google\Ads\GoogleAds\V23\Resources\Recommendation;
use Google\Ads\GoogleAds\V23\Resources\Recommendation\CampaignBudgetRecommendation;
use Google\Ads\GoogleAds\V23\Resources\Recommendation\CampaignBudgetRecommendation\CampaignBudgetRecommendationOption;
use Google\Ads\GoogleAds\V23\Resources\Recommendation\RecommendationImpact;
use Google\Ads\GoogleAds\V23\Resources\Recommendation\RecommendationMetrics;
use Google\Ads\GoogleAds\V23\Resources\ShoppingPerformanceView;
use Google\Ads\GoogleAds\V23\Services\Client\ConversionActionServiceClient;
use Google\Ads\GoogleAds\V23\Services\Client\CustomerServiceClient;
use Google\Ads\GoogleAds\V23\Services\Client\GoogleAdsServiceClient;
use Google\Ads\GoogleAds\V23\Services\Client\ProductLinkInvitationServiceClient;
use Google\Ads\GoogleAds\V23\Services\Client\RecommendationServiceClient;
use Google\Ads\GoogleAds\V23\Services\GenerateRecommendationsResponse;
use Google\Ads\GoogleAds\V23\Services\GoogleAdsRow;
use Google\Ads\GoogleAds\V23\Services\ListAccessibleCustomersResponse;
use Google\Ads\GoogleAds\V23\Services\MutateCampaignResult;
use Google\Ads\GoogleAds\V23\Services\MutateLabelResult;
use Google\Ads\GoogleAds\V23\Services\MutateConversionActionResult;
use Google\Ads\GoogleAds\V23\Services\MutateConversionActionsRequest;
use Google\Ads\GoogleAds\V23\Services\MutateConversionActionsResponse;
use Google\Ads\GoogleAds\V23\Services\MutateGoogleAdsRequest;
use Google\Ads\GoogleAds\V23\Services\MutateGoogleAdsResponse;
use Google\Ads\GoogleAds\V23\Services\MutateOperationResponse;
use Google\Ads\GoogleAds\V23\Services\MutateOperation;
use Google\Ads\GoogleAds\V23\Services\MutateAssetGroupResult;
use Google\Ads\GoogleAds\V23\Services\MutateAssetResult;
use Google\Ads\GoogleAds\V23\Services\SearchGoogleAdsResponse;
use Google\ApiCore\ApiException;
use Google\ApiCore\Page;
use Google\ApiCore\PagedListResponse;

/**
 * Trait GoogleAdsClient
 *
 * @package Automattic\WooCommerce\GoogleListingsAndAds\Tests\Tools\HelperTrait
 */
trait GoogleAdsClientTrait {

	use MicroTrait;

	/**
	 * Ads report queries received by the mocked search call, keyed by query type.
	 *
	 * @var string[]
	 */
	protected $ads_report_queries = [];

	/**
	 * Every Ads report query received by the mocked search call, keyed by query type, in order.
	 *
	 * @var array<string, string[]>
	 */
	protected $ads_report_query_log = [];

	/**
	 * Number of Ads report search calls received by the mocked search call.
	 *
	 * @var int
	 */
	protected $ads_report_search_count = 0;

	/** @var MockObject|ConversionActionServiceClient $conversion_action_service */
	protected $conversion_action_service;

	/** @var MockObject|CustomerServiceClient $customer_service */
	protected $customer_service;

	/** @var MockObject|GoogleAdsClient $client */
	protected $client;

	/** @var MockObject|RecommendationServiceClient $recommendation_service */
	protected $recommendation_service;

	/** @var MockObject|GoogleAdsServiceClient $service_client */
	protected $service_client;

	/** @var MockObject|\Google\Ads\GoogleAds\V23\Services\Client\AssetGenerationServiceClient $asset_generation_service */
	protected $asset_generation_service;

	/** @var int $ads_id */
	protected $ads_id;

	/**
	 * Generate a mocked GoogleAdsClient.
	 */
	protected function ads_client_setup() {
		$this->ads_id = 12345;

		$this->service_client = $this->createMock( GoogleAdsServiceClient::class );
		$this->client         = $this->createMock( GoogleAdsClient::class );
		$this->client->method( 'getGoogleAdsServiceClient' )->willReturn( $this->service_client );

		$this->customer_service = $this->createMock( CustomerServiceClient::class );
		$this->client->method( 'getCustomerServiceClient' )->willReturn( $this->customer_service );

		$this->conversion_action_service = $this->createMock( ConversionActionServiceClient::class );
		$this->client->method( 'getConversionActionServiceClient' )->willReturn( $this->conversion_action_service );

		$this->recommendation_service = $this->createMock( RecommendationServiceClient::class );
		$this->client->method( 'getRecommendationServiceClient' )->willReturn( $this->recommendation_service );

		$this->asset_generation_service = $this->getMockBuilder( \Google\Ads\GoogleAds\V23\Services\Client\AssetGenerationServiceClient::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'generateText', 'generateImages' ] )
			->getMock();
		$this->client->method( 'getAssetGenerationServiceClient' )->willReturn( $this->asset_generation_service );
	}

	/**
	 * Generates a mocked exception when an campaign is mutated.
	 *
	 * @param ApiException $exception
	 */
	protected function generate_campaign_mutate_mock_exception( ApiException $exception ) {
		$this->service_client->method( 'mutate' )->willThrowException( $exception );
	}

	/**
	 * Generate a mocked mutate campaign response.
	 * Asserts that set of operations contains an operation with the expected type.
	 *
	 * @param string $type         Mutation type we are expecting (create/update/remove).
	 * @param int    $campaign_id  Campaign ID we expect to see in the mutate result.
	 */
	protected function generate_campaign_mutate_mock( string $type, int $campaign_id ) {
		$campaign_result = $this->createMock( MutateCampaignResult::class );
		$campaign_result->method( 'getResourceName' )->willReturn(
			ResourceNames::forCampaign( $this->ads_id, $campaign_id )
		);

		$response = ( new MutateGoogleAdsResponse() )->setMutateOperationResponses(
			[
				( new MutateOperationResponse() )->setCampaignResult( $campaign_result ),
			]
		);

		$this->service_client->expects( $this->once() )
			->method( 'mutate' )
			->willReturnCallback(
				function ( MutateGoogleAdsRequest $request ) use ( $type, $response ) {
					$operations = $request->getMutateOperations();
					// Assert that the campaign operation is the right type.
					foreach ( $operations as $operation ) {
						if ( 'campaign_operation' === $operation->getOperation() ) {
							$operation = $operation->getCampaignOperation();
							$this->assertEquals( $type, $operation->getOperation() );
						}
					}

					return $response;
				}
			);
	}

	/**
	 * Generates a mocked exception when an AdsQuery run.
	 *
	 * @param ApiException $exception
	 */
	protected function generate_ads_query_mock_exception( ApiException $exception ) {
		$this->service_client->method( 'search' )->willThrowException( $exception );
	}

	/**
	 * Generates a mocked AdsQuery response with a list of mocked rows.
	 *
	 * @param GoogleAdsRow[] $rows
	 */
	protected function generate_ads_query_mock( array $rows ) {
		$list_response = $this->createMock( PagedListResponse::class );
		$list_response->method( 'iterateAllElements' )->willReturn( $rows );

		$this->service_client->method( 'search' )->willReturn( $list_response );
	}

	/**
	 * Generates a mocked AdsQuery response with a list of mocked rows.
	 *
	 * @param array $responses List of responses containing sets of GoogleAdsRow.
	 */
	protected function generate_ads_multiple_query_mock( array $responses ) {
		foreach ( $responses as $key => $rows ) {
			$responses[ $key ] = $this->createMock( PagedListResponse::class );
			$responses[ $key ]->method( 'iterateAllElements' )->willReturn( $rows );
		}

		$this->service_client->method( 'search' )->willReturnOnConsecutiveCalls( ...$responses );
	}

	/**
	 * Generates mocked AdsCampaignQuery and AdsCampaignCriterionQuery responses.
	 *
	 * @param array $campaigns_responses Set of campaign data to convert.
	 * @param array $campaign_criterion_responses Set of campaign criterion data to convert.
	 */
	protected function generate_ads_campaign_query_mock( array $campaigns_responses, $campaign_criterion_responses ) {
		$campaigns_row_mock          = array_map( [ $this, 'generate_campaign_row_mock' ], $campaigns_responses );
		$campaign_criterion_row_mock = array_map( [ $this, 'generate_campaign_criterion_row_mock' ], $campaign_criterion_responses );

		$list_response = $this->createMock( PagedListResponse::class );
		$list_response->method( 'iterateAllElements' )->willReturnOnConsecutiveCalls(
			$campaigns_row_mock,
			$campaign_criterion_row_mock
		);

		$response_object = $this->createMock( SearchGoogleAdsResponse::class );
		$response_object->method( 'getTotalResultsCount' )->willReturn( count( $campaigns_responses ) );

		$page = $this->createMock( Page::class );
		$page->method( 'getResponseObject' )->willReturn( $response_object );

		$list_response->method( 'getPage' )->willReturn( $page );

		$this->service_client
			->method( 'search' )->willReturn( $list_response );
	}

	protected function generate_label_query_mock( array $label_responses ) {
		$campaigns_row_mock = array_map( [ $this, 'generate_label_row_mock' ], $label_responses );

		$list_response = $this->createMock( PagedListResponse::class );
		$list_response->method( 'iterateAllElements' )->willReturnOnConsecutiveCalls(
			$campaigns_row_mock
		);

		$this->service_client
			->method( 'search' )->willReturn( $list_response );
	}

	/**
	 * Converts campaign data to a mocked GoogleAdsRow.
	 *
	 * @param array $data Campaign data to convert.
	 *
	 * @return GoogleAdsRow
	 */
	protected function generate_label_row_mock( array $data ): GoogleAdsRow {
		$label = $this->createMock( Label::class );
		$label->method( 'getId' )->willReturn( $data['id'] );
		$label->method( 'getName' )->willReturn( $data['name'] );

		return ( new GoogleAdsRow() )
			->setLabel( $label );
	}

	/**
	 * Generates a mocked empty labels response.
	 */
	protected function generate_mock_label_query_with_no_existing_labels() {
		$list_response = $this->createMock( PagedListResponse::class );
		$list_response->method( 'iterateAllElements' )->willReturn( [] );

		// Method search() will only being called once by AdsCampaignQuery
		// since there were no campaigns returned by AdsCampaignQuery, it
		// won't be calling AdsCampaignCriterionQuery then.
		$this->service_client->expects( $this->once() )
			->method( 'search' )->willReturn( $list_response );
	}

	/**
	 * Generate a mocked mutate campaign label response.
	 * Asserts that set of operations contains an operation with the expected type.
	 *
	 * @param int $campaign_id  Campaign ID we expect to see in the mutate result.
	 * @param int $label_id     Label ID we expect to see in the mutate result.
	 */
	protected function generate_campaign_label_mutate_mock( int $campaign_id, int $label_id ) {
		$label_result = $this->createMock( MutateLabelResult::class );
		$label_result->method( 'getResourceName' )->willReturn(
			ResourceNames::forLabel( $this->ads_id, $label_id )
		);

		$response = ( new MutateGoogleAdsResponse() )->setMutateOperationResponses(
			[
				( new MutateOperationResponse() )->setLabelResult( $label_result ),
			]
		);

		return $this->service_client->expects( $this->once() )
			->method( 'mutate' )
			->willReturnCallback(
				function ( MutateGoogleAdsRequest $request ) use ( $response, $label_id, $campaign_id ) {
					$operations = $request->getMutateOperations();
					$results    = [];

					// Assert that the label operation is the right type (create).
					foreach ( $operations as $operation ) {
						$results[ $operation->getOperation() ] = $operation;
					}

					$this->assertArrayHasKey( 'campaign_label_operation', $results );

					// If label ID is less than 0, means we are creating a new label. In this case, we expect 2 operations (create label and assign the label to the campaign).
					if ( $label_id < 0 ) {
						$this->assertEquals( 2, count( $operations ) );
						$this->assertArrayHasKey( 'label_operation', $results );
						$operation = $results['label_operation']->getLabelOperation();
						$label     = $operation->getCreate();
						$this->assertEquals( 'new-label', $label->getName() );
						$resource_name_label = ResourceNames::forLabel( $this->ads_id, $label_id );
						$this->assertEquals( $resource_name_label, $label->getResourceName() );

						$operation      = $results['campaign_label_operation']->getCampaignLabelOperation();
						$campaign_label = $operation->getCreate();
						$this->assertEquals( $resource_name_label, $campaign_label->getLabel() );
						$this->assertEquals( ResourceNames::forCampaign( $this->ads_id, $campaign_id ), $campaign_label->getCampaign() );

					} else {
						$this->assertEquals( 1, count( $operations ) );
						$operation           = $results['campaign_label_operation']->getCampaignLabelOperation();
						$campaign_label      = $operation->getCreate();
						$resource_name_label = ResourceNames::forLabel( $this->ads_id, $label_id );
						$this->assertEquals( $resource_name_label, $campaign_label->getLabel() );
						$this->assertEquals( ResourceNames::forCampaign( $this->ads_id, $campaign_id ), $campaign_label->getCampaign() );
					}

					return $response;
				}
			);
	}

	/**
	 * Generates a mocked empty campaigns response.
	 */
	protected function generate_ads_campaign_query_mock_with_no_campaigns() {
		$list_response = $this->createMock( PagedListResponse::class );
		$list_response->method( 'iterateAllElements' )->willReturn( [] );

		$response_object = $this->createMock( SearchGoogleAdsResponse::class );
		$response_object->method( 'getTotalResultsCount' )->willReturn( 0 );

		$page = $this->createMock( Page::class );
		$page->method( 'getResponseObject' )->willReturn( $response_object );

		$list_response->method( 'getPage' )->willReturn( $page );

		// Method search() will only be called once by AdsCampaignQuery
		// since there were no campaigns returned by AdsCampaignQuery, it
		// won't be calling AdsCampaignCriterionQuery then.
		$this->service_client->expects( $this->once() )
			->method( 'search' )->willReturn( $list_response );
	}

	/**
	 * Generates a mocked AdsCampaignBudgetQuery response.
	 *
	 * @param int $budget_id
	 */
	protected function generate_ads_campaign_budget_query_mock( int $budget_id ) {
		$campaign = $this->createMock( Campaign::class );
		$campaign->method( 'getCampaignBudget' )->willReturn(
			$this->generate_campaign_budget_resource_name( $budget_id )
		);

		$this->generate_ads_query_mock(
			[
				( new GoogleAdsRow() )->setCampaign( $campaign ),
			]
		);
	}

	/**
	 * Generates a mocked AdsBillingStatusQuery response.
	 *
	 * @param int $status
	 */
	protected function generate_ads_billing_status_query_mock( int $status ) {
		$billing_setup = $this->createMock( BillingSetup::class );
		$billing_setup->method( 'getStatus' )->willReturn( $status );

		$this->generate_ads_query_mock(
			[
				( new GoogleAdsRow() )->setBillingSetup( $billing_setup ),
			]
		);
	}

	/**
	 * Generates a mocked AdsAccountAccessQuery response.
	 *
	 * @param bool $has_access
	 */
	protected function generate_ads_access_query_mock( bool $has_access ) {
		$access = $this->createMock( CustomerUserAccess::class );
		$access->method( 'getAccessRole' )->willReturn(
			$has_access ? AccessRole::ADMIN : AccessRole::UNKNOWN
		);

		$this->generate_ads_query_mock(
			[
				( new GoogleAdsRow() )->setCustomerUserAccess( $access ),
			]
		);
	}

	/**
	 * Converts campaign data to a mocked GoogleAdsRow.
	 *
	 * @param array $data Campaign data to convert.
	 *
	 * @return GoogleAdsRow
	 */
	protected function generate_campaign_row_mock( array $data ): GoogleAdsRow {
		$setting = $this->createMock( ShoppingSetting::class );
		$setting->method( 'getFeedLabel' )->willReturn( $data['country'] );

		$start_date = $data['start_date'] ?? null;
		$campaign   = $this->createMock( Campaign::class );
		$campaign->method( 'getId' )->willReturn( $data['id'] );
		$campaign->method( 'getName' )->willReturn( $data['name'] );
		$campaign->method( 'getStatus' )->willReturn( CampaignStatus::number( $data['status'] ) );
		$campaign->method( 'getAdvertisingChannelType' )->willReturn( CampaignType::number( $data['type'] ) );
		$campaign->method( 'getShoppingSetting' )->willReturn( $setting );
		$campaign->method( 'hasStartDateTime' )->willReturn( $start_date !== null && $start_date !== '' );
		$campaign->method( 'getStartDateTime' )->willReturn( $start_date !== null && $start_date !== '' ? $start_date : '' );
		$campaign->method( 'getBrandGuidelinesEnabled' )->willReturn( $data['brand_guidelines_enabled'] ?? false );

		$budget = $this->createMock( CampaignBudget::class );
		$budget->method( 'getAmountMicros' )->willReturn( $this->to_micro( $data['amount'] ) );

		return ( new GoogleAdsRow() )
			->setCampaign( $campaign )
			->setCampaignBudget( $budget );
	}

	/**
	 * Converts campaign criterion data to a mocked GoogleAdsRow.
	 *
	 * @param array $data Campaign criterion data to convert.
	 *
	 * @return GoogleAdsRow
	 */
	protected function generate_campaign_criterion_row_mock( array $data ): GoogleAdsRow {
		$campaign = $this->createMock( Campaign::class );
		$campaign->method( 'getId' )->willReturn( $data['campaign_id'] );

		$location_info = $this->createMock( LocationInfo::class );
		$location_info->method( 'getGeoTargetConstant' )->willReturn( $data['geo_target_constant'] );

		$campaign_criterion = $this->createMock( CampaignCriterion::class );
		$campaign_criterion->method( 'getLocation' )->willReturn( $location_info );

		return ( new GoogleAdsRow() )
			->setCampaign( $campaign )
			->setCampaignCriterion( $campaign_criterion );
	}

	/**
	 * Generates a campaign resource name.
	 *
	 * @param int $campaign_id
	 */
	protected function generate_campaign_resource_name( int $campaign_id ) {
		return ResourceNames::forCampaign( $this->ads_id, $campaign_id );
	}

	/**
	 * Generates a campaign budget resource name.
	 *
	 * @param int $budget_id
	 */
	protected function generate_campaign_budget_resource_name( int $budget_id ) {
		return ResourceNames::forCampaignBudget( $this->ads_id, $budget_id );
	}

	/**
	 * Generates an ad group resource name.
	 *
	 * @param int $ad_group_id
	 */
	protected function generate_ad_group_resource_name( int $ad_group_id ) {
		return ResourceNames::forAdGroup( $this->ads_id, $ad_group_id );
	}

	/**
	 * Generates an asset group resource name.
	 *
	 * @param int $asset_group_id
	 */
	protected function generate_asset_group_resource_name( int $asset_group_id ) {
		return ResourceNames::forAssetGroup( $this->ads_id, $asset_group_id );
	}

	/**
	 * Generates an asset resource name.
	 *
	 * @param int $asset_id
	 */
	protected function generate_asset_resource_name( int $asset_id ) {
		return ResourceNames::forAsset( $this->ads_id, $asset_id );
	}

	/**
	 * Generates a list of mocked AdsAccountQuery responses.
	 *
	 * @param array $customers List of customer data to mock.
	 */
	protected function generate_customers_mock( array $customers ) {
		foreach ( $customers as $key => $data ) {
			$customer = $this->createMock( Customer::class );
			if ( isset( $data['id'] ) ) {
				$customer->method( 'getId' )->willReturn( $data['id'] );
			}
			if ( isset( $data['name'] ) ) {
				$customer->method( 'getDescriptiveName' )->willReturn( $data['name'] );
			}
			if ( isset( $data['manager'] ) ) {
				$customer->method( 'getManager' )->willReturn( $data['manager'] );
			}
			if ( isset( $data['test_account'] ) ) {
				$customer->method( 'getTestAccount' )->willReturn( $data['test_account'] );
			}
			if ( isset( $data['currency'] ) ) {
				$customer->method( 'getCurrencyCode' )->willReturn( $data['currency'] );
			}
			$customers[ $key ] = [ ( new GoogleAdsRow() )->setCustomer( $customer ) ];
		}

		$this->generate_ads_multiple_query_mock( $customers );
	}

	/**
	 * Generates a list of mocked customers resource names.
	 *
	 * @param array $mocked_list
	 */
	protected function generate_customer_list_mock( array $mocked_list ) {
		$customers = $this->createMock( ListAccessibleCustomersResponse::class );
		$customers->method( 'getResourceNames' )->willReturn( $mocked_list );

		$this->customer_service->method( 'listAccessibleCustomers' )->willReturn( $customers );
	}

	/**
	 * Generates a mocked exception when a list of customers is requested.
	 *
	 * @param ApiException $exception
	 */
	protected function generate_customer_list_mock_exception( ApiException $exception ) {
		$this->customer_service->method( 'listAccessibleCustomers' )->willThrowException( $exception );
	}

	/**
	 * Generates a mocked Merchant Center link.
	 *
	 * @param array $links
	 */
	protected function generate_mc_link_mock( array $links ) {
		$mc_link_service = $this->createMock( ProductLinkInvitationServiceClient::class );
		$this->client->method( 'getProductLinkInvitationServiceClient' )->willReturn( $mc_link_service );

		$links = array_map(
			function ( $link ) {
				return ( new GoogleAdsRow() )->setProductLinkInvitation( $link );
			},
			$links
		);

		$this->generate_ads_query_mock( $links );
		return $mc_link_service;
	}

	/**
	 * Generate a mocked mutate conversion action response.
	 * Asserts that set of operations contains an operation with the expected type.
	 *
	 * @param string $type      Mutation type we are expecting (create/update/remove).
	 * @param int    $action_id Conversion Action ID.
	 */
	protected function generate_conversion_action_mutate_mock( string $type, int $action_id ) {
		$result = $this->createMock( MutateConversionActionResult::class );
		$result->method( 'getResourceName' )->willReturn(
			ResourceNames::forConversionAction( $this->ads_id, $action_id )
		);

		$response = ( new MutateConversionActionsResponse() )->setResults( [ $result ] );

		$this->conversion_action_service->expects( $this->once() )
			->method( 'mutateConversionActions' )
			->willReturnCallback(
				function ( MutateConversionActionsRequest $request ) use ( $type, $response ) {
					$operations = $request->getOperations();
					// Assert that the operation is the right type.
					foreach ( $operations as $operation ) {
						if ( 'conversion_action_operation' === $operation->getOperation() ) {
							$operation = $operation->getConversionActionOperation();
							$this->assertEquals( $type, $operation->getOperation() );
						}
					}

					return $response;
				}
			);
	}

	/**
	 * Creates a mocked AdsConversionActionQuery response.
	 *
	 * @param array $data Conversion Action data.
	 */
	protected function generate_conversion_action_query_mock( array $data ) {
		$tag = $this->createMock( TagSnippet::class );
		$tag->method( 'getType' )->willReturn( TrackingCodeType::WEBPAGE );
		$tag->method( 'getPageFormat' )->willReturn( TrackingCodePageFormat::HTML );
		$tag->method( 'getEventSnippet' )->willReturn( $data['snippet'] );

		$conversion_action = $this->createMock( ConversionAction::class );
		$conversion_action->method( 'getId' )->willReturn( $data['id'] );
		$conversion_action->method( 'getName' )->willReturn( $data['name'] );
		$conversion_action->method( 'getStatus' )->willReturn( $data['status'] );
		$conversion_action->method( 'getTagSnippets' )->willReturn( [ $tag ] );

		$this->generate_ads_query_mock(
			[
				( new GoogleAdsRow() )->setConversionAction( $conversion_action ),
			]
		);
	}

	/**
	 * Generates a mocked exception when a ConversionAction is mutated.
	 *
	 * @param Exception $exception
	 */
	protected function generate_conversion_action_mutate_exception( Exception $exception ) {
		$this->conversion_action_service->method( 'mutateConversionActions' )->willThrowException( $exception );
	}

	/**
	 * Generates mocked responses for the Ads report queries.
	 *
	 * AdsReport runs up to three queries per report (table, totals and intervals), so the
	 * mocked search call returns the rows for whichever query it receives, based on the
	 * columns in its SELECT clause. The last query string of each type is recorded in
	 * $ads_report_queries, and every query string in $ads_report_query_log. When a query
	 * filters by product or campaign IDs, only the rows for those IDs are returned.
	 *
	 * @param array $responses {
	 *     Mocked responses, keyed by query type.
	 *
	 *     @type array  $table         Table rows (segmented by product or campaign).
	 *     @type array  $totals        Totals rows (no product, campaign or date segment).
	 *     @type array  $intervals     Interval rows (segmented by date only).
	 *     @type string $next_page     Next page token for the table query.
	 *     @type array  $total_results Total results count per query type, e.g. [ 'table' => 5 ].
	 *     @type array  $exceptions    Exceptions to throw instead of returning rows, keyed by query
	 *                                 type and then by the call number of that type, starting at 1.
	 *                                 E.g. [ 'intervals' => [ 2 => $exception ] ].
	 * }
	 * @param array $args Report arguments.
	 */
	protected function generate_ads_report_query_mock( array $responses, array $args = [] ) {
		$this->ads_report_queries      = [];
		$this->ads_report_query_log    = [];
		$this->ads_report_search_count = 0;

		$this->service_client->method( 'search' )->willReturnCallback(
			function ( $request ) use ( $responses, $args ) {
				$query = $request->getQuery();
				$type  = $this->get_ads_report_query_type( $query );

				$this->ads_report_queries[ $type ]     = $query;
				$this->ads_report_query_log[ $type ][] = $query;
				++$this->ads_report_search_count;

				$call_number = count( $this->ads_report_query_log[ $type ] );
				if ( isset( $responses['exceptions'][ $type ][ $call_number ] ) ) {
					throw $responses['exceptions'][ $type ][ $call_number ];
				}

				// Like Google Ads, only return the rows for the product or campaign IDs in the
				// WHERE clause.
				$rows = $responses[ $type ] ?? [];
				if ( preg_match( '/(segments\.product_item_id|campaign\.id) IN \(([^)]*)\)/', $query, $matches ) ) {
					$ids  = array_map(
						function ( $id ) {
							return trim( $id, "' " );
						},
						explode( ',', $matches[2] )
					);
					$rows = array_values(
						array_filter(
							$rows,
							function ( $row ) use ( $ids ) {
								if ( isset( $row['segments']['productItemId'] ) ) {
									return in_array( $row['segments']['productItemId'], $ids, true );
								}

								return ! isset( $row['campaign']['id'] ) || in_array( (string) $row['campaign']['id'], $ids, true );
							}
						)
					);
				}

				// Only the intervals query is segmented by date.
				$row_args = $args;
				if ( 'intervals' !== $type ) {
					unset( $row_args['interval'] );
				}

				$next_page = 'table' === $type ? ( $responses['next_page'] ?? '' ) : '';
				$response  = new SearchGoogleAdsResponse(
					[ 'total_results_count' => $responses['total_results'][ $type ] ?? 0 ]
				);

				$page = $this->createMock( Page::class );
				$page->method( 'hasNextPage' )->willReturn( ! empty( $next_page ) );
				$page->method( 'getNextPageToken' )->willReturn( $next_page );
				$page->method( 'getResponseObject' )->willReturn( $response );
				$page->method( 'getIterator' )->willReturn(
					array_map(
						function ( $row ) use ( $row_args ) {
							return $this->generate_report_row_mock( $row, $row_args );
						},
						$rows
					)
				);

				$report = $this->createMock( PagedListResponse::class );
				$report->method( 'getPage' )->willReturn( $page );

				return $report;
			}
		);
	}

	/**
	 * Get the type of Ads report query (table, intervals or totals) from its SELECT clause.
	 *
	 * @param string $query GAQL query.
	 *
	 * @return string
	 */
	protected function get_ads_report_query_type( string $query ): string {
		$select = strstr( $query, ' FROM ', true );

		if ( preg_match( '/segments\.product_title|campaign\.name/', $select ) ) {
			return 'table';
		}

		if ( preg_match( '/segments\.(date|week|month|quarter|year)\b/', $select ) ) {
			return 'intervals';
		}

		return 'totals';
	}

	/**
	 * Converts report data to a mocked GoogleAdsRow.
	 *
	 * @param array $row  Report row to convert.
	 * @param array $args Report arguments.
	 *
	 * @return GoogleAdsRow
	 */
	protected function generate_report_row_mock( array $row, array $args ): GoogleAdsRow {
		$ads_row = new GoogleAdsRow();

		if ( ! empty( $row['campaign'] ) ) {
			$campaign = $this->createMock( Campaign::class );
			$campaign->method( 'getId' )->willReturn( $row['campaign']['id'] );
			$campaign->method( 'getName' )->willReturn( $row['campaign']['name'] );
			$campaign->method( 'getStatus' )->willReturn( AdsCampaignStatus::value( $row['campaign']['status'] ) );
			$campaign->method( 'getAdvertisingChannelType' )->willReturn( AdsCampaignType::value( $row['campaign']['type'] ) );
			$ads_row->setCampaign( $campaign );

			// Mock data for ShoppingPerformanceView
			$shopping_performance_view = $this->createMock( ShoppingPerformanceView::class );
			$ads_row->setShoppingPerformanceView( $shopping_performance_view );
		}

		if ( ! empty( $row['metrics'] ) && ! empty( $args['fields'] ) ) {
			$ads_row->setMetrics(
				$this->generate_report_metrics_mock( $row['metrics'], $args['fields'] )
			);
		}

		if ( ! empty( $row['segments'] ) ) {
			$segments = $this->createMock( Segments::class );

			if ( ! empty( $row['segments']['productItemId'] ) ) {
				$segments->method( 'getProductItemId' )->willReturn( $row['segments']['productItemId'] );
			}

			if ( ! empty( $row['segments']['productTitle'] ) ) {
				$segments->method( 'getProductTitle' )->willReturn( $row['segments']['productTitle'] );
			}

			if ( ! empty( $args['interval'] ) ) {
				switch ( $args['interval'] ) {
					case 'day':
						$segments->method( 'getDate' )->willReturn( $row['segments']['date'] );
						break;
					case 'week':
						$segments->method( 'getWeek' )->willReturn( $row['segments']['week'] );
						break;
					case 'month':
						$segments->method( 'getMonth' )->willReturn( $row['segments']['month'] );
						break;
					case 'quarter':
						$segments->method( 'getQuarter' )->willReturn( $row['segments']['quarter'] );
						break;
					case 'year':
						$segments->method( 'getYear' )->willReturn( $row['segments']['year'] );
						break;
				}
			}

			$ads_row->setSegments( $segments );
		}

		return $ads_row;
	}

	/**
	 * Return a mocked segment to include in the report row.
	 *
	 * @param array $data
	 * @param array $fields
	 * @return Segments
	 */
	protected function generate_report_metrics_mock( array $data, array $fields ): Metrics {
		$metrics = $this->createMock( Metrics::class );

		foreach ( $fields as $field ) {
			switch ( $field ) {
				case 'clicks':
					$metrics->method( 'getClicks' )->willReturn( $data['clicks'] );
					break;
				case 'impressions':
					$metrics->method( 'getImpressions' )->willReturn( $data['impressions'] );
					break;
				case 'spend':
					$metrics->method( 'getCostMicros' )->willReturn( $data['costMicros'] );
					break;
				case 'sales':
					$metrics->method( 'getConversionsValue' )->willReturn( $data['conversionsValue'] );
					break;
				case 'conversions':
					$metrics->method( 'getConversions' )->willReturn( $data['conversions'] );
					break;
			}
		}

		return $metrics;
	}

	/**
	 * Converts asset group data to a mocked GoogleAdsRow.
	 *
	 * @param array $data AssetGroupAsset data to convert.
	 *
	 * @return GoogleAdsRow
	 */
	protected function generate_asset_group_row_mock( array $data ): GoogleAdsRow {
		$asset_group = $this->createMock( AssetGroup::class );
		$asset_group->method( 'getId' )->willReturn( $data['id'] );
		$asset_group->method( 'getFinalUrls' )->willReturn( new \ArrayIterator( [ $data['final_url'] ] ) );
		$asset_group->method( 'getPath1' )->willReturn( $data['display_url_path'][0] ?? '' );
		$asset_group->method( 'getPath2' )->willReturn( $data['display_url_path'] [1] ?? '' );

		return ( new GoogleAdsRow() )->setAssetGroup( $asset_group );
	}

	/**
	 * Generates mocked AdsAssetGroupQuery response.
	 *
	 * @param array $asset_group_responses Set of campaign data to convert.
	 */
	protected function generate_ads_asset_groups_query_mock( array $asset_group_responses ) {
		$asset_group_row_mock = array_map( [ $this, 'generate_asset_group_row_mock' ], $asset_group_responses );
		$page                 = $this->createMock( Page::class );

		$page->method( 'getIterator' )->willReturn( $asset_group_row_mock );

		$list_response = $this->createMock( PagedListResponse::class );
		$list_response->method( 'getPage' )->willReturn(
			$page
		);
		// Stub for get_campaign_info_by_asset_group_id() which uses iterateAllElements().
		$list_response->method( 'iterateAllElements' )->willReturn( [] );

		$this->service_client->method( 'search' )->willReturn( $list_response );
	}


	/**
	 * Converts asset group assets data to a mocked GoogleAdsRow.
	 *
	 * @param array $data AssetGroupAsset data to convert.
	 *
	 * @return GoogleAdsRow
	 */
	protected function generate_asset_group_asset_row_mock( array $data ): GoogleAdsRow {
		$asset_group_asset = $this->createMock( AssetGroupAsset::class );
		$asset_group_asset->method( 'getFieldType' )->willReturn( $data['field_type'] );

		$asset_group = $this->createMock( AssetGroup::class );
		$asset_group->method( 'getId' )->willReturn( $data['asset_group_id'] );
		$asset_group->method( 'getPath1' )->willReturn( $data['path1'] ?? '' );
		$asset_group->method( 'getPath2' )->willReturn( $data['path2'] ?? '' );

		return ( new GoogleAdsRow() )
			->setAssetGroupAsset( $asset_group_asset )
			->setAssetGroup( $asset_group );
	}

	/**
	 * Generates mocked AdsAssetGroupAssetQuery response.
	 *
	 * @param array $asset_group_asset_responses Set of campaign data to convert.
	 */
	protected function generate_ads_asset_group_asset_query_mock( array $asset_group_asset_responses ) {
		$asset_group_asset_row_mock = array_map( [ $this, 'generate_asset_group_asset_row_mock' ], $asset_group_asset_responses );

		$list_response = $this->createMock( PagedListResponse::class );
		$list_response->method( 'iterateAllElements' )->willReturn(
			$asset_group_asset_row_mock
		);

		$this->service_client->method( 'search' )->willReturn( $list_response );
	}

	/**
	 * Generate a mocked mutate asset group response.
	 * Asserts that set of operations contains an operation with the expected type.
	 *
	 * @param string $type            Mutation type we are expecting (create/update/remove).
	 * @param int    $asset_group_id  Asset Group ID we expect to see in the mutate result.
	 * @param bool   $include_assets  Whether to include assets in the mutate result.
	 */
	protected function generate_asset_group_mutate_mock( string $type, int $asset_group_id, bool $include_assets = false ) {
		$asset_group_result = $this->createMock( MutateAssetGroupResult::class );
		$asset_group_result->method( 'getResourceName' )->willReturn(
			ResourceNames::forAssetGroup( $this->ads_id, $asset_group_id )
		);

		$response = ( new MutateGoogleAdsResponse() )->setMutateOperationResponses(
			[
				( new MutateOperationResponse() )->setAssetGroupResult( $asset_group_result ),
			]
		);

		$this->service_client->expects( $this->once() )
			->method( 'mutate' )
			->willReturnCallback(
				function ( MutateGoogleAdsRequest $request ) use ( $type, $response, $include_assets ) {
					$operations       = $request->getMutateOperations();
					$operations_names = [];

					if ( $type === 'update' && count( $operations ) ) {
						// The first operation should be always be the asset group operation.
						$this->assertEquals( 'asset_group_operation', $operations[0]->getOperation() );
					}

					// Assert that the asset group operation is the right type.
					foreach ( $operations as $operation ) {
							$operation_name = $operation->getOperation();
						if ( 'asset_group_operation' === $operation_name ) {
							$asset_group_operation = $operation->getAssetGroupOperation();
							$this->assertEquals( $type, $asset_group_operation->getOperation() );
						}
						if ( 'asset_group_listing_group_filter_operation' === $operation_name ) {
							$asset_group_listing_group_filter_operation = $operation->getAssetGroupListingGroupFilterOperation();
							$this->assertEquals( $type, $asset_group_listing_group_filter_operation->getOperation() );
						}
						$operations_names[] = $operation_name;
					}

					if ( $type === 'create' ) {
						$this->assertEquals( 2, count( $operations_names ) );
						$this->assertContains( 'asset_group_operation', $operations_names );
						$this->assertContains( 'asset_group_listing_group_filter_operation', $operations_names );
					}
					if ( $type === 'update' ) {
						$this->assertContains( 'asset_group_operation', $operations_names );
						if ( $include_assets ) {
							$this->assertContains( 'asset_group_asset_operation', $operations_names );
						}
					}

					return $response;
				}
			);
	}

	/**
	 * Generates a mocked exception when an resource is mutated.
	 *
	 * @param ApiException $exception
	 */
	protected function generate_mutate_mock_exception( ApiException $exception ) {
		$this->service_client->method( 'mutate' )->willThrowException( $exception );
	}

	/**
	 * Generates a Asset resource.
	 *
	 * @param array $asset The asset data.
	 * @return Asset|null The generated asset.
	 */
	protected function generate_asset( $asset ) {
		$ads_asset = new Asset();

		switch ( $asset['field_type'] ) {
			case AssetFieldType::LOGO:
			case AssetFieldType::MARKETING_IMAGE:
			case AssetFieldType::SQUARE_MARKETING_IMAGE:
				$image_asset = new ImageAsset( [ 'data' => $asset['content'] ] );
				$image_asset->setFullSize(
					new ImageDimension(
						[
							'url' => $asset['content'],
						]
					)
				);
				$ads_asset->setImageAsset( $image_asset );
				$ads_asset->setType( AssetType::IMAGE );
				return $ads_asset;
			case AssetFieldType::HEADLINE:
			case AssetFieldType::LONG_HEADLINE:
			case AssetFieldType::DESCRIPTION:
			case AssetFieldType::BUSINESS_NAME:
				$ads_asset->setTextAsset( new TextAsset( [ 'text' => $asset['content'] ] ) );
				$ads_asset->setType( AssetType::TEXT );
				return $ads_asset;
			case AssetFieldType::CALL_TO_ACTION_SELECTION:
				$ads_asset->setCallToActionAsset( new CallToActionAsset( [ 'call_to_action' => CallToActionType::number( $asset['content'] ) ] ) );
				$ads_asset->setType( AssetType::CALL_TO_ACTION );
				return $ads_asset;
			case AssetFieldType::YOUTUBE_VIDEO:
				$ads_asset->setYoutubeVideoAsset( new YoutubeVideoAsset( [ 'youtube_video_id' => $asset['content'] ] ) );
				$ads_asset->setType( AssetType::YOUTUBE_VIDEO );
				return $ads_asset;
			default:
				return null;
		}
	}

	/**
	 * Generates Assets GoogleAdsRow.
	 *
	 * @param array $data AssetGroupAsset data to convert.
	 *
	 * @return GoogleAdsRow
	 */
	public function generate_asset_row_mock( array $data ): GoogleAdsRow {
		$asset = $this->generate_asset( $data );
		$asset->setId( $data['id'] );
		return ( new GoogleAdsRow() )->setAsset( $asset );
	}

	/**
	 * Generate a mocked mutate asset response.
	 * Asserts that set of operations contains an operation with the expected type and content.
	 *
	 * @param string $type   Mutation type we are expecting (create/update/remove).
	 * @param array  $asset  The asset to see in the mutate result.
	 */
	protected function generate_asset_mutate_mock( string $type, array $asset ) {
		$asset_result = $this->createMock( MutateAssetResult::class );
		$asset_result->method( 'getResourceName' )->willReturn(
			$this->generate_asset_resource_name( $asset['id'] )
		);

		$response = ( new MutateGoogleAdsResponse() )->setMutateOperationResponses(
			[
				( new MutateOperationResponse() )->setAssetResult( $asset_result ),
			]
		);

		$this->service_client->expects( $this->once() )
			->method( 'mutate' )
			->willReturnCallback(
				function ( MutateGoogleAdsRequest $request ) use ( $type, $response, $asset ) {
					$operations = $request->getMutateOperations();
					// Assert that the asset group operation is the right type.
					$operations_names = [];
					foreach ( $operations as $operation ) {
						$operations_names[] = $operation->getOperation();
						if ( 'asset_operation' === $operation->getOperation() ) {
							$asset_operation = $operation->getAssetOperation();
							$this->assertEquals( $type, $asset_operation->getOperation() );
							$this->assertEquals( $this->get_expected_asset_content( $asset ), $this->get_asset_content( $asset_operation->getCreate(), $asset['field_type'] ) );
						}
					}

					$this->assertContains( 'asset_operation', $operations_names );

					return $response;
				}
			);
	}

	protected function generate_asset_batch_mutate_mock( $matcher, $asset_batches_callback ) {
		$this->service_client->expects( $matcher )
		->method( 'mutate' )
		->willReturnCallback(
			function ( MutateGoogleAdsRequest $request ) use ( $matcher, $asset_batches_callback ) {
				$responses  = [];
				$operations = $request->getMutateOperations();
				$asset_batches_callback( $matcher, $operations );

				foreach ( $operations as $operation ) {
					$asset_result = $this->createMock( MutateAssetResult::class );
					$asset_result->method( 'getResourceName' )->willReturn(
						$operation->getAssetOperation()->getCreate()->getResourceName()
					);
					$responses[] = ( new MutateOperationResponse() )->setAssetResult( $asset_result );
				}

				return ( new MutateGoogleAdsResponse() )->setMutateOperationResponses(
					$responses
				);
			}
		);
	}

	/**
	 * Returns the content get_asset_content() reads back for an asset. Image assets are named after the image URL's file name.
	 *
	 * @param array $asset The asset data, with field_type and content.
	 *
	 * @return string
	 */
	protected function get_expected_asset_content( array $asset ): string {
		switch ( $asset['field_type'] ) {
			case AssetFieldType::LOGO:
			case AssetFieldType::MARKETING_IMAGE:
			case AssetFieldType::SQUARE_MARKETING_IMAGE:
				return basename( $asset['content'] );
			default:
				return (string) $asset['content'];
		}
	}

	/**
	 * Returns the asset content for the given row.
	 *
	 * @param Asset  $asset Data row returned from a query request.
	 * @param string $field_type The field type of the asset.
	 *
	 * @return string The asset content.
	 */
	protected function get_asset_content( Asset $asset, string $field_type ): string {
		switch ( $field_type ) {
			case AssetFieldType::LOGO:
			case AssetFieldType::MARKETING_IMAGE:
			case AssetFieldType::SQUARE_MARKETING_IMAGE:
				return $asset->getName();
			case AssetFieldType::HEADLINE:
			case AssetFieldType::LONG_HEADLINE:
			case AssetFieldType::DESCRIPTION:
			case AssetFieldType::BUSINESS_NAME:
				return $asset->getTextAsset()->getText();
			case AssetFieldType::CALL_TO_ACTION_SELECTION:
				// When CallToActionType::UNSPECIFIED is returned, does not have a CallToActionAsset.
				if ( ! $asset->getCallToActionAsset() ) {
					return CallToActionType::UNSPECIFIED;
				}
				return CallToActionType::label( $asset->getCallToActionAsset()->getCallToAction() );
			case AssetFieldType::YOUTUBE_VIDEO:
				return $asset->getYoutubeVideoAsset()->getYoutubeVideoId();
			default:
				return '';
		}
	}

	/**
	 * Generate create asset group asset operations
	 *
	 * @param array $asset_group_assets list of assets group assets
	 * @return array list of asset group asset operations
	 */
	private function generate_create_asset_group_asset_operations( $asset_group_assets = [] ): array {
		$asset_group_asset_operations = [];

		foreach ( $asset_group_assets as $asset_group ) {

			$operation             = new AssetGroupAssetOperation();
			$new_asset_group_asset = new AssetGroupAsset(
				[
					'asset'       => $asset_group['asset_id'],
					'asset_group' => ResourceNames::forAssetGroup( $this->options->get_ads_id(), $asset_group['asset_group_id'] ),
					'field_type'  => AssetFieldType::number( $asset_group['field_type'] ),
				]
			);

			$asset_group_asset_operations[] = ( new MutateOperation() )->setAssetGroupAssetOperation( $operation->setCreate( $new_asset_group_asset ) );
		}

		return $asset_group_asset_operations;
	}

	/**
	 * Generates a list of mocked recommendations.
	 *
	 * @param array $mocked_list
	 * @param mixed $return_other_recommendation_type
	 */
	protected function generate_recommendations_mock( array $mocked_list, $return_other_recommendation_type = false ) {
		if ( empty( $mocked_list ) ) {
			$recommendation_list = [];
		} elseif ( $return_other_recommendation_type ) {
			$recommendation = $this->createMock( Recommendation::class );
			$recommendation->method( 'getCampaignBudgetRecommendation' )->willReturn( null );
			$recommendation_list = [ $recommendation ];
		} else {
			$budget_options = [];
			foreach ( $mocked_list as $mock ) {
				$metrics = $this->createMock( RecommendationMetrics::class );
				$metrics->method( 'getCostMicros' )->willReturn( $this->to_micro( $mock['metrics']['cost'] ) );
				$metrics->method( 'getConversions' )->willReturn( $mock['metrics']['conversions'] );
				$metrics->method( 'getConversionsValue' )->willReturn( $mock['metrics']['conversions_value'] );

				$impact = $this->createMock( RecommendationImpact::class );
				$impact->method( 'getPotentialMetrics' )->willReturn( $metrics );

				$budget_option = $this->createMock( CampaignBudgetRecommendationOption::class );
				$budget_option->method( 'getBudgetAmountMicros' )->willReturn( $this->to_micro( $mock['daily_budget'] ) );
				$budget_option->method( 'getImpact' )->willReturn( $impact );

				$budget_options[] = $budget_option;
			}

			$budget_recommendation = $this->createMock( CampaignBudgetRecommendation::class );
			$budget_recommendation->method( 'getBudgetOptions' )->willReturn( $budget_options );
			$budget_recommendation->method( 'getRecommendedBudgetAmountMicros' )->willReturn( $this->to_micro( $mocked_list[0]['daily_budget'] ) );

			$recommendation = $this->createMock( Recommendation::class );
			$recommendation->method( 'getCampaignBudgetRecommendation' )->willReturn( $budget_recommendation );
			$recommendation_list = [ $recommendation ];
		}

		$recommendations = $this->createMock( GenerateRecommendationsResponse::class );
		$recommendations->method( 'getRecommendations' )->willReturn( $recommendation_list );

		$this->recommendation_service->method( 'generateRecommendations' )->willReturn( $recommendations );
	}

	/**
	 * Generates a mocked exception when recommendations are requested.
	 *
	 * @param ApiException $exception
	 */
	protected function generate_recommendations_mock_exception( ApiException $exception ) {
		$this->recommendation_service->method( 'generateRecommendations' )->willThrowException( $exception );
	}

	/**
	 * Generates a mocked response for location IDs.
	 *
	 * @param array $locations List of locations.
	 */
	protected function generate_location_ids_mock( array $locations ) {
		foreach ( $locations as $id => $location ) {
			$geo_target = $this->createMock( GeoTargetConstant::class );
			$geo_target->method( 'getId' )->willReturn( $id );
			$geo_target->method( 'getCountryCode' )->willReturn( $location );

			$locations[ $id ] = ( new GoogleAdsRow() )->setGeoTargetConstant( $geo_target );
		}

		$this->generate_ads_query_mock( array_values( $locations ) );
	}

	/**
	 * Generates a mocked asset create operation.
	 *
	 * @param integer $asset_id The asset ID.
	 * @param string  $field_type The asset field type.
	 * @param string  $content The asset content.
	 * @return MutateOperation
	 */
	protected function generate_asset_create_operation( int $asset_id, string $field_type, string $content ): MutateOperation {
		$asset = $this->generate_asset(
			[
				'field_type' => $field_type,
				'content'    => $content,
			]
		);

		$asset->setResourceName(
			$this->generate_asset_resource_name( $asset_id )
		);

		return ( new MutateOperation() )->setAssetOperation(
			( new \Google\Ads\GoogleAds\V23\Services\AssetOperation() )
				->setCreate( $asset )
		);
	}

	/**
	 * Generates a mocked response for text asset generation.
	 *
	 * @param array $text_assets Array of text assets with 'text' and 'type' keys (type in lowercase like 'headline').
	 */
	protected function generate_text_assets_mock( array $text_assets ) {
		$type_mapping = [
			'headline'      => AssetFieldType::HEADLINE,
			'long_headline' => AssetFieldType::LONG_HEADLINE,
			'description'   => AssetFieldType::DESCRIPTION,
		];

		$text_asset_objects = [];
		foreach ( $text_assets as $asset ) {
			$text_asset = $this->createMock( \Google\Ads\GoogleAds\V23\Services\GeneratedText::class );
			$text_asset->method( 'getText' )->willReturn( $asset['text'] );
			$type_label  = $type_mapping[ $asset['type'] ] ?? AssetFieldType::HEADLINE;
			$type_number = AssetFieldType::number( $type_label );
			$text_asset->method( 'getAssetFieldType' )->willReturn( $type_number );
			$text_asset_objects[] = $text_asset;
		}

		$response = $this->createMock( \Google\Ads\GoogleAds\V23\Services\GenerateTextResponse::class );
		$response->method( 'getGeneratedText' )->willReturn( $text_asset_objects );

		$this->asset_generation_service->method( 'generateText' )->willReturn( $response );
	}

	/**
	 * Generates a mocked exception when text assets are requested.
	 *
	 * @param ApiException $exception
	 */
	protected function generate_text_assets_mock_exception( ApiException $exception ) {
		$this->asset_generation_service->method( 'generateText' )->willThrowException( $exception );
	}

	/**
	 * Generates a mocked response for image asset generation.
	 *
	 * @param array $image_assets Array of image assets with 'temporary_image_url' and 'type' keys (type in lowercase like 'marketing_image').
	 */
	protected function generate_image_assets_mock( array $image_assets ) {
		$type_mapping = [
			'marketing_image'          => AssetFieldType::MARKETING_IMAGE,
			'square_marketing_image'   => AssetFieldType::SQUARE_MARKETING_IMAGE,
			'portrait_marketing_image' => AssetFieldType::PORTRAIT_MARKETING_IMAGE,
		];

		$image_asset_objects = [];
		foreach ( $image_assets as $asset ) {
			$image_asset = $this->createMock( \Google\Ads\GoogleAds\V23\Services\GeneratedImage::class );
			$image_asset->method( 'getImageTemporaryUrl' )->willReturn( $asset['temporary_image_url'] );
			$type_label  = $type_mapping[ $asset['type'] ] ?? AssetFieldType::MARKETING_IMAGE;
			$type_number = AssetFieldType::number( $type_label );
			$image_asset->method( 'getAssetFieldType' )->willReturn( $type_number );
			$image_asset_objects[] = $image_asset;
		}

		$response = $this->createMock( \Google\Ads\GoogleAds\V23\Services\GenerateImagesResponse::class );
		$response->method( 'getGeneratedImages' )->willReturn( $image_asset_objects );

		$this->asset_generation_service->method( 'generateImages' )->willReturn( $response );
	}

	/**
	 * Generates a mocked exception when image assets are requested.
	 *
	 * @param ApiException $exception
	 */
	protected function generate_image_assets_mock_exception( ApiException $exception ) {
		$this->asset_generation_service->method( 'generateImages' )->willThrowException( $exception );
	}
}
