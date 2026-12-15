/**
 * @typedef {import('~/data/actions').CountryCode} CountryCode
 */

/**
 * @typedef {Object} GeneralState
 * @property {string} version The version of this extension. Null if not yet connected.
 * @property {number | null} mcId The ID of the connected Google Merchant Center account. Null if not yet connected.
 * @property {number | null} adsId The ID of the connected Google Ads account. Null if not yet connected.
 */

/**
 * @typedef {Object} GoogleMCAccount
 * @property {number} id Account ID. It's 0 if not yet connected.
 * @property {string} status Connection status.
 */

/**
 * @typedef {Object} SuggestedAssets
 * @property {string} business_name The name of merchant's business or brand.
 * @property {string} final_url The page URL on merchant's website that people reach when they click the ad.
 * @property {string[]} headline The headlines for the ad.
 * @property {string[]} long_headline The headlines for the larger ad.
 * @property {string[]} description The descriptive text for the ad to provide additional context or details.
 * @property {string[]} marketing_image The URLs of the landscape images.
 * @property {string[]} square_marketing_image The URLs of the square images.
 * @property {string[]} portrait_marketing_image The URLs of the portrait images.
 * @property {string[]} logo The URLs of the logo images.
 * @property {string[]} display_url_path The path part of the display URL on the ad.
 * @property {string | null} call_to_action_selection The call-to-action text on the ad to let users know what the ad will get them to do. `null` if not selected.
 * @property {string[]} youtube_video The YouTube video IDs.
 */

/**
 * @typedef {Object} AssetEntity
 * @property {number} id The ID of the asset.
 * @property {string} content The content of the asset.
 */

/**
 * @typedef {Object} AssetsDictionary
 * @property {AssetEntity} [business_name] The name of merchant's business or brand.
 * @property {AssetEntity[]} [headline] The headlines for the ad.
 * @property {AssetEntity[]} [long_headline] The headlines for the larger ad.
 * @property {AssetEntity[]} [description] The descriptive text for the ad to provide additional context or details.
 * @property {AssetEntity[]} [marketing_image] The URLs of the landscape images.
 * @property {AssetEntity[]} [square_marketing_image] The URLs of the square images.
 * @property {AssetEntity[]} [portrait_marketing_image] The URLs of the portrait images.
 * @property {AssetEntity[]} [logo] The URLs of the logo images.
 * @property {AssetEntity} [call_to_action_selection] The call-to-action text on the ad to let users know what the ad will get them to do. `null` if not selected.
 * @property {AssetEntity} [youtube_video] The YouTube video ID.
 */

/**
 * @typedef {Object} AssetEntityGroup
 * @property {number} id The ID of the asset group.
 * @property {AssetsDictionary} assets The asset entities of the asset group.
 * @property {string} final_url The page URL on merchant's website that people reach when they click the ad.
 * @property {string[]} display_url_path The path part of the display URL on the ad.
 */

/**
 * @typedef {Object} AssetOperations
 * @property {number | null} id The ID of the asset. Set `null` to indicate the asset creation operation.
 * @property {string | null} content The content of the asset. Set `null` to indicate the asset deletion operation.
 * @property {string} field_type The enum field type of the asset.
 */

/**
 * @typedef {Object} AssetEntityGroupUpdateBody
 * @property {string} final_url The page URL on merchant's website that people reach when they click the ad.
 * @property {string} path1 The first path of the display URL on the ad.
 * @property {string} path2 The second path of the display URL on the ad.
 * @property {AssetOperations[]} assets The creation and deletion operations for updating the asset group.
 */

/**
 * @typedef {Object} AdsBudgetMetricsEntity
 * @property {number} conversions The estimated number of conversions (unit sales) for a typical week.
 * @property {number} conversionsValue The estimated total value of all the conversions (sales volume) the campaign will generate in a week.
 * @property {number} cost The estimated average amount will be spent weekly during a month.
 */

/**
 * @typedef {Object} AdsBudgetRecommendationEntity
 * @property {string} currency The currency to use for the recommendation.
 * @property {CountryCode} country The country code of the recommendation.
 * @property {number} dailyBudget The recommended daily budget for a country.
 * @property {AdsBudgetMetricsEntity} [metrics] The estimated metrics for the campaign.
 */

/**
 * @typedef {Object} AdsBudgetRecommendation
 * @property {AdsBudgetRecommendationEntity} recommended The recommended budget.
 * @property {AdsBudgetRecommendationEntity} [high] The high budget recommendation.
 * @property {AdsBudgetRecommendationEntity} [low] The low budget recommendation.
 * @property {number} recommendedDailyBudget The recommended daily budget.
 * @property {number} dailyBudgetBaseline The daily budget baseline.
 * @property {Object} eventProps The relevant event properties.
 */

/**
 * @typedef {Object} AdsBudgetMetrics
 * @property {string} currency The currency to use for the metrics.
 * @property {CountryCode} country The country code of the metrics.
 * @property {number} dailyBudget The daily budget it queried metrics for.
 * @property {AdsBudgetMetricsEntity} [metrics] The estimated metrics for the budget.
 */

