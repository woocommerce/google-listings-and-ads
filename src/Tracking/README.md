# Usage Tracking

_Google for WooCommerce_ implements usage tracking, based on the native [WooCommerce Usage Tracking](https://woocommerce.com/usage-tracking/), and is only enabled when WooCommerce Tracking is enabled.

When a store opts in to WooCommerce usage tracking and uses _Google for WooCommerce_, they will also be opted in to the tracking added by _Google for WooCommerce_.

## What is tracked

As in WooCommerce core, only non-sensitive data about how a store is set up and managed is tracked. We **do not track or store personal data** from your clients.

-   Plugin version
-   Settings
    -   WordPress.com account connection status
    -   Google Merchant Center account connection status and connected ID
    -   Google Ads account connected ID
    -   Google Tag Manager container connection status
    -   Number of markets whose first language or currency differs from the store default
    -   Google Business Profile location connection status
    -   Feed issue counts from the last completed Merchant Center status check (counts only, no product data): blocking account issues, products disapproved in at least one market, products with error-level issues, products failing pre-sync validation, and total synced products. Merchant Center account and product issues, and the product statuses behind the approved and disapproved counts, count only when they apply to Shopping ads or free listings; the Merchant API also returns them for other programs, such as Display ads and YouTube. A variable product counts once, and can count as both failing pre-sync validation and synced when only some of its variations fail. The counts are empty when Merchant Center is not connected or no status check has completed.
    -   Feed issue details from the same status check (codes and counts only, no product data): when the check completed, the number of approved or partially approved products (a product disapproved in any market counts only as disapproved, so approved and disapproved products never add up to more than the synced products), the number of critical account issues, up to 10 Merchant Center account issue codes with their highest severity, whether critical account issues cover all, some, or none of the target countries of every syncing market (a country counts only where the issue is critical, not where it is only an error), which of GLA's own account issue codes are present (only `missing_contact_information`, `shipping_settings_sync_failed`, and `incompatible_google_product_feed`; codes other extensions add are never sent), and the 5 most common error-level Merchant Center product issue codes and pre-sync issue codes with the number of products that have each. Pre-sync codes built from unparsed issue text are grouped as `presync_error_other`. Each detail is empty on its own when it is missing or invalid, so a summary saved by an older version still sends its counts.
    -   Number of Google Ads campaigns currently serving (enabled, and not ended, pending, or suspended)
    -   Google Ads billing setup status, cached for 12 hours
    -   Whether the Merchant Center account is a sub-account of Woo's manager account

Feed issue counts and details describe the last completed status check, which can be several days older than the snapshot; the Ads and sub-account fields are read when the snapshot is built. `has_at_least_one_synced_product` is still sent, but it reads a cache that is usually expired when the snapshot is built, so use `synced_product_count` for analysis.

Feed issue summaries are published only after all pages of a status check have been tracked. A check resumed partway through an upgrade keeps the previous summary (or reports unknown counts if none exists). Tracking state is stored separately from the legacy product statistics so older versions can finish an in-progress check after a rollback. Failed count queries or exceptions preserve the previous summary and emit a debug message.

Merchant Center issue counts and codes are read from the Merchant API response during the status check, so custom issues added through `woocommerce_gla_custom_merchant_issues` never count toward them. Pre-sync counts use the stored `pre-sync` source, and GLA's own account issue codes are read from stored rows with the `filter` source.

<!-- TODO: add more tracking information -->

### Tracking events

All event names are prefixed by `wcadmin_`.

### Global event properties

Most events have the following properties:

-   `gla_version`: Plugin version
-   `gla_mc_id`: Google Merchant Center account ID if connected
-   `gla_ads_id`: Google Ads account ID if connected

### `gla_activated_from_source`

Plugin is activated from the "Add Plugins" page in the admin, and has `utm` query parameters indicating deep linking. Parameters currently tracked (and sent as properties):

-   `utm_source`
-   `utm_medium`
-   `utm_campaign`
-   `utm_term`
-   `utm_content`

### `gla_mc_account_reclaim_url_agreement_check`

Clicking on the checkbox to agree with the implications of reclaiming URL.

#### Properties

|           |     |                                                        |
| --------- | --- | ------------------------------------------------------ |
| `checked` |     | indicate whether the checkbox is checked or unchecked. |

### `gla_mc_url_switch`

Clicking on the checkbox to agree with the implications of reclaiming URL.

#### Properties

|          |          |                                                                                                                                                                                                                                                                              |
| -------- | -------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `action` | `string` | <ul><li>`required`: the Merchant Center account has a different, claimed URL and needs to be changed. <li>`success`: the Merchant Center account has been changed from blank, updated from a different, unclaimed URL, or after user confirmation of a required change.</ul> |

### `gla_site_claim`

#### Properties

|           |          |                                                                                                                                                                                                                                                                                                                                                         |
| --------- | -------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `action`  | `string` | <ul><li>`overwrite_required`: the site URL is claimed by another Merchant Center account and overwrite confirmation is required <li>`success`: URL has been successfully set or overwritten.<li>`failure`</ul>                                                                                                                                          |
| `details` | `string` | Used for `failure` action. <ul><li>`independent_account`: unable to execute site claim because the provided Merchant Center account is not a sub-account of our MCA <li>`google_proxy`: claim failed using the user creds (in the `Merchant` class) <li>`google_manager`: claimed failed using MCA creds (paradoxically in the `Middleware` class)</ul> |

### `gla_site_verify_failure`

When a site verification with Google fails

#### Properties

|        |          |                                                                |
| ------ | -------- | -------------------------------------------------------------- |
| `step` | `string` | the step of the process that failed (token, meta-tag, unknown) |

### `gla_site_verify_success`

When a site is successfully verified with Google

### `gla_google_business_profile_location_connected`

When a Google Business Profile location is connected.

### `gla_google_business_profile_sync_success`

When Google Business Profile accepts a post.

#### Properties

| name   | type     | description                                                                    |
| ------ | -------- | ------------------------------------------------------------------------------ |
| `type` | `string` | The kind of send: `create` when the post is sent to Google for the first time. |

### `gla_google_business_profile_sync_failure`

When sending a post to Google Business Profile fails.

#### Properties

| name     | type     | description                                                                                                |
| -------- | -------- | ---------------------------------------------------------------------------------------------------------- |
| `type`   | `string` | The kind of send: `create` when the post is sent to Google for the first time.                             |
| `reason` | `string` | Google's error status, such as `INVALID_ARGUMENT`. Empty when Google gave none, such as a network failure. |

### `gla_created_campaign`

When a campaign has been successfully created.

#### Properties

| name                 | type     | description                             |
| -------------------- | -------- | --------------------------------------- |
| `id`                 | `int`    | Campaign ID.                            |
| `status`             | `string` | Campaign status, `enabled` or `paused`. |
| `name`               | `string` | Campaign name, generated based on date. |
| `amount`             | `float`  | Campaign budget.                        |
| `country`            | `string` | Base target country code.               |
| `targeted_locations` | `string` | Additional target country codes.        |

### `gla_edited_campaign`

When a campaign has been successfully edited.

#### Properties

| name     | type     | description                             |
| -------- | -------- | --------------------------------------- |
| `id`     | `int`    | Campaign ID.                            |
| `status` | `string` | Campaign status, `enabled` or `paused`. |
| `name`   | `string` | Campaign name.                          |
| `amount` | `float`  | Campaign budget.                        |

### `gla_deleted_campaign`

When a campaign has been successfully deleted.

#### Properties

| name | type  | description  |
| ---- | ----- | ------------ |
| `id` | `int` | Campaign ID. |

### `gla_ads_setup_completed`

Ads onboarding has been successfully completed.

#### Properties

| name             | type  | description                                        |
| ---------------- | ----- | -------------------------------------------------- |
| `campaign_count` | `int` | Number of campaigns for the connected Ads account. |

### `gla_mc_setup_completed`

Merchant Center onboarding has been successfully completed.

#### Properties

| name                      | type     | description                                        |
| ------------------------- | -------- | -------------------------------------------------- |
| `shipping_rate`           | `string` | Shipping rate setup `automatic`, `manual`, `flat`. |
| `offers_free_shipping`    | `bool`   | Free Shipping is available.                        |
| `free_shipping_threshold` | `float`  | Minimum amount to avail of free shipping.          |
| `shipping_time`           | `string` | Shipping time setup `flat`, `manual`.              |
| `target_countries`        | `string` | List of target countries or `all`.                 |

<!-- -- >
## Developer Info
All new tracking info should be updated in this readme.

New snapshot data for **WC Tracker** should be hooked into `Tracking\Events\TrackerSnapshot::include_snapshot_data()`.

New **Tracks** events should be created in `Tracking\Events\Events` (extending `Tracking\Events\BaseEvent`), and need to be registered in `Tracking\Events\EventTracking::$events`. They should also be registered in the `Internal\DependencyManagement\CoreServiceProvider` class:

```php
$this->conditionally_share_with_tags( Loaded::class );
```

 /Dev Info -->

<woocommerce-grow-tracking-jsdoc>
<!---
Everything below will be automatically generated by `woocommerce-grow-tracking-jsdoc`.
Do not edit it manually!
-->

### [`gla_add_market_button_clicked`](../../js/src/pages/markets/components/add-market-button.js#L15)
Event fired when the "Add market" button is clicked.
#### Emitters
- [`AddMarketButton`](../../js/src/pages/markets/components/add-market-button.js#L26) event when the button is clicked

### [`gla_add_new_market_button_clicked`](../../js/src/pages/markets/components/add-market-modal/modal-footer.js#L20)
Event fired when the "Add market" button in the AddMarketModal is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the add market button click happened, e.g. "add_market_modal".
#### Emitters
- [`ModalFooter`](../../js/src/pages/markets/components/add-market-modal/modal-footer.js#L37) when the add market button is clicked with context of "add_market_modal"

### [`gla_add_paid_campaign_clicked`](../../js/src/components/paid-ads/add-paid-campaign-button.js#L15)
"Add campaign" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicate the place where the button is located.
`href` | `string` | Indicate the destination where the users is directed to, e.g. `'/google/setup-ads'`.
#### Emitters
- [`AddPaidCampaignButton`](../../js/src/components/paid-ads/add-paid-campaign-button.js#L46) with given props, when clicked.

### [`gla_ads_account_connect_button_click`](../../js/src/components/google-ads-account-card/connect-ads/connect-button.js#L13)
Clicking on the button to connect an existing Google Ads account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`id` | `number` | The account ID to be connected.
`context` | `string` | Indicates the place where the button is located.
`step` | `string` | Indicates the step in the onboarding process.
#### Emitters
- [`ConnectButton`](../../js/src/components/google-ads-account-card/connect-ads/connect-button.js#L31) when "Connect" button is clicked.

### [`gla_ads_account_create_button_click`](../../js/src/components/google-ads-account-card/terms-modal/index.js#L18)
Clicking on the button to create a new Google Ads account, after agreeing to the terms and conditions.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates the place where the button is located.
`step` | `string` | Indicates the step in the onboarding process.
#### Emitters
- [`TermsModal`](../../js/src/components/google-ads-account-card/terms-modal/index.js#L36) When agreed by clicking "Create account".

### [`gla_ads_account_disconnect_button_click`](../../js/src/components/google-ads-account-card/disconnect-account.js#L17)
Clicking on the button to disconnect the Google Ads account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates the place where the button is located.
`step` | `string` | Indicates the step in the onboarding process.
#### Emitters
- [`DisconnectAccount`](../../js/src/components/google-ads-account-card/disconnect-account.js#L33) When the user clicks on the button to disconnect the Google Ads account.

### [`gla_ads_accounts_try_again_button_click`](../../js/src/components/google-ads-account-card/ads-accounts-error.js#L17)
Clicking "Try again" after the Google Ads connection or account list failed to load.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates the place where the button is located.
`step` | `string` | Indicates the step in the onboarding process.
#### Emitters
- [`exports`](../../js/src/components/google-ads-account-card/ads-accounts-error.js#L33)

### [`gla_ads_budget_metrics_received`](../../js/src/data/controls.js#L46)
Received the data of budget metrics.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`budget` | `number` | The budget amount.
`currency` | `string` | The currency of the budget.
`country` | `string` | The country code of the budget.
`available` | `boolean` | Whether the budget metrics are available or not.
#### Emitters
- [`recordGlaDataEventControl`](../../js/src/data/controls.js#L60)

### [`gla_ads_budget_recommendations_received`](../../js/src/data/controls.js#L37)
Received the data of budget recommendations.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`source` | `string` | The data source of the budget recommendations, e.g. 'google-ads-api', 'fallback-database'.
`recommended_budget` | `number` | The recommended daily budget displayed to merchants regardless of the final amount they choose.
`metrics_availability` | `string` | The availability of the forecast metrics for the budget recommendations, e.g. 'all', 'partial', 'none'.
#### Emitters
- [`recordGlaDataEventControl`](../../js/src/data/controls.js#L60)

### [`gla_ads_only_onboarding_with_cyo_incentive_selected`](../../js/src/pages/onboarding/setup-stepper/saved-ads-only-setup-stepper/setup-paid-ads.js#L29)
Selecting a "Choose Your Own" incentive offer when setting up paid ads during onboarding.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the incentive offer is selected, e.g. 'create-ads', 'edit-ads', 'setup-ads', 'setup-mc', or 'setup-ads-only'.
`level` | `string` | The level of the selected incentive offer, e.g. 'low', 'medium', or 'high'.
#### Emitters
- [`exports`](../../js/src/pages/onboarding/setup-stepper/saved-ads-only-setup-stepper/setup-paid-ads.js#L57)

### [`gla_ads_only_onboarding_with_paid_ads_continue_button_click`](../../js/src/pages/onboarding/setup-stepper/saved-ads-only-setup-stepper/setup-paid-ads.js#L37)
Continuing the ads-only onboarding flow with a paid campaign configured.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`level` | `string` | The selected level of the budget recommendation, e.g. 'low', 'recommended', 'high', 'custom'.
`budget` | `number` | The budget for the campaign.
`audiences` | `string` | The targeted audiences for the campaign.
#### Emitters
- [`exports`](../../js/src/pages/onboarding/setup-stepper/saved-ads-only-setup-stepper/setup-paid-ads.js#L57)

### [`gla_ads_set_up_billing_click`](../../js/src/components/paid-ads/billing-card/billing-setup-card.js#L22)
"Set up billing" button for Google Ads account is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`link_id` | `string` | A unique ID for the button within the context, e.g. `set-up-billing`.
`href` | `string` | Indicates the destination where the users is directed to.
`context` | `string` | Indicates the place where the button is located, e.g. `setup-mc` or `setup-ads`.
`step` | `string` | Indicates the step in the onboarding process.
#### Emitters
- [`BillingSetupCard`](../../js/src/components/paid-ads/billing-card/billing-setup-card.js#L39) When the user clicks on the button to set up billing in Google Ads.

### [`gla_analytics_in_product_placements_dismiss`](../../js/src/components/analytics-overview-promo/promo-actions.js#L46)
The placement is dismissed.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Where the placement is shown.
`case` | `string` | Which metrics-down case matched, `'revenue'` or `'products'`.
#### Emitters
- [`PromoActions`](../../js/src/components/analytics-overview-promo/promo-actions.js#L65)

### [`gla_analytics_in_product_placements_get_started_click`](../../js/src/components/analytics-overview-promo/promo-actions.js#L30)
The "Get started" CTA is clicked (merchant not yet onboarded).
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Where the placement is shown.
`case` | `string` | Which metrics-down case matched, `'revenue'` or `'products'`.
#### Emitters
- [`PromoActions`](../../js/src/components/analytics-overview-promo/promo-actions.js#L65)

### [`gla_analytics_in_product_placements_launch_campaign_click`](../../js/src/components/analytics-overview-promo/promo-actions.js#L38)
The "Launch a campaign" CTA is clicked (merchant already onboarded).
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Where the placement is shown.
`case` | `string` | Which metrics-down case matched, `'revenue'` or `'products'`.
#### Emitters
- [`PromoActions`](../../js/src/components/analytics-overview-promo/promo-actions.js#L65)

### [`gla_analytics_in_product_placements_view`](../../js/src/components/analytics-overview-promo/promo-card.js#L23)
The placement is shown. Re-fires whenever the shown case changes (guarded on
 `case` + shown-state, not on mount alone), so a date-range switch that hides,
 re-shows, or swaps the matched case while the section stays mounted is captured.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Where the placement is shown.
`case` | `string` | Which metrics-down case matched, `'revenue'` or `'products'`.
#### Emitters
- [`PromoCard`](../../js/src/components/analytics-overview-promo/promo-card.js#L44)

### [`gla_app_ratings_close`](../../js/src/components/experience-rating-banner/banner.js#L41)
When the feedback modal is closed by the user.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
#### Emitters
- [`Banner`](../../js/src/components/experience-rating-banner/banner.js#L69) When the feedback modal is closed.

### [`gla_app_ratings_good_clicked`](../../js/src/components/experience-rating-banner/banner.js#L34)
When the user clicks the "Good" button on the banner.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
#### Emitters
- [`Banner`](../../js/src/components/experience-rating-banner/banner.js#L69) When the "Good" button is clicked.

### [`gla_app_ratings_maybe_later_clicked`](../../js/src/components/experience-rating-banner/feedback-modal.js#L16)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
#### Emitters
- [`FeedbackModal`](../../js/src/components/experience-rating-banner/feedback-modal.js#L39) Fired when the user clicks the "Maybe later" button.

### [`gla_app_ratings_need_help_clicked`](../../js/src/components/experience-rating-banner/banner.js#L48)
When the user clicks the "Need help" button on the banner.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
#### Emitters
- [`Banner`](../../js/src/components/experience-rating-banner/banner.js#L69) When the "Need help" button is clicked.

### [`gla_app_ratings_rate_clicked`](../../js/src/components/experience-rating-banner/feedback-modal.js#L21)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
#### Emitters
- [`FeedbackModal`](../../js/src/components/experience-rating-banner/feedback-modal.js#L39) Fired when the user clicks the "Rate us" button.

### [`gla_app_ratings_shown`](../../js/src/components/experience-rating-banner/banner.js#L27)
When the experience rating banner is displayed to the user.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
#### Emitters
- [`Banner`](../../js/src/components/experience-rating-banner/banner.js#L69) When the banner is shown.

### [`gla_attribute_mapping_create_rule`](../../js/src/pages/attribute-mapping/attribute-mapping-rule-modal.js#L32)
Creates the rule successfully
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates where this event happened
#### Emitters
- [`AttributeMappingRuleModal`](../../js/src/pages/attribute-mapping/attribute-mapping-rule-modal.js#L95) When the rule is successfully created  with `{ context: 'attribute-mapping-create-rule-modal' }`

### [`gla_attribute_mapping_delete_rule`](../../js/src/pages/attribute-mapping/attribute-mapping-delete-rule-modal.js#L16)
Deletes the rule successfully
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates where this event happened
#### Emitters
- [`AttributeMappingDeleteRuleModal`](../../js/src/pages/attribute-mapping/attribute-mapping-delete-rule-modal.js#L39) When the rule is successfully deleted with `{ context: 'attribute-mapping-delete-rule-modal'}`

### [`gla_attribute_mapping_delete_rule_click`](../../js/src/pages/attribute-mapping/attribute-mapping-delete-rule-modal.js#L23)
Clicks on delete rule button
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates where this event happened
#### Emitters
- [`AttributeMappingDeleteRuleModal`](../../js/src/pages/attribute-mapping/attribute-mapping-delete-rule-modal.js#L39) When user clicks on delete rule button with `{ context: 'attribute-mapping-delete-rule-modal' }`

### [`gla_attribute_mapping_save_rule_click`](../../js/src/pages/attribute-mapping/attribute-mapping-rule-modal.js#L39)
Clicks on save rule button
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates where this event happened
#### Emitters
- [`AttributeMappingRuleModal`](../../js/src/pages/attribute-mapping/attribute-mapping-rule-modal.js#L95) When user clicks on save rule button  with `{ context: 'attribute-mapping-manage-rule-modal' | 'attribute-mapping-create-rule-modal' }`

### [`gla_attribute_mapping_update_rule`](../../js/src/pages/attribute-mapping/attribute-mapping-rule-modal.js#L25)
Updates the rule successfully
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates where this event happened
#### Emitters
- [`AttributeMappingRuleModal`](../../js/src/pages/attribute-mapping/attribute-mapping-rule-modal.js#L95) When the rule is successfully updated  with `{ context: 'attribute-mapping-manage-rule-modal' }`

### [`gla_bulk_edit_click`](../../js/src/pages/product-feed/product-feed-table-card/index.js#L40)
Triggered when the product feed "bulk edit" functionality is being used
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Name of the table
`number_of_items` | `number` | Edit how many items
`visibility_to` | `string` | `("sync_and_show" \| "dont_sync_and_show")`
#### Emitters
- [`ProductFeedTableCard`](../../js/src/pages/product-feed/product-feed-table-card/index.js#L65) with `context: 'product-feed'`

### [`gla_campaign_with_cyo_incentive_selected`](../../js/src/pages/create-paid-ads-campaign/index.js#L46)
Applying a "Choose Your Own" incentive offer when creating a campaign in the "Set up Ads" or "Create campaign" flow.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the incentive offer is applied, e.g. 'create-ads' or 'setup-ads'.
`level` | `string` | The level of the applied incentive offer, e.g. 'low', 'medium', or 'high'.
#### Emitters
- [`CreatePaidAdsCampaign`](../../js/src/pages/create-paid-ads-campaign/index.js#L61) with `{ context: 'create-ads', level: 'low' | 'medium' | 'high' }`.
- [`SetupPaidAds`](../../js/src/pages/ads-onboarding/ads-stepper/setup-paid-ads.js#L55) with `{ context: 'setup-ads', level: 'low' | 'medium' | 'high' }`

### [`gla_cancel_button_clicked`](../../js/src/pages/markets/components/add-market-modal/modal-footer.js#L15)
Event fired when the "Cancel" button in the AddMarketModal is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the cancel button click happened, e.g. "add_market_modal".
#### Emitters
- [`ModalFooter`](../../js/src/pages/markets/components/add-market-modal/modal-footer.js#L37) when the cancel button is clicked with context of "add_market_modal"
- [`ModalFooter`](../../js/src/pages/markets/components/edit-market-modal/modal-footer.js#L36) when the cancel button is clicked with context of "edit_market_modal"

### [`gla_cancel_button_clicked`](../../js/src/pages/markets/components/edit-market-modal/modal-footer.js#L14)
Event fired when the "Cancel" button in the EditMarketModal is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the cancel button click happened, e.g. "edit_market_modal".
#### Emitters
- [`ModalFooter`](../../js/src/pages/markets/components/add-market-modal/modal-footer.js#L37) when the cancel button is clicked with context of "add_market_modal"
- [`ModalFooter`](../../js/src/pages/markets/components/edit-market-modal/modal-footer.js#L36) when the cancel button is clicked with context of "edit_market_modal"

### [`gla_ces_feedback`](../../js/src/components/customer-effort-score-prompt/index.js#L29)
CES feedback recorded
#### Emitters
- [`CustomerEffortScorePrompt`](../../js/src/components/customer-effort-score-prompt/index.js#L50) whenever the CES feedback is recorded

### [`gla_ces_modal_open`](../../js/src/components/customer-effort-score-prompt/index.js#L24)
CES modal open
#### Emitters
- [`CustomerEffortScorePrompt`](../../js/src/components/customer-effort-score-prompt/index.js#L50) whenever the CES modal is open

### [`gla_ces_snackbar_closed`](../../js/src/components/customer-effort-score-prompt/index.js#L19)
CES prompt snackbar closed
#### Emitters
- [`CustomerEffortScorePrompt`](../../js/src/components/customer-effort-score-prompt/index.js#L50) whenever the CES snackbar (notice) is closed

### [`gla_ces_snackbar_open`](../../js/src/components/customer-effort-score-prompt/index.js#L14)
CES prompt snackbar open
#### Emitters
- [`CustomerEffortScorePrompt`](../../js/src/components/customer-effort-score-prompt/index.js#L50) whenever the CES snackbar (notice) is open

### [`gla_chart_tab_click`](../../js/src/pages/reports/summary-section.js#L20)
Triggered when a chart tab is clicked
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`report` | `string` | Name of the report (e.g. `"reports-programs" \| "reports-products" \| "reports-search-console"`)
`context` | `string` | Metric key of the clicked tab (e.g. `"sales" \| "conversions" \| "clicks" \| "impressions" \| "spend" \| "ctr" \| "position"`).
#### Emitters
- [`SummarySection`](../../js/src/pages/reports/summary-section.js#L39)

### [`gla_contact_information_save_button_click`](../../js/src/pages/settings/edit-store-address.js#L28)
Triggered when the save button in contact information page is clicked.
#### Emitters
- [`EditStoreAddress`](../../js/src/pages/settings/edit-store-address.js#L41)

### [`gla_cyo_incentive_picker_shown`](../../js/src/components/paid-ads/ads-campaign/cyo-incentive-picker/cyo-incentive-picker.js#L24)
Fired when the CYO incentive picker is shown to the user.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the incentive picker is shown, e.g. 'create-ads', 'edit-ads', 'setup-ads', 'setup-mc', or 'setup-ads-only'.
#### Emitters
- [`CyoIncentivePicker`](../../js/src/components/paid-ads/ads-campaign/cyo-incentive-picker/cyo-incentive-picker.js#L50) when the incentive picker is shown to the user.

### [`gla_cyo_incentive_selected`](../../js/src/components/paid-ads/ads-campaign/cyo-incentive-picker/cyo-incentive-picker.js#L31)
Fired when the user selects an incentive offer.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the incentive offer is selected.
`level` | `string` | The level of the selected incentive offer, e.g. 'low', 'medium', or 'high'.
#### Emitters
- [`CyoIncentivePicker`](../../js/src/components/paid-ads/ads-campaign/cyo-incentive-picker/cyo-incentive-picker.js#L50) when the user selects an incentive offer.

### [`gla_dashboard_edit_program_click`](../../js/src/pages/dashboard/all-programs-table-card/edit-program-button/edit-program-prompt-modal.js#L16)
Triggered when "continue" to edit program button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`program_id` | `string` | program id
`url` | `string` | URL for editing the program (paid campaign)
#### Emitters
- [`EditProgramPromptModal`](../../js/src/pages/dashboard/all-programs-table-card/edit-program-button/edit-program-prompt-modal.js#L31) when "Continue to edit" is clicked.

### [`gla_datepicker_update`](../../js/src/utils/tracks.js#L180)
Triggered when datepicker (date ranger picker) is updated,
 with report name and data that comes from `DateRangeFilterPicker`'s `onRangeSelect` callback
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`report` | `string` | Name of the report (e.g. `"dashboard" \| "reports-programs" \| "reports-products" \| "reports-search-console" \| "product-feed"`)
`compare` | `string` | Value selected in datepicker.
`period` | `string` | Value selected in datepicker.
`before` | `string` | Value selected in datepicker.
`after` | `string` | Value selected in datepicker.
#### Emitters
- [`AppDateRangeFilterPicker`](../../js/src/pages/dashboard/app-date-range-filter-picker/index.js#L27) with `report: props.trackEventReportId` and `data` given by `DateRangeFilterPicker`'s `onRangeSelect` callback.
- [`ProductsReportFilters`](../../js/src/pages/reports/products/products-report-filters.js#L44)
- [`ProgramsReportFilters`](../../js/src/pages/reports/programs/programs-report-filters.js#L38)
- [`SearchConsoleReportFilters`](../../js/src/pages/reports/search-console/search-console-report-filters.js#L32)

### [`gla_disconnected_accounts`](../../js/src/pages/settings/accounts/index.js#L43)
Accounts are disconnected from the Settings > Accounts subtab.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | (`all-accounts`\|`youtube-account`\|`google-tag-manager-account`\|`search-console-account`\|`google-business-profile-account`) - indicate which accounts have been disconnected.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/index.js#L58)

### [`gla_documentation_link_click`](../../js/src/components/app-documentation-link/index.js#L6)
When a documentation link is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`link_id` | `string` | link identifier
`context` | `string` | indicate which link is clicked
`href` | `string` | link's URL
#### Emitters
- [`AppDocumentationLink`](../../js/src/components/app-documentation-link/index.js#L29)
- [`BenefitsCard`](../../js/src/pages/get-started/benefits-card/index.js#L22) with `{ context: 'get-started', link_id: 'benefits-card-credit-terms', href: 'https://ads.google.com/home/terms-and-conditions/incentives/' }` when the user clicks on the "Terms and conditions" link in the notice.
- [`ConnectAds`](../../js/src/components/google-ads-account-card/connect-ads/index.js#L33) with `{ context: 'setup-ads-connect-account', link_id: 'connect-sub-account', href: 'https://support.google.com/google-ads/answer/6139186' }`
- [`ConnectGoogleAccountCard`](../../js/src/components/google-account-card/connect-google-account-card.js#L25) with `{ context: 'setup-mc-accounts', link_id: 'required-google-permissions', href: 'https://woocommerce.com/document/google-for-woocommerce/get-started/setup-and-configuration/#required-google-permissions' }`
- [`ConnectGoogleComboAccountCard`](../../js/src/components/google-combo-account-card/connect-google-combo-account-card.js#L41)
	- with `{ context: 'setup-mc-accounts', link_id: 'required-google-permissions', href: 'https://woocommerce.com/document/google-for-woocommerce/get-started/setup-and-configuration/#required-google-permissions' }`
	- with `{ context: 'setup-mc-accounts', link_id: 'google-mc-terms-of-service', href: 'https://support.google.com/merchants/answer/160173' }`
	- with `{ context: 'setup-ads', link_id: 'google-ads-terms-of-service', href: 'https://support.google.com/adspolicy/answer/54818' }`
- [`ConnectYouTubeAccountCard`](../../js/src/pages/settings/accounts/youtube-account-card/connect-youtube-account-card.js#L35) with `{ context: 'settings-connect-youtube-account-card', link_id: 'youtube-merchant-terms' }` and the URL.
- [`CyoIncentivePicker`](../../js/src/components/paid-ads/ads-campaign/cyo-incentive-picker/cyo-incentive-picker.js#L50) with `{ context: 'setup-ads' | 'setup-ads-only', link_id: 'incentives-terms-and-conditions-apply', href: 'https://ads.google.com/home/terms-and-conditions/incentives/' }`
- [`DifferentCurrencyNotice`](../../js/src/components/different-currency-notice.js#L28)
	- with `{ context: "dashboard", link_id: "setting-up-currency", href: "https://support.google.com/google-ads/answer/9841530" }`
	- with `{ context: "reports-products", link_id: "setting-up-currency", href: "https://support.google.com/google-ads/answer/9841530" }`
	- with `{ context: "reports-programs", link_id: "setting-up-currency", href: "https://support.google.com/google-ads/answer/9841530" }`
- [`EditStoreAddress`](../../js/src/pages/settings/edit-store-address.js#L41) with `{ context: "settings-store-address", link_id: "contact-information-read-more", href: "https://woocommerce.com/document/google-for-woocommerce/get-started/requirements/#contact-information" }`
- [`EuPoliticalContentCard`](../../js/src/components/paid-ads/eu-regulations-section/eu-political-content-card.js#L25)
	- with `{ context: 'setup-ads', link_id: 'eu-political-content', href: 'https://support.google.com/adspolicy/answer/6014595' }`
	- with `{ context: 'create-ads', link_id: 'eu-political-content', href: 'https://support.google.com/adspolicy/answer/6014595' }`
	- with `{ context: 'edit-ads', link_id: 'eu-political-content', href: 'https://support.google.com/adspolicy/answer/6014595' }`
- [`FaqLink`](../../js/src/pages/price-benchmark/faq-link.js#L20) with `{ context: 'price-benchmark-suggestions', link_id: 'price-benchmark-suggestions-faq' }` and the URL.
- [`Faqs`](../../js/src/components/paid-ads/asset-group/faqs.js#L22) with `{ context: 'assets-faq', linkId: 'assets-faq-about-ad-formats-available-in-different-campaign-types', href: 'https://support.google.com/google-ads/answer/1722124' }`.
- [`Faqs`](../../js/src/pages/get-started/faqs/index.js#L447)
	- with `{ context: 'faqs', linkId: 'general-requirements', href: 'https://woocommerce.com/document/google-for-woocommerce/get-started/requirements/#general-requirements' }`.
	- with `{ context: 'faqs', linkId: 'claiming-urls', href: 'https://support.google.com/merchants/answer/7527436' }`.
	- with `{ context: 'faqs', linkId: 'google-merchant-center-requirements', href: 'https://woocommerce.com/document/google-for-woocommerce/get-started/requirements/#google-merchant-center-requirements' }`.
	- with `{ context: 'faqs', linkId: 'performance-max', href: 'https://woocommerce.com/document/google-for-woocommerce/get-started/google-performance-max-campaigns' }`.
	- with `{ context: 'faqs', linkId: 'free-listings', href: 'https://woocommerce.com/document/google-for-woocommerce/get-started/product-feed-information-and-free-listings/#section-1' }`.
	- with `{ context: 'faqs', linkId: 'campaign-analytics', href: 'https://woocommerce.com/document/google-for-woocommerce/get-started/campaign-analytics' }`.
	- with `{ context: 'faqs', linkId: 'terms-and-conditions-of-google-ads-coupons', href: 'https://www.google.com/ads/coupons/terms/' }`.
- [`Faqs`](../../js/src/pages/onboarding/setup-stepper/setup-accounts/faqs.js#L68) with `{ context: 'faqs', link_id: 'find-a-partner', href: 'https://comparisonshoppingpartners.withgoogle.com/find_a_partner/' }`
- [`GetStartedCard`](../../js/src/pages/get-started/get-started-card/index.js#L23) with `{ context: 'get-started', linkId: 'wp-terms-of-service', href: 'https://wordpress.com/tos/' }`.
- [`GetStartedWithHeroCard`](../../js/src/pages/get-started/get-started-with-hero-card/index.js#L24) with `{ context: 'get-started-with-hero', linkId: 'wp-terms-of-service', href: 'https://wordpress.com/tos/' }`.
- [`GoogleMCDisclaimer`](../../js/src/pages/onboarding/setup-stepper/setup-accounts/index.js#L37)
	- with `{ context: 'setup-mc-accounts', link_id: 'comparison-shopping-services', href: 'https://support.google.com/merchants/topic/9080307' }`
	- with `{ context: 'setup-mc-accounts', link_id: 'comparison-shopping-partners-find-a-partner', href: 'https://comparisonshoppingpartners.withgoogle.com/find_a_partner/' }`
- [`IssuesTableDataModal`](../../js/src/pages/product-feed/issues-table-card/issues-table-data-modal.js#L21) with { context: 'issues-data-table-modal' }
- [`ProductStatusHelpPopover`](../../js/src/pages/product-feed/product-statistics/product-status-help-popover.js#L16) with `{ context: 'product-feed', link_id: 'product-sync-statuses', href: 'https://support.google.com/merchants/answer/160491' }`
- [`ReclaimUrlCard`](../../js/src/components/google-mc-account-card/reclaim-url-card/index.js#L40) with `{ context: 'setup-mc', link_id: 'claim-url', href: 'https://support.google.com/merchants/answer/176793' }`
- [`RequestFullAccessGoogleAccountCard`](../../js/src/components/google-account-card/request-full-access-google-account-card.js#L26) with `{ context: 'setup-mc-accounts', link_id: 'required-google-permissions', href: 'https://woocommerce.com/document/google-for-woocommerce/get-started/setup-and-configuration/#required-google-permissions' }`
- [`SetupEnhancedConversions`](../../js/src/pages/settings/enhanced-conversions/setup-enhanced-conversions.js#L24) with `{ context: 'setup-enhanced-conversions', link_id: 'enhanced-conversions-read-more', href: 'https://support.google.com/google-ads/answer/9888656' }`
- [`ShippingRateMethodSection`](../../js/src/components/shipping-rate-section/shipping-rate-method-section.js#L28)
	- with `{ context: 'setup-mc-shipping', link_id: 'shipping-read-more', href: 'https://support.google.com/merchants/answer/7050921' }`
	- with `{ context: 'setup-mc-shipping', link_id: 'shipping-manual', href: 'https://www.google.com/retail/solutions/merchant-center/' }`
- [`ShippingTimeSection`](../../js/src/components/free-listings/configure-product-listings/shipping-time-section.js#L17) with `{ context: 'setup-mc-shipping', link_id: 'shipping-read-more', href: 'https://support.google.com/merchants/answer/7050921' }`
- [`SurveyModal`](../../js/src/pages/onboarding/setup-stepper/skip-paid-ads-confirmation-modal/survey-modal.js#L51) with `{ context: 'skip-paid-ads-survey-modal', link_id: 'paid-ads-with-performance-max-campaigns-learn-more', href: 'https://support.google.com/google-ads/answer/10724817' }`
- [`TermsModal`](../../js/src/components/google-ads-account-card/terms-modal/index.js#L36)
	- with `{ context: 'setup-ads', link_id: 'shopping-ads-policies', href: 'https://support.google.com/merchants/answer/6149970' }`
	- with `{ context: 'setup-ads', link_id: 'google-ads-terms-of-service', href: 'https://support.google.com/adspolicy/answer/54818' }`
- [`TermsModal`](../../js/src/components/google-mc-account-card/terms-modal/index.js#L29) with `{ context: 'setup-mc', link_id: 'google-mc-terms-of-service', href: 'https://support.google.com/merchants/answer/160173' }`
- [`UnsupportedCountry`](../../js/src/pages/get-started/unsupported-notices/index.js#L73) with `{ context: "get-started", link_id: "supported-countries" }`
- [`UnsupportedLanguage`](../../js/src/pages/get-started/unsupported-notices/index.js#L30) with `{ context: 'get-started', link_id: 'supported-languages', href: 'https://support.google.com/merchants/answer/160637' }`
- [`exports`](../../js/src/components/paid-ads/ads-campaign/ads-campaign.js#L42) with `{ context: 'create-ads' | 'edit-ads' | 'setup-ads' | 'setup-ads-only', link_id: 'see-what-ads-look-like', href: 'https://support.google.com/google-ads/answer/6275294' }`
- [`exports`](../../js/src/pages/settings/accounts/google-merchant-center-account-card/confirm-supported-products-modal.js#L42) with `{ context: 'settings-merchant-center-supported-products', link_id: 'supported-product-types' }` and the URL.
- [`exports`](../../js/src/pages/settings/accounts/google-merchant-center-account-card/service-based-content.js#L37) with `{ context: 'settings-merchant-center-supported-products', link_id: 'unsupported-product-types' }` and the URL.

### [`gla_edit_mc_store_address`](../../js/src/components/contact-information/store-address-card.js#L166)
Trigger when store address edit button is clicked.
 Before `1.5.0` this name was used for tracking clicking "Edit in settings" to edit the WC address. As of `>1.5.0`, that event is now tracked as `edit_wc_store_address`.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`path` | `string` | The path used in the page from which the link was clicked, e.g. `"/google/settings"`.
`subpath` | `string\|undefined` | The subpath used in the page, e.g. `"/edit-store-address"` or `undefined` when there is no subpath.
#### Emitters
- [`StoreAddressCardPreview`](../../js/src/components/contact-information/store-address-card.js#L186) Whenever "Edit" is clicked.

### [`gla_edit_product_click`](../../js/src/pages/product-feed/product-feed-table-card/index.js#L49)
Triggered when edit links are clicked from product feed table.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`status` | `string` | `("approved" \| "partially_approved" \| "expiring" \| "pending" \| "disapproved" \| "not_synced")`
`visibility` | `string` | `("sync_and_show" \| "dont_sync_and_show")`
#### Emitters
- [`ProductFeedTableCard`](../../js/src/pages/product-feed/product-feed-table-card/index.js#L65)

### [`gla_edit_product_issue_click`](../../js/src/pages/product-feed/issues-table-card/index.js#L43)
Triggered when edit links are clicked from Issues to resolve table.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`code` | `string` | Issue code returned from Google
`issue` | `string` | Issue description returned from Google

### [`gla_edit_wc_store_address`](../../js/src/components/contact-information/store-address-card.js#L23)
Triggered when store address "Edit in WooCommerce Settings" button is clicked.
 Before `1.5.0` it was called `edit_mc_store_address`.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`path` | `string` | The path used in the page from which the link was clicked, e.g. `"/google/settings"`.
`subpath` | `string\|undefined` | The subpath used in the page, e.g. `"/edit-store-address"` or `undefined` when there is no subpath.
#### Emitters
- [`StoreAddressCard`](../../js/src/components/contact-information/store-address-card.js#L49) Whenever "Edit in WooCommerce Settings" button is clicked.

### [`gla_eu_political_declaration_modal_closed`](../../js/src/components/eu-political-declaration/eu-political-declaration-provider.js#L18)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the modal is being used, for tracking purposes.
#### Emitters
- [`EuPoliticalDeclarationProvider`](../../js/src/components/eu-political-declaration/eu-political-declaration-provider.js#L44) when the modal is closed.

### [`gla_eu_political_declaration_modal_go_to_google_ads_click`](../../js/src/components/eu-political-declaration/modal.js#L19)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the modal was closed, set to the value of the `eventContext` prop.
#### Emitters
- [`Modal`](../../js/src/components/eu-political-declaration/modal.js#L35) with `{ context: 'dashboard'|'edit-ads'|'create-ads'|'setup-ads'|'setup-mc' }`

### [`gla_eu_political_declaration_modal_opened`](../../js/src/components/eu-political-declaration/eu-political-declaration-provider.js#L13)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the modal is being used, for tracking purposes.
#### Emitters
- [`EuPoliticalDeclarationProvider`](../../js/src/components/eu-political-declaration/eu-political-declaration-provider.js#L44) when the modal is opened.

### [`gla_faq`](../../js/src/components/faqs-panel/index.js#L22)
Clicking on faq item to collapse or expand it.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`id` | `string` | FAQ identifier
`action` | `string` | (`expand`\|`collapse`)
`context` | `string` | Indicates which page / module the FAQ is in
#### Emitters
- [`Faqs`](../../js/src/components/paid-ads/asset-group/faqs.js#L22)
	- with `{ context: 'campaign-management', id: 'what-will-my-ads-look-like', action: 'expand' | 'collapse' }`.
	- with `{ context: 'campaign-management', id: 'what-makes-these-ads-different-from-service-ads', action: 'expand' | 'collapse' }`.
	- with `{ context: 'campaign-management', id: 'what-makes-these-ads-different-from-product-ads', action: 'expand' | 'collapse' }`.
- [`Faqs`](../../js/src/pages/get-started/faqs/index.js#L447)
	- with `{ context: 'get-started', id: 'what-do-i-need-to-get-started', action: 'expand' }`.
	- with `{ context: 'get-started', id: 'what-do-i-need-to-get-started', action: 'collapse' }`.
	- with `{ context: 'get-started', id: 'what-if-i-already-have-free-listings', action: 'expand' }`.
	- with `{ context: 'get-started', id: 'what-if-i-already-have-free-listings', action: 'collapse' }`.
	- with `{ context: 'get-started', id: 'is-my-store-ready-to-sync-with-google', action: 'expand' }`.
	- with `{ context: 'get-started', id: 'is-my-store-ready-to-sync-with-google', action: 'collapse' }`.
	- with `{ context: 'get-started', id: 'what-is-a-performance-max-campaign', action: 'expand' }`.
	- with `{ context: 'get-started', id: 'what-is-a-performance-max-campaign', action: 'collapse' }`.
	- with `{ context: 'get-started', id: 'what-are-free-listings', action: 'expand' }`.
	- with `{ context: 'get-started', id: 'what-are-free-listings', action: 'collapse' }`.
	- with `{ context: 'get-started', id: 'where-to-track-free-listings-and-performance-max-campaign-performance', action: 'expand' }`.
	- with `{ context: 'get-started', id: 'where-to-track-free-listings-and-performance-max-campaign-performance', action: 'collapse' }`.
	- with `{ context: 'get-started', id: 'how-to-sync-products-to-google-free-listings', action: 'expand' }`.
	- with `{ context: 'get-started', id: 'how-to-sync-products-to-google-free-listings', action: 'collapse' }`.
	- with `{ context: 'get-started', id: 'can-i-run-both-shopping-ads-and-free-listings-campaigns', action: 'expand' }`.
	- with `{ context: 'get-started', id: 'can-i-run-both-shopping-ads-and-free-listings-campaigns', action: 'collapse' }`.
	- with `{ context: 'get-started', id: 'how-can-i-get-the-ad-credit-offer', action: 'expand' }`.
	- with `{ context: 'get-started', id: 'how-can-i-get-the-ad-credit-offer', action: 'collapse' }`.
- [`Faqs`](../../js/src/pages/onboarding/setup-stepper/saved-ads-only-setup-stepper/setup-accounts/faqs.js#L29)
	- with `{ context: 'setup-ads-only', id: 'why-do-i-need-a-wp-account', action: 'expand' }`.
	- with `{ context: 'setup-ads-only', id: 'why-do-i-need-a-wp-account', action: 'collapse' }`.
- [`Faqs`](../../js/src/pages/onboarding/setup-stepper/setup-accounts/faqs.js#L68)
	- with `{ context: 'setup-mc-accounts', id: 'why-do-i-need-a-wp-account', action: 'expand' }`.
	- with `{ context: 'setup-mc-accounts', id: 'why-do-i-need-a-wp-account', action: 'collapse' }`.
	- with `{ context: 'setup-mc-accounts', id: 'why-do-i-need-a-google-mc-account', action: 'expand' }`.
	- with `{ context: 'setup-mc-accounts', id: 'why-do-i-need-a-google-mc-account', action: 'collapse' }`.

### [`gla_filter`](../../js/src/utils/tracks.js#L192)
Triggered when changing products & variations filter,
 with data that comes from
 `FilterPicker`'s `onFilterSelect` callback.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`report` | `string` | Name of the report (e.g. `"reports-products"`)
`filter` | `string` | Value of the filter (e.g. `"all" \| "single-product" \| "compare-products"`)
`filter_variation` | `string` | Value of the variation filter (e.g. `"single-variation" \| "compare-variations"`)
#### Emitters
- [`ProductsReportFilters`](../../js/src/pages/reports/products/products-report-filters.js#L44)
- [`ProgramsReportFilters`](../../js/src/pages/reports/programs/programs-report-filters.js#L38)

### [`gla_gen_ai_edit_image_confirmation_cancel_button_click`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L54)
Triggered when the "Cancel" button in the replace confirmation is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key the image belongs to.
`prompt_length` | `number` | The number of characters in the submitted, trimmed prompt.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L81) with `{ asset_key, prompt_length }` when the "Cancel" button in the confirmation is clicked.

### [`gla_gen_ai_edit_image_confirmation_replace_button_click`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L46)
Triggered when the "Replace image" button in the replace confirmation is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key the image belongs to.
`prompt_length` | `number` | The number of characters in the submitted, trimmed prompt.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L81) with `{ asset_key, prompt_length }` when the "Replace image" button in the confirmation is clicked.

### [`gla_gen_ai_edit_image_modal_close`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L21)
Triggered when the "Edit image" modal is dismissed.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key the image belongs to.
`prompt_length` | `number` | The number of characters in the trimmed prompt when the modal was dismissed.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L81) with `{ asset_key, prompt_length }` when the modal is dismissed.

### [`gla_gen_ai_edit_image_modal_generate_button_click`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L29)
Triggered when the "Generate" button in the "Edit image" modal is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key the image belongs to.
`prompt_length` | `number` | The number of characters in the submitted, trimmed prompt.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L81) with `{ asset_key, prompt_length }` when the "Generate" button is clicked.

### [`gla_gen_ai_edit_image_modal_generation_completed`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L37)
Triggered when a generation request from the "Edit image" modal completes.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key the image belongs to.
`prompt_length` | `number` | The number of characters in the submitted, trimmed prompt.
`is_successful` | `boolean` | Whether an edited image was returned and replaced the source image.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/edit-image-modal.js#L81) with `{ asset_key, prompt_length, is_successful }` when a generation request completes.

### [`gla_gen_ai_generate_with_prompt_button_click`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/index.js#L14)
Triggered when the "Generate with prompt" button of an image section is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key of the image section.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/index.js#L32) with `{ asset_key }` when the "Generate with prompt" button is clicked.

### [`gla_gen_ai_generate_with_prompt_modal_close`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/generate-with-prompt-modal.js#L27)
Triggered when the "Generate with prompt" modal is dismissed.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key the image is generated for.
`prompt_length` | `number` | The number of characters in the trimmed prompt when the modal was dismissed.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/generate-with-prompt-modal.js#L65) with `{ asset_key, prompt_length }` when the modal is dismissed.

### [`gla_gen_ai_generate_with_prompt_modal_generate_button_click`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/generate-with-prompt-modal.js#L35)
Triggered when the "Generate" button in the "Generate with prompt" modal is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key the image is generated for.
`prompt_length` | `number` | The number of characters in the submitted, trimmed prompt.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/generate-with-prompt-modal.js#L65) with `{ asset_key, prompt_length }` when the "Generate" button is clicked.

### [`gla_gen_ai_generate_with_prompt_modal_generation_completed`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/generate-with-prompt-modal.js#L43)
Triggered when a generation request from the "Generate with prompt" modal completes.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key the image is generated for.
`prompt_length` | `number` | The number of characters in the submitted, trimmed prompt.
`num_generated_images` | `number` | The number of images generated.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/generate-with-prompt-modal.js#L65) with `{ asset_key, prompt_length, num_generated_images }` when a generation request completes.

### [`gla_gen_ai_generate_with_prompt_modal_shown`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/generate-with-prompt-modal.js#L20)
Triggered when the "Generate with prompt" modal is shown.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`asset_key` | `string` | The asset key the image is generated for.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/generate-with-prompt/generate-with-prompt-modal.js#L65) with `{ asset_key }` when the modal is shown.

### [`gla_gen_ai_image_picker_add_selected_images_click`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/index.js#L24)
Triggered when the "Add selected images" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`final_url` | `string` | The final URL for which the images were generated.
`asset_key` | `string` | The asset key for which the images were generated.
`num_selected_images` | `number` | The number of images that were selected to be added.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/index.js#L53) when the "Add selected images" button is clicked.

### [`gla_gen_ai_image_picker_edit_button_click`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/index.js#L33)
Triggered when the per-image Edit button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`final_url` | `string` | The final URL for which the image was generated.
`asset_key` | `string` | The asset key the image belongs to.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/gen-ai-image-picker/index.js#L53) when the per-image Edit button is clicked.

### [`gla_gen_ai_progress_skip_button_click`](../../js/src/components/paid-ads/gen-ai-progress/skip-button.js#L12)
Triggered when the skip button is clicked during Gen AI asset generation progress.
#### Emitters
- [`SkipButton`](../../js/src/components/paid-ads/gen-ai-progress/skip-button.js#L27) when the skip button is clicked.

### [`gla_google_account_connect_button_click`](../../js/src/utils/tracks.js#L224)
Clicking on the button to connect Google account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | (`setup-mc`\|`setup-ads`\|`reconnect`) - indicate the button is clicked from which page.
`action` | `string` | (`authorization`\|`scope`) 	- `authorization` is used when the plugin has not been authorized yet and requests Google account access and permission scopes from users.   - `scope` is used when requesting required permission scopes from users in order to proceed with more plugin functions. Added with the Partial OAuth feature (aka Incremental Authorization).
#### Emitters
- [`AuthorizeAds`](../../js/src/components/google-ads-account-card/authorize-ads.js#L20) with `{ action: 'scope', context: 'setup-ads' }`
- [`ConnectGoogleAccountCard`](../../js/src/components/google-account-card/connect-google-account-card.js#L25) with `{ action: 'authorization', context: 'reconnect' }`
- [`ConnectGoogleComboAccountCard`](../../js/src/components/google-combo-account-card/connect-google-combo-account-card.js#L41) with `{ action: 'authorization', context: 'setup-mc' }`
- [`RequestFullAccessGoogleAccountCard`](../../js/src/components/google-account-card/request-full-access-google-account-card.js#L26)
	- with `{ action: 'scope', context: 'reconnect' }`
	- with `{ action: 'scope', context: 'setup-mc' }`

### [`gla_google_account_connect_different_account_button_click`](../../js/src/components/google-account-card/switch-account-button.js#L12)
Clicking on the "connect to a different Google account" button.
#### Emitters
- [`SwitchAccountButton`](../../js/src/components/google-account-card/switch-account-button.js#L25)

### [`gla_google_ads_promo_create_campaign_click`](../../js/src/meta-boxes/order-attribution/google-ads-promo.js#L44)
Google Ads Promo "Create campaign" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Context of the Google Ads Promo.
`href` | `string` | URL of the "Create campaign" button.
#### Emitters
- [`GoogleAdsPromo`](../../js/src/meta-boxes/order-attribution/google-ads-promo.js#L61) with `{ context: 'order-attribution-meta-box', href: 'admin.php?page=wc-admin&subpath=%2Fcampaigns%2Fcreate&path=%2Fgoogle%2Fdashboard' }`.

### [`gla_google_ads_promo_dismiss_click`](../../js/src/meta-boxes/channel-visibility/promo-cta.js#L14)
Google Ads Promo "Dismiss" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Context of the Google Ads Promo.
#### Emitters
- [`PromoCTA`](../../js/src/meta-boxes/channel-visibility/promo-cta.js#L29) with `{ context: channel-visibility-meta-box }`.

### [`gla_google_ads_promo_get_started_click`](../../js/src/meta-boxes/channel-visibility/get-started-cta.js#L14)
Google Ads Promo "Get started" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Context of the Google Ads Promo.
`href` | `string` | URL of the "Get started" button.
#### Emitters
- [`GetStartedCTA`](../../js/src/meta-boxes/channel-visibility/get-started-cta.js#L29) with `{ context: channel-visibility-meta-box, href: 'admin.php?page=wc-admin&path=%2Fgoogle%2Fsetup-mc' }`.
- [`GoogleAdsPromo`](../../js/src/meta-boxes/order-attribution/google-ads-promo.js#L61) with `{ context: 'order-attribution-meta-box', href: 'admin.php?page=wc-admin&path=%2Fgoogle%2Fsetup-mc' }`.

### [`gla_google_ads_promo_get_started_click`](../../js/src/meta-boxes/order-attribution/google-ads-promo.js#L36)
Google Ads Promo "Get started" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Context of the Google Ads Promo.
`href` | `string` | URL of the "Get started" button.
#### Emitters
- [`GetStartedCTA`](../../js/src/meta-boxes/channel-visibility/get-started-cta.js#L29) with `{ context: channel-visibility-meta-box, href: 'admin.php?page=wc-admin&path=%2Fgoogle%2Fsetup-mc' }`.
- [`GoogleAdsPromo`](../../js/src/meta-boxes/order-attribution/google-ads-promo.js#L61) with `{ context: 'order-attribution-meta-box', href: 'admin.php?page=wc-admin&path=%2Fgoogle%2Fsetup-mc' }`.

### [`gla_google_ads_promo_shown`](../../js/src/meta-boxes/channel-visibility/google-ads-promo.js#L29)
Google Ads Promo banner is shown.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Context of the Google Ads Promo.
#### Emitters
- [`GoogleAdsPromo`](../../js/src/meta-boxes/channel-visibility/google-ads-promo.js#L43) with `{ context: channel-visibility-meta-box }`.
- [`GoogleAdsPromo`](../../js/src/meta-boxes/order-attribution/google-ads-promo.js#L61) with `{ context: 'order-attribution-meta-box' }`.

### [`gla_google_ads_promo_shown`](../../js/src/meta-boxes/order-attribution/google-ads-promo.js#L29)
Google Ads Promo component is shown.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Context of the Google Ads Promo.
#### Emitters
- [`GoogleAdsPromo`](../../js/src/meta-boxes/channel-visibility/google-ads-promo.js#L43) with `{ context: channel-visibility-meta-box }`.
- [`GoogleAdsPromo`](../../js/src/meta-boxes/order-attribution/google-ads-promo.js#L61) with `{ context: 'order-attribution-meta-box' }`.

### [`gla_google_business_profile_account_disconnect_button_click`](../../js/src/pages/settings/disconnect-modal/confirm-modal.js#L206)
Clicking on the button to disconnect the Google Business Profile account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
#### Emitters
- [`exports`](../../js/src/pages/settings/disconnect-modal/confirm-modal.js#L242) When the user confirms the disconnection of the Google Business Profile account.

### [`gla_google_business_profile_check_again_button_click`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/no-locations-card/no-business-profile-account-notice.js#L19)
Clicking "Check again" to look for a Google Business Profile again after none was found.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/no-locations-card/no-business-profile-account-notice.js#L35) with `{ context: 'settings-business-profile' }`.

### [`gla_google_business_profile_connect_button_click`](../../js/src/pages/settings/accounts/google-business-profile-account-card/allow-access-google-business-profile-account-card.js#L26)
Clicking the button to grant the Google Business Profile scope.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
#### Emitters
- [`AllowAccessGoogleBusinessProfileAccountCard`](../../js/src/pages/settings/accounts/google-business-profile-account-card/allow-access-google-business-profile-account-card.js#L67)

### [`gla_google_business_profile_connection_try_again_button_click`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/connection-error-notice.js#L19)
Clicking "Try again" after connecting a Google Business Profile location failed.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
`retry_type` | `string` | Which step is retried. Possible values: 'connect' (falls back to the location picker), 'status_refresh' (refreshes the status of an already-connected location).
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/connection-error-notice.js#L40) with `{ context: 'settings-business-profile', retry_type: 'connect' | 'status_refresh' }`.

### [`gla_google_business_profile_create_account_button_click`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/create-new-link.js#L15)
Clicking the link to create a new Google Business Profile account off-site.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/create-new-link.js#L53) with `{ context: 'settings-business-profile' }`.

### [`gla_google_business_profile_create_location_button_click`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/create-new-link.js#L22)
Clicking the link to create a new Google Business Profile location off-site.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/create-new-link.js#L53) with `{ context: 'settings-business-profile' }`.

### [`gla_google_business_profile_location_connect_button_click`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/single-location-card/index.js#L16)
Clicking "Connect" to connect the one Google Business Profile location found.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/single-location-card/index.js#L32) with `{ context: 'settings-business-profile' }`.

### [`gla_google_business_profile_location_save_button_click`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/multiple-locations-card/connect-location-form.js#L19)
Clicking "Save" to connect the Google Business Profile location picked from several found.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/multiple-locations-card/connect-location-form.js#L36) with `{ context: 'settings-business-profile' }`.

### [`gla_google_business_profile_locations_try_again_button_click`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/locations-error-card/locations-error-notice.js#L15)
Clicking "Try again" after the Google Business Profile locations couldn't be loaded.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-business-profile-account-card/connect-google-business-profile-account-card/locations-error-card/locations-error-notice.js#L30) with `{ context: 'settings-business-profile' }`.

### [`gla_google_business_profile_post_link_click`](../../js/src/components/business-profile-share-control/index.js#L38)
Clicking the "View on Google Business Profile" link to a post shared to Google Business Profile.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates which editor the link was clicked in. Possible values: 'business-profile-share-panel' (block editor), 'business-profile-share-meta-box' (Classic Editor).
#### Emitters
- [`exports`](../../js/src/components/business-profile-share-control/index.js#L71) with `{ context }`.

### [`gla_google_business_profile_share_toggle_click`](../../js/src/components/business-profile-share-control/index.js#L29)
Turning the "Share on my Business Profile" toggle on or off.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates which editor the toggle was clicked in. Possible values: 'business-profile-share-panel' (block editor), 'business-profile-share-meta-box' (Classic Editor).
`status` | `string` | Whether sharing was turned on or off. Possible values: 'on', 'off'.
`is_shared` | `boolean` | Whether the post has already been shared to Google Business Profile.
#### Emitters
- [`exports`](../../js/src/components/business-profile-share-control/index.js#L71) with `{ context, status, is_shared }`.

### [`gla_google_business_profile_status_try_again_button_click`](../../js/src/pages/settings/accounts/google-business-profile-account-card/status-error-card.js#L19)
Clicking "Try again" after the Google Business Profile connection status couldn't be loaded.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-business-profile'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-business-profile-account-card/status-error-card.js#L35) with `{ context: 'settings-business-profile' }`.

### [`gla_google_mc_link_click`](../../js/src/utils/tracks.js#L234)
Clicking on a Google Merchant Center link.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates which page / module the link is in
`href` | `string` | Link's URL
#### Emitters
- [`ConnectedAccountDetail`](../../js/src/pages/settings/accounts/google-merchant-center-account-card/connected-account-detail.js#L24) with `{ context: 'settings-linked-accounts', href }`
- [`FreePerformanceCard`](../../js/src/pages/dashboard/summary-section/index.js#L24) with `{ context: 'dashboard' }`
- [`MetricNumber`](../../js/src/pages/reports/metric-number.js#L42) with `{ context: 'reports' }`

### [`gla_google_search_console_account_connect_button_click`](../../js/src/pages/settings/accounts/google-search-console-account-card/connect-google-search-console-account-card.js#L27)
Clicking on the button to connect the Google Search Console account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible values: 'settings-search-console', 'reports-search-console'.
#### Emitters
- [`ConnectGoogleSearchConsoleAccountCard`](../../js/src/pages/settings/accounts/google-search-console-account-card/connect-google-search-console-account-card.js#L41)
- [`ConnectPrompt`](../../js/src/pages/reports/search-console/connect-prompt/index.js#L93) with `{ context: 'reports-search-console' }`.

### [`gla_google_search_console_account_disconnect_button_click`](../../js/src/pages/settings/disconnect-modal/confirm-modal.js#L220)
Clicking on the button to disconnect the Google Search Console account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-search-console'.
#### Emitters
- [`exports`](../../js/src/pages/settings/disconnect-modal/confirm-modal.js#L242) When the user confirms the disconnection of the Google Search Console account.

### [`gla_google_search_console_connect_button_click`](../../js/src/pages/settings/accounts/google-search-console-account-card/incomplete-google-search-console-account-card/indicator.js#L36)
Clicking on the button to (re)connect the Google Search Console account — covers reconnecting after
 expiry, retrying after a failed attempt, and resuming a generic abandoned flow.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-search-console'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-search-console-account-card/incomplete-google-search-console-account-card/indicator.js#L52)

### [`gla_google_search_console_property_create_button_click`](../../js/src/pages/settings/accounts/google-search-console-account-card/incomplete-google-search-console-account-card/detail/property-selection.js#L34)
Clicking on the button to create a new Google Search Console property.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-search-console'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-search-console-account-card/incomplete-google-search-console-account-card/detail/property-selection.js#L55)

### [`gla_google_search_console_property_select_button_click`](../../js/src/pages/settings/accounts/google-search-console-account-card/incomplete-google-search-console-account-card/detail/property-selection.js#L27)
Clicking on the button to select an existing Google Search Console property.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-search-console'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-search-console-account-card/incomplete-google-search-console-account-card/detail/property-selection.js#L55)

### [`gla_google_search_console_settings_button_click`](../../js/src/pages/reports/search-console/connect-prompt/index.js#L77)
Clicking on the button to go to the Search Console card in the accounts settings.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'reports-search-console'.
#### Emitters
- [`ConnectPrompt`](../../js/src/pages/reports/search-console/connect-prompt/index.js#L93) with `{ context: 'reports-search-console' }`.

### [`gla_google_search_console_verify_button_click`](../../js/src/pages/settings/accounts/google-search-console-account-card/incomplete-google-search-console-account-card/detail/verification.js#L24)
Clicking on the button to verify the site for the selected Google Search Console property.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-search-console'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-search-console-account-card/incomplete-google-search-console-account-card/detail/verification.js#L41)

### [`gla_google_search_console_view_all_product_pages_link_click`](../../js/src/pages/reports/search-console/view-all-in-search-console-link.js#L24)
Clicking on the link to view all product pages in Google Search Console.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the link was clicked. Possible value: 'reports-search-console'.
#### Emitters
- [`ViewAllInSearchConsoleLink`](../../js/src/pages/reports/search-console/view-all-in-search-console-link.js#L54)

### [`gla_google_search_console_view_all_queries_link_click`](../../js/src/pages/reports/search-console/view-all-in-search-console-link.js#L17)
Clicking on the link to view all search queries in Google Search Console.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the link was clicked. Possible value: 'reports-search-console'.
#### Emitters
- [`ViewAllInSearchConsoleLink`](../../js/src/pages/reports/search-console/view-all-in-search-console-link.js#L54)

### [`gla_google_search_console_view_all_store_pages_link_click`](../../js/src/pages/reports/search-console/view-all-in-search-console-link.js#L31)
Clicking on the link to view all store pages in Google Search Console.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the link was clicked. Possible value: 'reports-search-console'.
#### Emitters
- [`ViewAllInSearchConsoleLink`](../../js/src/pages/reports/search-console/view-all-in-search-console-link.js#L54)

### [`gla_google_tag_manager_account_connect_button_click`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/connect-google-tag-manager-account-card/indicator.js#L14)
Clicking on the button to connect the selected Google Tag Manager account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-tag-manager'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/connect-google-tag-manager-account-card/indicator.js#L36)

### [`gla_google_tag_manager_account_disconnect_button_click`](../../js/src/pages/settings/disconnect-modal/confirm-modal.js#L213)
Clicking on the button to disconnect the Google Tag Manager account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-tag-manager'.
#### Emitters
- [`exports`](../../js/src/pages/settings/disconnect-modal/confirm-modal.js#L242) When the user confirms the disconnection of the Google Tag Manager account.

### [`gla_google_tag_manager_allow_access_button_click`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/allow-access-google-tag-manager-account-card.js#L20)
Clicking the button to grant the Google Tag Manager scope.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-tag-manager'.
#### Emitters
- [`AllowAccessGoogleTagManagerAccountCard`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/allow-access-google-tag-manager-account-card.js#L37)

### [`gla_google_tag_manager_check_connection_again_button_click`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/connect-google-tag-manager-account-card/account-selection/no-tag-manager-account-notice.js#L17)
Clicking on the button to re-check for a newly created Google Tag Manager account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-tag-manager'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/connect-google-tag-manager-account-card/account-selection/no-tag-manager-account-notice.js#L32)

### [`gla_google_tag_manager_connection_retry_button_click`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/connect-google-tag-manager-account-card/connection-error-notice.js#L29)
Clicking on the button to start a fresh Google Tag Manager connection attempt after a failed one.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-tag-manager'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/connect-google-tag-manager-account-card/connection-error-notice.js#L46)

### [`gla_google_tag_manager_container_connected`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/hooks/useRefreshGoogleTagManagerConnection.js#L17)
A Google Tag Manager container has been connected.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the container was connected. Possible value: 'settings-tag-manager'.
`gtm_account_id` | `string` | The connected Google Tag Manager account ID.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/hooks/useRefreshGoogleTagManagerConnection.js#L49)

### [`gla_google_tag_manager_container_select_button_click`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/incomplete-google-tag-manager-account-card/select-container/index.js#L18)
Clicking on the button to save the selected Google Tag Manager container.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-tag-manager'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/incomplete-google-tag-manager-account-card/select-container/index.js#L33)

### [`gla_google_tag_manager_create_account_button_click`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/connect-google-tag-manager-account-card/account-selection/create-new-account-link.js#L15)
Clicking the link to create a new Google Tag Manager account off-site.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-tag-manager'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/connect-google-tag-manager-account-card/account-selection/create-new-account-link.js#L38)

### [`gla_google_tag_manager_create_container_button_click`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/incomplete-google-tag-manager-account-card/create-new-container-button/index.js#L15)
Clicking the link that opens the modal to create a new Google Tag Manager container. Fires when
 the modal opens, not when a container has been created.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-tag-manager'.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/incomplete-google-tag-manager-account-card/create-new-container-button/index.js#L33)

### [`gla_google_tag_manager_injection_failure`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/hooks/useRefreshGoogleTagManagerConnection.js#L25)
A connected Google Tag Manager container has no public ID, so its snippet can't be injected.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the container was connected. Possible value: 'settings-tag-manager'.
`gtm_account_id` | `string` | The connected Google Tag Manager account ID.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-tag-manager-account-card/hooks/useRefreshGoogleTagManagerConnection.js#L49)

### [`gla_help_click`](../../js/src/components/help-icon-button/index.js#L13)
"Help" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates the place where the button is located, e.g. `setup-ads`.
#### Emitters
- [`HelpIconButton`](../../js/src/components/help-icon-button/index.js#L31)

### [`gla_import_assets_by_final_url_button_click`](../../js/src/components/paid-ads/asset-group/asset-group-header/assets-loader.js#L83)
Clicking on the "Scan for assets" button.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`type` | `string` | The type of the selected Final URL suggestion to be imported. Possible values: `post`, `term`, `homepage`.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-header/assets-loader.js#L99)

### [`gla_launch_paid_campaign_button_click`](../../js/src/utils/tracks.js#L212)
Triggered when the "Launch paid campaign" button is clicked to add a new paid campaign in the Google Ads setup flow.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`level` | `string` | The selected level of the budget recommendation, e.g. 'low', 'recommended', 'high', 'custom'.
`audiences` | `string` | Country codes of the paid campaign audience countries, e.g. `'US,JP,AU'`. This means the campaign is created with the multi-country targeting feature. Before this feature support, it was implemented as 'audience'.
`budget` | `number` | Daily average cost of the paid campaign
`source` | `string` | The data source of the budget recommendations, e.g. 'google-ads-api', 'fallback-database'.
`recommended_budget` | `number` | The recommended daily budget displayed to merchants regardless of the final amount they choose.
`has_confirmed_eu_political_content` | `boolean` | Whether the user has confirmed that the ads campaign contains EU political content.
#### Emitters
- [`SetupPaidAds`](../../js/src/pages/ads-onboarding/ads-stepper/setup-paid-ads.js#L55) on submit

### [`gla_link_youtube_account_button_click`](../../js/src/pages/settings/accounts/youtube-account-card/indicator.js#L14)
Clicking on the button to link the YouTube account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-youtube'.
#### Emitters
- [`Indicator`](../../js/src/pages/settings/accounts/youtube-account-card/indicator.js#L33) When the user clicks on the button to link the YouTube account.

### [`gla_mc_account_connect_button_click`](../../js/src/components/google-mc-account-card/connect-mc/index.js#L24)
Clicking on the button to connect an existing Google Merchant Center account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`id` | `number` | The account ID to be connected.
#### Emitters
- [`ConnectMC`](../../js/src/components/google-mc-account-card/connect-mc/index.js#L49)

### [`gla_mc_account_connect_different_account_button_click`](../../js/src/components/google-mc-account-card/disconnect-account-button.js#L16)
Clicking on the "connect to a different Google Merchant Center account" button.

### [`gla_mc_account_create_button_click`](../../js/src/components/google-mc-account-card/terms-modal/index.js#L16)
Clicking on the button to create a new Google Merchant Center account, after agreeing to the terms and conditions.
#### Emitters
- [`TermsModal`](../../js/src/components/google-mc-account-card/terms-modal/index.js#L29)

### [`gla_mc_account_reclaim_url_button_click`](../../js/src/components/google-mc-account-card/reclaim-url-card/index.js#L25)
Clicking on the button to reclaim URL for a Google Merchant Center account.
#### Emitters
- [`ReclaimUrlCard`](../../js/src/components/google-mc-account-card/reclaim-url-card/index.js#L40)

### [`gla_mc_account_switch_account_button_click`](../../js/src/components/google-mc-account-card/connect-mc/index.js#L31)
Clicking on the "Switch account" button to select a different Google Merchant Center account to connect.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | (`switch-url`\|`reclaim-url`) - indicate the button is clicked from which step.
#### Emitters
- [`ReclaimUrlCard`](../../js/src/components/google-mc-account-card/reclaim-url-card/index.js#L40) with `context: 'reclaim-url'`
- [`SwitchUrlCard`](../../js/src/components/google-mc-account-card/switch-url-card/index.js#L38) with `context: 'switch-url'`

### [`gla_mc_account_switch_url_button_click`](../../js/src/components/google-mc-account-card/switch-url-card/index.js#L23)
Clicking on the button to switch URL for a Google Merchant Center account.
#### Emitters
- [`SwitchUrlCard`](../../js/src/components/google-mc-account-card/switch-url-card/index.js#L38)

### [`gla_mc_account_warning_modal_confirm_button_click`](../../js/src/components/google-mc-account-card/warning-modal/index.js#L15)
Clicking on the "Yes, I want a new account" button in the warning modal for creating a new Google Merchant Center account.
#### Emitters
- [`WarningModal`](../../js/src/components/google-mc-account-card/warning-modal/index.js#L29)

### [`gla_modal_closed`](../../js/src/pages/price-benchmark/change-price-modal/index.js#L51)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
`product_id` | `number` | The ID of the product whose price is being changed.
`action` | `string` | The action taken to close the modal.
#### Emitters
- [`AttributeMappingTable`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L135) with `{ context: 'attribute-mapping-create-rule-modal', action }`
- [`ChangePrice`](../../js/src/pages/price-benchmark/change-price.js#L36) with `{ context: 'price-benchmark-change-price-modal', action: 'change-price' }`
- [`ChangePriceModal`](../../js/src/pages/price-benchmark/change-price-modal/index.js#L74) with `{ context: 'price-benchmark-change-price-modal', action: 'close' }` and the product ID.
- [`ConfirmMigrationModal`](../../js/src/components/mpn-migration-banner/confirm-migration-modal.js#L37) with `context: 'mpn_migration_banner'`
- [`Dashboard`](../../js/src/pages/dashboard/index.js#L43) when CES modal is closed.
- [`DeleteRuleButton`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L98) with `{ context: 'attribute-mapping-delete-rule-modal', action }`
- [`EditRuleButton`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L60) with `{ context: 'attribute-mapping-manage-rule-modal', action }`
- [`ReviewRequest`](../../js/src/pages/product-feed/review-request/index.js#L30) with `action: 'request-review-success' | 'maybe-later' | 'dismiss', context: REQUEST_REVIEW`
- [`SubmissionSuccessGuide`](../../js/src/pages/product-feed/submission-success-guide/index.js#L259) with `action: 'create-paid-campaign' | 'maybe-later' | 'view-product-feed' | 'dismiss' | 'view-enhanced-conversions-settings'`

### [`gla_modal_closed`](../../js/src/utils/tracks.js#L290)
A modal is closed.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates which modal is closed
`action` | `string` | Indicates the modal is closed by what action (e.g. `maybe-later`\|`dismiss` \| `create-another-campaign`)    - `maybe-later` is used when the "Maybe later" button on the modal is clicked    - `dismiss` is used when the modal is dismissed by clicking on "X" icon, overlay, generic "Cancel" button, or pressing ESC    - `create-another-campaign` is used when the button "Create another campaign" is clicked    - `create-paid-campaign` is used when the button "Create paid campaign" is clicked    - `confirm` is used when the button "Confirm", "Save"  or similar generic "Accept" button is clicked
#### Emitters
- [`AttributeMappingTable`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L135) with `{ context: 'attribute-mapping-create-rule-modal', action }`
- [`ChangePrice`](../../js/src/pages/price-benchmark/change-price.js#L36) with `{ context: 'price-benchmark-change-price-modal', action: 'change-price' }`
- [`ChangePriceModal`](../../js/src/pages/price-benchmark/change-price-modal/index.js#L74) with `{ context: 'price-benchmark-change-price-modal', action: 'close' }` and the product ID.
- [`ConfirmMigrationModal`](../../js/src/components/mpn-migration-banner/confirm-migration-modal.js#L37) with `context: 'mpn_migration_banner'`
- [`Dashboard`](../../js/src/pages/dashboard/index.js#L43) when CES modal is closed.
- [`DeleteRuleButton`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L98) with `{ context: 'attribute-mapping-delete-rule-modal', action }`
- [`EditRuleButton`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L60) with `{ context: 'attribute-mapping-manage-rule-modal', action }`
- [`ReviewRequest`](../../js/src/pages/product-feed/review-request/index.js#L30) with `action: 'request-review-success' | 'maybe-later' | 'dismiss', context: REQUEST_REVIEW`
- [`SubmissionSuccessGuide`](../../js/src/pages/product-feed/submission-success-guide/index.js#L259) with `action: 'create-paid-campaign' | 'maybe-later' | 'view-product-feed' | 'dismiss' | 'view-enhanced-conversions-settings'`

### [`gla_modal_content_link_click`](../../js/src/components/guide-page-content/index.js#L28)
Clicking on a text link within the modal content
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates which link is clicked
`href` | `string` | Link's URL
#### Emitters
- [`ContentLink`](../../js/src/components/guide-page-content/index.js#L46) with given `context, href`

### [`gla_modal_open`](../../js/src/pages/price-benchmark/change-price-modal/index.js#L45)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
`product_id` | `number` | The ID of the product whose price is being changed.
#### Emitters
- [`AttributeMappingTable`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L135) with `{ context: 'attribute-mapping-create-rule-modal' }`
- [`ChangePriceModal`](../../js/src/pages/price-benchmark/change-price-modal/index.js#L74) with `{ context: 'price-benchmark-change-price-modal' }` and the product ID.
- [`ConfirmMigrationModal`](../../js/src/components/mpn-migration-banner/confirm-migration-modal.js#L37) with `context: 'mpn_migration_banner'`
- [`DeleteRuleButton`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L98) with `{ context: 'attribute-mapping-delete-rule-modal' }`
- [`EditRuleButton`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L60) with `{ context: 'attribute-mapping-manage-rule-modal' }`
- [`ReviewRequest`](../../js/src/pages/product-feed/review-request/index.js#L30) with `context: REQUEST_REVIEW`
- [`SubmissionSuccessGuide`](../../js/src/pages/product-feed/submission-success-guide/index.js#L259) with `context: GUIDE_NAMES.SUBMISSION_SUCCESS`

### [`gla_modal_open`](../../js/src/utils/tracks.js#L303)
A modal is open
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates which modal is open
#### Emitters
- [`AttributeMappingTable`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L135) with `{ context: 'attribute-mapping-create-rule-modal' }`
- [`ChangePriceModal`](../../js/src/pages/price-benchmark/change-price-modal/index.js#L74) with `{ context: 'price-benchmark-change-price-modal' }` and the product ID.
- [`ConfirmMigrationModal`](../../js/src/components/mpn-migration-banner/confirm-migration-modal.js#L37) with `context: 'mpn_migration_banner'`
- [`DeleteRuleButton`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L98) with `{ context: 'attribute-mapping-delete-rule-modal' }`
- [`EditRuleButton`](../../js/src/pages/attribute-mapping/attribute-mapping-table.js#L60) with `{ context: 'attribute-mapping-manage-rule-modal' }`
- [`ReviewRequest`](../../js/src/pages/product-feed/review-request/index.js#L30) with `context: REQUEST_REVIEW`
- [`SubmissionSuccessGuide`](../../js/src/pages/product-feed/submission-success-guide/index.js#L259) with `context: GUIDE_NAMES.SUBMISSION_SUCCESS`

### [`gla_mpn_migration_banner_migration_failed`](../../js/src/components/mpn-migration-banner/index.js#L39)
The MPN migration could not be scheduled.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates where the migration was started from. Possible value: `mpn_migration_banner`.
`error` | `string` | The error message returned when scheduling the migration.
#### Emitters
- [`MpnMigrationBanner`](../../js/src/components/mpn-migration-banner/index.js#L58) with `{ context: 'mpn_migration_banner', error }` when the migration cannot be scheduled.

### [`gla_mpn_migration_banner_migration_scheduled`](../../js/src/components/mpn-migration-banner/index.js#L32)
The MPN migration was scheduled successfully.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates where the migration was started from. Possible value: `mpn_migration_banner`.
#### Emitters
- [`MpnMigrationBanner`](../../js/src/components/mpn-migration-banner/index.js#L58) with `{ context: 'mpn_migration_banner' }` when the migration is scheduled.

### [`gla_mpn_migration_banner_migration_start`](../../js/src/components/mpn-migration-banner/index.js#L25)
The "Start migration" button in the MPN migration confirmation dialog is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates where the migration was started from. Possible value: `mpn_migration_banner`.
#### Emitters
- [`MpnMigrationBanner`](../../js/src/components/mpn-migration-banner/index.js#L58) with `{ context: 'mpn_migration_banner' }` when the "Start migration" button is clicked.

### [`gla_mpn_migration_banner_status_link_click`](../../js/src/components/mpn-migration-banner/migration-status-link.js#L8)
The link to the Scheduled Actions page is clicked, to check the MPN migration progress.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates where the link was clicked. Possible value: `mpn_migration_banner`.
#### Emitters
- [`MigrationStatusLink`](../../js/src/components/mpn-migration-banner/migration-status-link.js#L22) with `{ context: 'mpn_migration_banner' }`

### [`gla_multilingual_flat_notice_settings_link_click`](../../js/src/pages/markets/components/markets-dashboard/multilingual-flat-shipping-notice/index.js#L17)

#### Emitters
- [`MultilingualFlatShippingNotice`](../../js/src/pages/markets/components/markets-dashboard/multilingual-flat-shipping-notice/index.js#L27) When the Settings link in the notice is clicked.

### [`gla_notifications_system_notification_cta_clicked`](../../js/src/notifications-system/notification.js#L55)
A merchant clicks a notification's CTA.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Where the notification is shown, e.g. `'marketing-overview'`.
`id` | `string` | The notification ID.
`href` | `string` | The CTA link's destination.
#### Emitters
- [`Notification`](../../js/src/notifications-system/notification.js#L78) with `{ context: 'marketing-overview', id, href }`.

### [`gla_notifications_system_notification_dismissed`](../../js/src/notifications-system/index.js#L26)
A merchant dismisses a notification.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Where the notification is shown, e.g. `'marketing-overview'`.
`id` | `string` | The notification ID.
#### Emitters
- [`createNotificationComponent`](../../js/src/notifications-system/index.js#L42) with `{ context: 'marketing-overview', id }`.

### [`gla_notifications_system_notification_shown`](../../js/src/notifications-system/notification.js#L47)
The `Notification` component is rendered.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Where the notification is shown, e.g. `'marketing-overview'`.
`id` | `string` | The notification ID.
#### Emitters
- [`Notification`](../../js/src/notifications-system/notification.js#L78) with `{ context: 'marketing-overview', id }`.

### [`gla_notifications_system_notifications_panel_shown`](../../js/src/notifications-system/woo-marketing-notifications-slot/components/notifications-panel/index.js#L22)
The `NotificationsPanel` component is rendered.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Where the panel is shown, e.g. `'marketing-overview'`.
#### Emitters
- [`NotificationsPanel`](../../js/src/notifications-system/woo-marketing-notifications-slot/components/notifications-panel/index.js#L35) with `{ context: 'marketing-overview' }`.

### [`gla_onboarding_complete_button_click`](../../js/src/pages/onboarding/setup-stepper/skip-button.js#L17)
Clicking on the skip paid ads button to complete the onboarding flow.
 The 'unknown' value of properties may means:
 - the final status has not yet been resolved when recording this event
 - the status is not available, for example, the billing status is unknown if Google Ads account is not yet connected
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`google_ads_account_status` | `string` | The connection status of merchant's Google Ads addcount, e.g. 'connected', 'disconnected', 'incomplete'
`billing_method_status` | `string` | The status of billing method of merchant's Google Ads addcount e.g. 'unknown', 'pending', 'approved', 'cancelled'
`campaign_form_validation` | `string` | Whether the entered paid campaign form data are valid, e.g. 'unknown', 'valid', 'invalid'

### [`gla_onboarding_complete_with_paid_ads_button_click`](../../js/src/pages/onboarding/setup-stepper/setup-paid-ads.js#L41)
Clicking on the "Complete setup" button to complete the onboarding flow with paid ads.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`level` | `string` | The selected level of the budget recommendation, e.g. 'low', 'recommended', 'high', 'custom'.
`budget` | `number` | The budget for the campaign
`audiences` | `string` | The targeted audiences for the campaign
`source` | `string` | The data source of the budget recommendations, e.g. 'google-ads-api', 'fallback-database'.
`recommended_budget` | `number` | The recommended daily budget displayed to merchants regardless of the final amount they choose.
#### Emitters
- [`exports`](../../js/src/pages/onboarding/setup-stepper/setup-paid-ads.js#L66)

### [`gla_onboarding_with_cyo_incentive_selected`](../../js/src/pages/onboarding/setup-stepper/setup-paid-ads.js#L52)
Selecting a "Choose Your Own" incentive offer when setting up paid ads during onboarding.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the incentive offer is selected, e.g. 'create-ads', 'edit-ads', 'setup-ads', 'setup-mc', or 'setup-ads-only'.
`level` | `string` | The level of the selected incentive offer, e.g. 'low', 'medium', or 'high'.
#### Emitters
- [`exports`](../../js/src/pages/onboarding/setup-stepper/setup-paid-ads.js#L66)

### [`gla_open_ads_account_claim_invitation_button_click`](../../js/src/components/google-ads-account-card/claim-account-button.js#L15)
Clicking on the button to open the invitation page for claiming the newly created Google Ads account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates the place where the button is located.
`step` | `string` | Indicates the step in the onboarding process.
#### Emitters
- [`ClaimAccountButton`](../../js/src/components/google-ads-account-card/claim-account-button.js#L32) When the user clicks on the button to claim the account.

### [`gla_paid_campaign_step`](../../js/src/utils/tracks.js#L250)
Triggered when moving to another step during creating/editing a campaign.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`triggered_by` | `string` | Indicates which button triggered this event
`action` | `string` | User's action or/and objective (e.g. `go-to-step-2`)
`context` | `string \| undefined` | Indicates where this event happened
#### Emitters
- [`CreatePaidAdsCampaign`](../../js/src/pages/create-paid-ads-campaign/index.js#L61)
	- with `{ context: 'create-ads', triggered_by: 'step1-continue-button', action: 'go-to-step2' }`.
	- with `{ context: 'create-ads', triggered_by: 'stepper-step1-button', action: 'go-to-step1' }`.
- [`EditPaidAdsCampaign`](../../js/src/pages/edit-paid-ads-campaign/index.js#L71)
	- with `{ context: 'edit-ads', triggered_by: 'step1-continue-button', action: 'go-to-step2' }`.
	- with `{ context: 'edit-ads', triggered_by: 'stepper-step1-button', action: 'go-to-step1' }`.

### [`gla_pmax_assets_improvements_banner_shown`](../../js/src/components/pmax-improve-assets-banner/banner.js#L21)
When the banner is shown.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the banner is shown. Set to 'pmax_assets_improvements_banner'.
#### Emitters
- [`Banner`](../../js/src/components/pmax-improve-assets-banner/banner.js#L62) when the banner is displayed.

### [`gla_pmax_assets_improvements_dismiss_clicked`](../../js/src/components/pmax-improve-assets-banner/banner.js#L36)
When the banner is dismissed by clicking the "Dismiss" button or the close icon.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the banner was dismissed. Set to 'pmax_assets_improvements_banner'.
`campaign_id` | `number` | The ID of the PMAX campaign for which the banner was dismissed.
#### Emitters
- [`Banner`](../../js/src/components/pmax-improve-assets-banner/banner.js#L62) when the banner is dismissed.

### [`gla_pmax_assets_improvements_improve_assets_clicked`](../../js/src/components/pmax-improve-assets-banner/banner.js#L28)
When the "Improve Assets" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the banner is shown. Set to 'pmax_assets_improvements_banner'.
`campaign_id` | `number` | The ID of the PMAX campaign for which assets are being improved.
#### Emitters
- [`Banner`](../../js/src/components/pmax-improve-assets-banner/banner.js#L62) when the "Improve Assets" button is clicked.

### [`gla_price_benchmarks_change_price_clicked`](../../js/src/pages/price-benchmark/change-price.js#L19)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
`product_id` | `number` | The ID of the product whose price is being changed.
#### Emitters
- [`ChangePrice`](../../js/src/pages/price-benchmark/change-price.js#L36) with `{ context: 'price-benchmark-change-price-modal' }` and the product ID.

### [`gla_price_benchmarks_change_price_edited`](../../js/src/pages/price-benchmark/change-price-modal/price-input-footer.js#L23)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the event is triggered.
`product_id` | `number` | The ID of the product whose price is being changed.
`previous_price` | `number` | The previous price of the product.
`recommended_price` | `number` | The recommended price for the product.
`changed_price` | `number` | The new price set for the product.
`currency` | `string` | The currency of the product price.
`gtin` | `string` | The global unique identifier (e.g., GTIN) for the product.
#### Emitters
- [`PriceInputFooter`](../../js/src/pages/price-benchmark/change-price-modal/price-input-footer.js#L52)

### [`gla_price_benchmarks_shown`](../../js/src/pages/price-benchmark/price-benchmark-suggestions/index.js#L180)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context of the event.
`suggestions` | `number` | The number of suggestions shown.
#### Emitters
- [`PriceBenchmarkSuggestions`](../../js/src/pages/price-benchmark/price-benchmark-suggestions/index.js#L200) with `{ context: 'price-benchmark-suggestions' }` and the suggestions count.

### [`gla_raise_budget_recommendation_badge_campaigns`](../../js/src/pages/dashboard/all-programs-table-card/index.js#L66)
When there are campaigns with budget recommendations in the table.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the banner was dismissed. Set to 'programs-table-card'.
`campaign_ids` | `Array<number>` | The IDs of the campaigns with budget recommendations.
#### Emitters
- [`AllProgramsTableCard`](../../js/src/pages/dashboard/all-programs-table-card/index.js#L82) when there are campaigns with budget recommendations in the table.

### [`gla_raise_budget_recommendation_banner_shown`](../../js/src/components/raise-budget-recommendation-banner/banner.js#L24)
When the banner is shown.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the banner is shown. Set to 'raise_budget_recommendation_banner'.
#### Emitters
- [`Banner`](../../js/src/components/raise-budget-recommendation-banner/banner.js#L65) when the banner is displayed.

### [`gla_raise_budget_recommendation_banner_view_recommendation_clicked`](../../js/src/components/raise-budget-recommendation-banner/banner.js#L31)
When the "View recommendation" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the banner is shown. Set to 'raise_budget_recommendation_banner'.
`campaign_id` | `number` | The ID of the campaign for which the recommendation is being viewed.
#### Emitters
- [`Banner`](../../js/src/components/raise-budget-recommendation-banner/banner.js#L65) when the "View recommendation" button is clicked.

### [`gla_raise_budget_recommendation_dismiss_clicked`](../../js/src/components/raise-budget-recommendation-banner/banner.js#L39)
When the banner is dismissed by clicking the "Dismiss" button or the close icon.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the banner was dismissed. Set to 'raise_budget_recommendation_banner'.
`campaign_id` | `number` | The ID of the campaign for which the banner was dismissed.
#### Emitters
- [`Banner`](../../js/src/components/raise-budget-recommendation-banner/banner.js#L65) when the banner is dismissed.

### [`gla_raise_budget_recommendation_option_selected`](../../js/src/components/paid-ads/budget-setup/budget-setup.js#L62)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context where the event is fired. Value: `budget-setup`.
`level` | `string` | The budget recommendation level selected by the user. Possible values: `low`, `recommended`, or `high`.
`budget` | `string` | The daily budget amount selected by the user.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/budget-setup/budget-setup.js#L81) when a budget recommendation option with uplift is selected.

### [`gla_request_review`](../../js/src/pages/product-feed/review-request/review-request-modal.js#L19)
Triggered when request review button is clicked
#### Emitters
- [`ReviewRequestModal`](../../js/src/pages/product-feed/review-request/review-request-modal.js#L58)

### [`gla_request_review_failure`](../../js/src/pages/product-feed/review-request/review-request-modal.js#L31)
Triggered when the request review fails
#### Emitters
- [`ReviewRequestModal`](../../js/src/pages/product-feed/review-request/review-request-modal.js#L58)

### [`gla_request_review_issues_solved_checkbox_click`](../../js/src/pages/product-feed/review-request/review-request-modal.js#L37)
Triggered when clicking on the checkbox
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`action` | `'check'\|'uncheck'` | Indicates if the checkbox is checked or unchecked
#### Emitters
- [`ReviewRequestModal`](../../js/src/pages/product-feed/review-request/review-request-modal.js#L58) with `action: 'checked' | 'unchecked'`

### [`gla_request_review_success`](../../js/src/pages/product-feed/review-request/review-request-modal.js#L25)
Triggered when the request review is successful
#### Emitters
- [`ReviewRequestModal`](../../js/src/pages/product-feed/review-request/review-request-modal.js#L58)

### [`gla_reselect_another_final_url_button_click`](../../js/src/components/paid-ads/asset-group/asset-group-header/final-url-card.js#L24)
Clicking on the "Or, select another page" button.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-header/final-url-card.js#L40)

### [`gla_reviews_badge_widget_toggle`](../../js/src/pages/settings/google-customer-reviews/index.js#L48)
Triggered when the badge widget toggle is changed, after the save attempt.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`enabled` | `boolean` | Whether the badge widget was enabled or disabled.
#### Emitters
- [`GoogleCustomerReviewsSettings`](../../js/src/pages/settings/google-customer-reviews/index.js#L66) after each attempt to save the badge widget setting.

### [`gla_reviews_collection_toggle`](../../js/src/pages/settings/google-customer-reviews/index.js#L41)
Triggered when the review-collection toggle is changed, after the save attempt.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`enabled` | `boolean` | Whether review collection was enabled or disabled.
#### Emitters
- [`GoogleCustomerReviewsSettings`](../../js/src/pages/settings/google-customer-reviews/index.js#L66) after each attempt to save the review-collection setting.

### [`gla_reviews_settings_gcr_enrollment_help_click`](../../js/src/pages/settings/google-customer-reviews/index.js#L32)
Triggered when the "Learn how" button is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates the place where the button is located, e.g. `reviews-settings`.
`link_id` | `string` | Identifier of the clicked link, e.g. `gcr-enrollment-help`.
`href` | `string` | Destination URL of the clicked link.

### [`gla_save_button_clicked`](../../js/src/pages/markets/components/edit-market-modal/modal-footer.js#L19)
Event fired when the "Save" button in the EditMarketModal is clicked.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The context in which the save button click happened, e.g. "edit_market_modal".
#### Emitters
- [`ModalFooter`](../../js/src/pages/markets/components/edit-market-modal/modal-footer.js#L36) when the save button is clicked with context of "edit_market_modal"

### [`gla_search_console_report_viewed`](../../js/src/pages/reports/search-console/index.js#L17)
The Organic search report is viewed.
#### Emitters
- [`SearchConsoleReport`](../../js/src/pages/reports/search-console/index.js#L28) each time the Organic search tab is opened.

### [`gla_set_up_merchant_center_click`](../../js/src/pages/settings/accounts/google-merchant-center-account-card/connect-button.js#L12)
The Merchant Center "Connect" button is clicked from Settings > Accounts.
 Formerly labelled "Set up Merchant Center"; event name kept for analytics continuity.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The page context. Possible value: 'settings-linked-accounts'.
#### Emitters
- [`ConnectButton`](../../js/src/pages/settings/accounts/google-merchant-center-account-card/connect-button.js#L28) with `{ context: 'settings-linked-accounts' }`

### [`gla_setup_ads`](../../js/src/utils/tracks.js#L242)
Triggered on events during ads onboarding
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`triggered_by` | `string` | Indicates which button triggered this event
`action` | `string` | User's action or/and objective (e.g. `leave`, `go-to-step-2`)
#### Emitters
- [`AdsStepper`](../../js/src/pages/ads-onboarding/ads-stepper/index.js#L29)
	- with `{ triggered_by: 'step1-continue-button', action: 'go-to-step2' }`.
	- with `{ triggered_by: 'stepper-step1-button', action: 'go-to-step1'}`.
- [`SetupTopBar`](../../js/src/pages/ads-onboarding/setup-top-bar.js#L17) with given `{ triggered_by: 'back-button', action: 'leave' }` when back button is clicked.

### [`gla_setup_ads_faq`](../../js/src/components/paid-ads/ads-campaign/faqs.js#L12)
Clicking on faq items to collapse or expand it in the Onboarding Flow or creating/editing a campaign
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`id` | `string` | FAQ identifier
`action` | `string` | (`expand`\|`collapse`)
#### Emitters
- [`Faqs`](../../js/src/components/paid-ads/ads-campaign/faqs.js#L25)

### [`gla_setup_mc`](../../js/src/utils/tracks.js#L203)
Setup Merchant Center
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`triggered_by` | `string` | Indicates which button triggered this event
`action` | `string` | User's action or/and objective (e.g. `leave`, `go-to-step-2`)
`context` | `string \| undefined` | Indicates which CTA is clicked
#### Emitters
- [`GetStartedCard`](../../js/src/pages/get-started/get-started-card/index.js#L23) with `{ triggered_by: 'start-onboarding-button', action: 'go-to-onboarding', context: 'get-started' }`.
- [`GetStartedWithHeroCard`](../../js/src/pages/get-started/get-started-with-hero-card/index.js#L24) with `{ triggered_by: 'start-onboarding-button', action: 'go-to-onboarding', context: 'get-started-with-hero' }`.
- [`SavedSetupStepper`](../../js/src/pages/onboarding/setup-stepper/saved-setup-stepper.js#L49)
	- with `{ triggered_by: 'step1-continue-button' | 'step2-continue-button', action: 'go-to-step2' | 'go-to-step3' }`.
	- with `{ triggered_by: 'stepper-step1-button' | 'stepper-step2-button', action: 'go-to-step1' | 'go-to-step2' }`.
- [`SetupTopBar`](../../js/src/pages/onboarding/setup-top-bar.js#L17) with `{ triggered_by: 'back-button', action: 'leave' }`.

### [`gla_shipping_notice_merchant_center_link_click`](../../js/src/pages/markets/components/market-fields/shipping-section/shipping-notice/index.js#L17)

#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`url` | `string` | The URL of the link that was clicked.
#### Emitters
- [`ShippingNotice`](../../js/src/pages/markets/components/market-fields/shipping-section/shipping-notice/index.js#L27) when the Merchant Center link in the notice is clicked.

### [`gla_shipping_rate_notice_shipping_settings_link_click`](../../js/src/pages/markets/components/market-fields/shipping-section/shipping-rate-controls/shipping-rate-notice/index.js#L13)

#### Emitters
- [`ShippingRateNotice`](../../js/src/pages/markets/components/market-fields/shipping-section/shipping-rate-controls/shipping-rate-notice/index.js#L22) When the shipping settings link in the notice is clicked.

### [`gla_skip_campaign_creation_survey`](../../js/src/pages/onboarding/setup-stepper/skip-paid-ads-confirmation-modal/survey-modal.js#L22)
Send survey responses when the user skips the paid ads setup.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Name of the context where the survey was triggered (e.g. 'skip-paid-ads-survey-modal').
`your_role` | `string` | The role of the user (e.g. 'owner', 'developer', 'agency', 'marketing_lead', 'other').
`your_role_text` | `string` | Text input for the user's role if 'other' is selected.
`i_already_have_ads_on_google` | `boolean` | Indicates if the user already has ads on Google.
`i_dont_have_the_budget_to_create_ads_now` | `boolean` | Indicates if the user doesn't have the budget to create ads now.
`ive_tried_google_ads_before_without_success` | `boolean` | Indicates if the user has tried Google ads before without success.
`i_dont_want_ads_on_google` | `boolean` | Indicates if the user doesn't want ads on Google.
`i_dont_want_ads_on_google_text` | `string` | Text input for the reason why the user doesn't want ads on Google.
`ill_create_ads_later` | `boolean` | Indicates if the user will create ads later.
`ill_create_ads_later_text` | `string` | Text input for the reason why the user will create ads later.
`i_dont_have_time` | `boolean` | Indicates if the user doesn't have time.
`other` | `boolean` | Indicates if the user has another reason.
`other_text` | `string` | Text input for the user's other reason.
#### Emitters
- [`SurveyModal`](../../js/src/pages/onboarding/setup-stepper/skip-paid-ads-confirmation-modal/survey-modal.js#L51) with the survey responses and context 'skip-paid-ads-survey-modal'.

### [`gla_submit_campaign_button_click`](../../js/src/components/paid-ads/asset-group/asset-group.js#L33)
Clicking on the submit button on the campaign creation or editing page.
 If a value is recorded as `unknown`, it's because no assets are imported and therefore unknown.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicate the place where the button is located. Possible values: `campaign-creation`, `campaign-editing`.
`action` | `string` | Indicate which submit button is clicked. Possible values: `submit-campaign-and-assets`, `submit-campaign-only`.
`audiences` | `string` | Country codes of the campaign audience countries, e.g. `US,JP,AU`.
`budget` | `string` | Daily average cost of the campaign.
`assets_validation` | `string` | Whether all asset values are valid or at least one invalid. Possible values: `valid`, `invalid`, `unknown`.
`campaign_id` | `string` | The ID of the campaign being created or edited, or `new` if it's a new campaign.
`number_of_business_name` | `string` | The number of this asset in string type or `unknown`.
`number_of_marketing_image` | `string` | Same as above.
`number_of_square_marketing_image` | `string` | Same as above.
`number_of_portrait_marketing_image` | `string` | Same as above.
`number_of_logo` | `string` | Same as above.
`number_of_headline` | `string` | Same as above.
`number_of_long_headline` | `string` | Same as above.
`number_of_description` | `string` | Same as above.
`number_of_call_to_action_selection` | `string` | Same as above.
`number_of_final_url` | `string` | Same as above.
`number_of_display_url_path` | `string` | Same as above.
`number_of_youtube_videos` | `string` | Same as above.
`has_raise_budget_recommendation` | `boolean` | Whether there is a budget recommendation that suggests raising the budget.
`level` | `string` | The budget recommendation level selected by the user. Possible values: `low`, `current`, `recommended`, `high`, or `custom`.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group.js#L73)

### [`gla_supported_products_confirmation`](../../js/src/pages/settings/accounts/google-merchant-center-account-card/confirm-supported-products-modal.js#L24)
Confirming that the merchant sells products supported by Google.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`action` | `string` | (`confirm`\|`cancel`\|`success`\|`error`) Confirmation action.
`context` | `string` | Page context. Always `settings-merchant-center-supported-products`.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-merchant-center-account-card/confirm-supported-products-modal.js#L42) with `{ action: 'confirm'|'cancel'|'success'|'error', context: 'settings-merchant-center-supported-products' }`

### [`gla_supported_products_confirmation_button_click`](../../js/src/pages/settings/accounts/google-merchant-center-account-card/service-based-content.js#L21)
The "Confirm that I sell supported products" button is clicked from Settings > Accounts.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Page context. Always `settings-merchant-center-supported-products`.
#### Emitters
- [`exports`](../../js/src/pages/settings/accounts/google-merchant-center-account-card/service-based-content.js#L37) with `{ context: 'settings-merchant-center-supported-products' }`

### [`gla_table_go_to_page`](../../js/src/utils/tracks.js#L82)
When table pagination is changed by entering page via "Go to page" input.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Name of the table
`page` | `string` | Page number (starting at 1)
#### Emitters
- [`ProductFeedTableCard`](../../js/src/pages/product-feed/product-feed-table-card/index.js#L65) with `context: 'product-feed'`
- [`recordTablePageEvent`](../../js/src/utils/tracks.js#L166) with the given `{ context, page }`.

### [`gla_table_header_toggle`](../../js/src/components/app-table-card/index.js#L12)
Toggling display of table columns
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`report` | `string` | Name of the report table (e.g. `"dashboard" \| "reports-programs" \| "reports-products" \| "reports-search-queries" \| "reports-product-pages" \| "product-feed"`)
`column` | `string` | Name of the column
`status` | `'on' \| 'off'` | Indicates if the column was toggled on or off.
#### Emitters
- [`AppTableCard`](../../js/src/components/app-table-card/index.js#L74) upon toggling column visibility
- [`recordColumnToggleEvent`](../../js/src/components/app-table-card/index.js#L29) with given `report: trackEventReportId, column: toggled`

### [`gla_table_page_click`](../../js/src/utils/tracks.js#L90)
When table pagination is clicked
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Name of the table
`direction` | `string` | Direction of page to be changed. `("next" \| "previous")`
#### Emitters
- [`ProductFeedTableCard`](../../js/src/pages/product-feed/product-feed-table-card/index.js#L65) with `context: 'product-feed'`
- [`recordTablePageEvent`](../../js/src/utils/tracks.js#L166) with the given `{ context, direction }`.

### [`gla_table_sort`](../../js/src/components/app-table-card/index.js#L38)
Sorting table
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`report` | `string` | Name of the report table (e.g. `"dashboard" \| "reports-programs" \| "reports-products" \| "reports-search-queries" \| "reports-product-pages" \| "product-feed"`)
`column` | `string` | Name of the column
`direction` | `string` | (`asc`\|`desc`)
#### Emitters
- [`AppTableCard`](../../js/src/components/app-table-card/index.js#L74) upon sorting table by column
- [`recordTableSortEvent`](../../js/src/components/app-table-card/index.js#L55) with given props.

### [`gla_texts_editor_generate_button_click`](../../js/src/components/paid-ads/asset-group/asset-group-editor/texts-editor.js#L35)
Triggered when the generate texts button is clicked in the TextsEditor component. Event properties include finalUrl and assetKey.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`finalUrl` | `string` | The final URL for the ad.
`assetKey` | `string` | The key of the text asset.
#### Emitters
- [`exports`](../../js/src/components/paid-ads/asset-group/asset-group-editor/texts-editor.js#L62) when the generate texts button is clicked in the TextsEditor component.

### [`gla_tooltip_viewed`](../../js/src/components/help-popover/index.js#L16)
Viewing tooltip
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`id` | `string` | Tooltip identifier.
#### Emitters
- [`HelpPopover`](../../js/src/components/help-popover/index.js#L32) with the given `id`.

### [`gla_unclaimed_incentive_notice_apply_offer_click`](../../js/src/components/unclaimed-incentive-notice/index.js#L19)
Triggered when the "Apply in Google Ads" button is clicked in the unclaimed incentive notice.
#### Emitters
- [`UnclaimedIncentiveNotice`](../../js/src/components/unclaimed-incentive-notice/index.js#L33) when the "Apply in Google Ads" button is clicked.

### [`gla_wc_store_address_validation`](../../js/src/components/contact-information/store-address-card.js#L32)
Track how many times and what fields the store address is having validation errors.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`path` | `string` | The path used in the page from which the event tracking was sent, e.g. `"/google/setup-mc"` or `"/google/settings"`.
`subpath` | `string\|undefined` | The subpath used in the page, e.g. `"/edit-store-address"` or `undefined` when there is no subpath.
`country_code` | `string` | The country code of store address, e.g. `"US"`.
`missing_fields` | `string` | The string of the missing required fields of store address separated by comma, e.g. `"city,postcode"`.
#### Emitters
- [`StoreAddressCard`](../../js/src/components/contact-information/store-address-card.js#L49) Whenever the new store address data is fetched after clicking "Update store address" button.

### [`gla_wordpress_account_connect_button_click`](../../js/src/components/wpcom-account-card/connect-wpcom-account-card.js#L18)
Clicking on the button to connect WordPress.com account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | (`setup-mc`\|`reconnect`) - indicates from which page the button was clicked.
#### Emitters
- [`ConnectWPComAccountCard`](../../js/src/components/wpcom-account-card/connect-wpcom-account-card.js#L28)

### [`gla_youtube_account_connect_button_click`](../../js/src/pages/settings/accounts/youtube-account-card/connect-youtube-account-card.js#L21)
Clicking on the button to connect YouTube account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-youtube'.
#### Emitters
- [`ConnectYouTubeAccountCard`](../../js/src/pages/settings/accounts/youtube-account-card/connect-youtube-account-card.js#L35)

### [`gla_youtube_account_disconnect_button_click`](../../js/src/pages/settings/disconnect-modal/confirm-modal.js#L199)
Clicking on the button to disconnect the YouTube account.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | Indicates from which page the button was clicked. Possible value: 'settings-youtube'.
#### Emitters
- [`exports`](../../js/src/pages/settings/disconnect-modal/confirm-modal.js#L242) When the user confirms the disconnection of the YouTube account.

### [`gla_youtube_shopping_tour_close_button_click`](../../js/src/components/tours/youtube-shopping-tour.js#L26)
When the tour is closed.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The tour context, e.g. "youtube_shopping_tour"
`source` | `string` | The source of the close event, e.g. "done-btn" \| "close-btn" \| "skip-btn"
#### Emitters
- [`exports`](../../js/src/components/tours/youtube-shopping-tour.js#L39) with `{ context: "youtube_shopping_tour", source: "done-btn" | "close-btn" | "skip-btn" }`

### [`gla_youtube_shopping_tour_shown`](../../js/src/components/tours/youtube-shopping-tour.js#L19)
When the tour is shown.
#### Properties
| name | type | description |
| ---- | ---- | ----------- |
`context` | `string` | The tour context, e.g. "youtube_shopping_tour"
#### Emitters
- [`exports`](../../js/src/components/tours/youtube-shopping-tour.js#L39) with `{ context: "youtube_shopping_tour" }`

<!---
End of `woocommerce-grow-tracking-jsdoc`-generated content.
-->
</woocommerce-grow-tracking-jsdoc>