/**
 * @typedef {Object} AdsIncentiveCredits
 * @property {string} adsCurrency The currency of the current connected Google Ads account.
 * @property {string} currency The currency of the credits.
 * @property {string} country The country code of the credits.
 * @property {number} spending The minimum spending required to be eligible for the credits.
 * @property {number} credit The credits will be given back.
 */

/**
 * @typedef {Object} GoogleBusinessProfileLocation
 * @property {string} id The location's ID, e.g. `1111`.
 * @property {string} accountId The ID of the Business Profile account the location was listed under.
 * @property {string} title The business name shown on the listing.
 * @property {string} address The location's address on one line, or an empty string when it has none.
 * @property {string} placeId The location's Google Maps place ID, or an empty string when it has none.
 * @property {string} mapsUri The listing's Google Maps URL, or an empty string when it has none.
 */

/**
 * The Google Business Profile connection. Once a location is connected, its fields sit alongside
 * `status`.
 *
 * @typedef {Object} GoogleBusinessProfileConnection
 * @property {'connected'|'disconnected'} status Connection status, matching `GOOGLE_BUSINESS_PROFILE_ACCOUNT_STATUS`.
 * @property {string} [id] The connected location's ID.
 * @property {string} [accountId] The ID of the Business Profile account the location was connected through.
 * @property {string} [title] The connected location's business name.
 * @property {string} [address] The connected location's address on one line.
 * @property {string} [placeId] The connected location's Google Maps place ID.
 * @property {string} [mapsUri] The connected location's Google Maps URL.
 */

/**
 * The plugin's own Google Ads tag, as reported by the Google Ads connection (`conversion_tag`).
 *
 * @typedef {Object} GoogleAdsConversionTag
 * @property {string|null} id The tag ID (`AW-XXXXXXXXX` format), or `null` when there's none.
 * @property {boolean} enabled Whether the plugin adds the tag. `false` while the connected Google Tag
 *   Manager container has its own Google Ads tag.
 */

/**
 * @typedef {Object} GoogleTagManagerAccount
 * @property {string} id Account ID.
 * @property {string} name Account name.
 */

/**
 * @typedef {Object} GoogleTagManagerContainer
 * @property {string} id Internal container ID, used to select/identify the container.
 * @property {string} publicId Merchant-facing container ID (`GTM-XXXXXXX` format) — this is what
 *   the UI displays, not `id`.
 * @property {string} name Container name.
 */

/**
 * @typedef {Object} GoogleTagManagerConnection
 * @property {'connected'|'disconnected'|'incomplete'} status Connection status — matches
 *   `GOOGLE_TAG_MANAGER_ACCOUNT_STATUS` exactly.
 * @property {boolean|null} canCreateContainer Whether a container can be created: the granted scopes
 *   allow it, and Tag Manager hasn't refused it for the selected account. `null` unless the status is `incomplete`.
 * @property {boolean|null} createContainerDenied Whether Tag Manager refused to create a container in the
 *   selected account, while the granted scopes allow it. `null` unless the status is `incomplete`.
 * @property {string|null} pendingContainerId The ID of a container that was created but couldn't be
 *   connected yet. `null` unless the status is `incomplete` and such a container exists.
 * @property {string|null} id The selected account's ID, once one has been chosen.
 * @property {string|null} name The selected account's name, once one has been chosen.
 * @property {string|null} containerId The selected container's ID, once one has been chosen.
 * @property {string|null} containerName The selected container's name, once one has been chosen.
 * @property {string|null} containerPublicId The selected container's merchant-facing ID
 *   (`GTM-XXXXXXX` format), once one has been chosen.
 * @property {boolean|null} adsConversionConflict Whether the container's published version contains an
 *   active Google Ads conversion tag, as of the last completed check, once a container has been chosen.
 * @property {boolean} injectionFailed Whether the connected container has no public ID, so its snippet can't be injected.
 */

/**
 * A candidate Search Console property, as returned by `GET search-console/properties`.
 *
 * @typedef {Object} GoogleSearchConsoleProperty
 * @property {string} siteUrl Raw Sites API property identifier (a full URL-prefix, or an `sc-domain:` domain property).
 * @property {string} permissionLevel Raw Sites API permission enum (e.g. `siteOwner`, `siteFullUser`,
 *   `siteUnverifiedUser`). Never `siteRestrictedUser` — those properties are excluded entirely upstream.
 * @property {boolean} covers_store_url Whether this property covers the store's specific URL, not just its domain.
 * @property {boolean} exact_match Whether this property's URL is identical to the store's own URL. Only ever
 *   true for a URL-prefix property — a domain property is never an exact match for a specific store URL.
 * @property {boolean} usable Whether this property can be selected. There is no `reason` field — derive
 *   explanatory copy for `usable: false`, or for `usable: true` but not an exact match, client-side.
 */

/**
 * @typedef {Object} GoogleSearchConsoleAccount
 * @property {'connected'|'disconnected'|'incomplete'|'action-needed'|'reconnect'|'connection-failed'|'transient-error'} status
 *   Connection status — a single flat enum, matching the backend's `Connection::STATE_*` values exactly.
 * @property {string} [site_url] The connected property's raw Sites API identifier, only present when
 *   `status` is `'connected'`.
 * @property {string} [data_last_updated] Most recent day Search Console has Search Analytics data
 *   for the connected property. A date only (`YYYY-MM-DD`, UTC), not a timestamp. Only present when
 *   `site_url` is, and once that property has data.
 * @property {boolean} [just_resolved] Whether this exact call is the one where a property was just
 *   auto-resolved and verified with no merchant action needed — e.g. a single domain-aligned
 *   property already existed, or none did and one was silently created. Derived by comparing
 *   whether a property was stored at the *start* of this call vs. the end of it, so it is present
 *   only on that one transitioning call and absent on every call after, once `property` is
 *   already stored. Not present when the merchant had to explicitly choose or create a property
 *   themselves via `POST search-console/properties` — only on backend-driven auto-resolution.
 * @property {boolean} [needs_verification] Whether action is needed only because the connected
 *   account isn't a verified owner of the selected property yet, which still exists. Only present,
 *   as `true`, when `status` is `'action-needed'`.
 */

/**
 * One row of the Search Console top search queries report.
 *
 * @typedef {Object} GoogleSearchConsoleQuery
 * @property {string} query The search query.
 * @property {number} clicks Clicks.
 * @property {number} impressions Impressions.
 * @property {number} ctr Click-through rate, as a fraction between 0 and 1.
 * @property {number} position Average position.
 */

/**
 * The Search Console top search queries report, as returned by `GET search-console/reports/queries`.
 *
 * @typedef {Object} GoogleSearchConsoleQueriesReport
 * @property {Array<GoogleSearchConsoleQuery>} queries Top search queries, ranked by clicks.
 * @property {number} limit Maximum number of queries the report returns.
 */

/**
 * Clicks, impressions, CTR and average position of Search Console data.
 *
 * @typedef {Object} GoogleSearchConsolePerformance
 * @property {number} clicks Clicks.
 * @property {number} impressions Impressions.
 * @property {?number} ctr Click-through rate, as a fraction between 0 and 1. `null` with no impressions.
 * @property {?number} position Average position. `null` with no impressions.
 */

/**
 * One day of the Search Console organic overview report.
 *
 * @typedef {Object} GoogleSearchConsoleOverviewInterval
 * @property {string} interval The day, in `YYYY-MM-DD` format.
 * @property {GoogleSearchConsolePerformance} subtotals Performance of the day.
 */

/**
 * The Search Console organic overview report of a date range, as returned by
 * `GET search-console/reports/overview`.
 *
 * @typedef {Object} GoogleSearchConsoleOverviewReport
 * @property {GoogleSearchConsolePerformance} totals Totals of the date range.
 * @property {Array<GoogleSearchConsoleOverviewInterval>} intervals
 *   The date range broken down by day, oldest first. Days without data are left out.
 */

/**
 * One row of the Search Console top product pages report.
 *
 * @typedef {Object} GoogleSearchConsoleProductPage
 * @property {number} product_id Product ID.
 * @property {string} name Product name.
 * @property {number} clicks Clicks.
 * @property {number} impressions Impressions.
 * @property {number} ctr Click-through rate, as a fraction between 0 and 1.
 * @property {number} position Average position.
 */

/**
 * The Search Console top product pages report, as returned by `GET search-console/top-product-pages`.
 *
 * @typedef {Object} GoogleSearchConsoleTopProductPagesReport
 * @property {Array<GoogleSearchConsoleProductPage>} products Top products, ranked by clicks on their pages.
 * @property {number} limit Maximum number of products the report returns.
 */

/**
 * One row of the Search Console top store pages report.
 *
 * @typedef {Object} GoogleSearchConsoleStorePage
 * @property {?number} post_id Post ID, or `null` for a page that isn't a post, such as an archive.
 * @property {string} name Page name: the post title, or the URL path and query string for a page that isn't a post.
 * @property {string} url Page URL.
 * @property {number} clicks Clicks.
 * @property {number} impressions Impressions.
 * @property {number} ctr Click-through rate, as a fraction between 0 and 1.
 * @property {number} position Average position.
 */

/**
 * The Search Console top store pages report, as returned by `GET search-console/top-store-pages`.
 *
 * @typedef {Object} GoogleSearchConsoleTopStorePagesReport
 * @property {Array<GoogleSearchConsoleStorePage>} pages Top pages that aren't products, ranked by clicks.
 * @property {number} limit Maximum number of pages the report returns.
 */

// This export is required for JSDoc in other files to import the type definitions from this file.
export default {};
