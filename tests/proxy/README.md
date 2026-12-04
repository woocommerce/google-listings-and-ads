# Using a proxy for mocked data

Since data returned from the Google API can rely on actual live campaigns, the purpose of this proxy is to mock some of that data.

Prerequisites:
`npm install`

## Run proxy

```
npm run test-proxy
```

Or, if you want to use a local connect server:

```
WOOCOMMERCE_CONNECT_SERVER=http://localhost:5500 npm run test-proxy
```

### Define host for the proxy
The proxy listens on `localhost` by default, which recent Node versions resolve to the IPv6 address `::1`. Requests to `http://127.0.0.1:5555` are then refused, so set `PROXY_HOST=127.0.0.1` if your site or tunnel connects over IPv4.

To run the proxy using a custom host you can start it as follows:

```
PROXY_HOST='127.0.0.1' npm run test-proxy
```

### Define port for the proxy
To run the proxy using a custom port you can start it as follows:

```
PROXY_PORT=50505 npm run test-proxy
```

### Run the proxy in a specific mode
The mode will determine what kind of responses will be returned, this is used to mock specific responses which can't be reproduced through regular requests.

Modes:

- `access_error` will return a 403 error when getting market insights data (i.e. price benchmarks)
- `delete_error` will return an internal error when deleting products
- `update_error` will return an internal error when updating products

```
PROXY_MODE=<access_error|delete_error|update_error> npm run test-proxy
```

### Log responses when running the proxy
This option will allow us to view the responses which are returned from the API, this is useful for generating mocked responses to return.

```
PROXY_LOG_RESPONSES=true npm run test-proxy
```

## Connect test site to proxy

On your test site you will need to run a PHP snippet to use the proxy to handle any requests:

```php
define( 'WOOCOMMERCE_GLA_CONNECT_SERVER_URL', 'http://localhost:5555' );
```

Or, if your test site is running within a docker container, the PHP snippet would be the following instead:

```php
define( 'WOOCOMMERCE_GLA_CONNECT_SERVER_URL', 'http://host.docker.internal:5555' );
```

### Non Mac users

`host.docker.internal` works only on Mac environments. On others, you would have to use `172.17.0.1` instead of `localhost` in the PHP snippet and in `tests/proxy/config.js`.

## Available mocks

At the moment only the report data is mocked, the rest of the requests are sent on to the connect server, including the Google Tag Manager ones. The mocks folder contains example responses for the reports.

### Merchant Center

Requests to the Merchant API `reports:search` endpoint that query `product_performance_view` return `mocks/mc/reports/mapi/programs.json` (and `programs-pagetwo.json` for the `pagetwo` page token), or `products.json` when the query selects `offer_id`. Other views are sent on to the connect server. The dates in these fixtures are fixed, so they won't line up with the date range picked on the Reports page.

### Search Console

Requests to `searchAnalytics/query` are routed by the request body's `dimensions` array:

| `dimensions` | Fixture |
| --- | --- |
| *(empty)* | `mocks/search-console/reports/aggregate.json` |
| `['date']` | `mocks/search-console/reports/date.json` |
| `['query']` | `mocks/search-console/reports/query.json` |
| `['page']` | `mocks/search-console/reports/page.json` |
| anything else | `501` response naming the unmocked dimensions |

`page.json`'s rows use `https://example.com/...` as a placeholder host. The proxy serves them on the queried property's own site instead (`https://example.com/hoodie/` becomes `https://your-store.example/hoodie/`), so they match the test store without any editing.

`page.json` holds 129 product pages and 28 other pages, so each table has enough rows to page through (10 per page). Nine of the product pages use the slugs of WooCommerce's sample products (`hoodie`, `v-neck-t-shirt`, `hoodie-with-logo`, `t-shirt`, `beanie`, `belt`, `cap`, `sunglasses` and `polo`), so importing `wp-content/plugins/woocommerce/sample-data/sample_products.csv` under Products › Import creates matching products. `/sample-page/` is WordPress's default Sample Page. The other 120 product pages are for `Test product 001` to `Test product 120`: import a CSV of simple products with the SKUs `gla-test-product-001` to `gla-test-product-120` and those names under Products › Import to create them, so the Top product pages table has more products than its 100-product limit. Two of the other rows are copies of a page already listed, so the Top store pages table can show them combined: `/shop/?orderby=price` joins `/shop/` in the Shop page row, and `/?utm_source=newsletter` joins `/`. With local content that matches, `/shop/` shows the Shop page's title, and `/` shows the front page's title, or "Home page" when no static front page is set. Restart the proxy after editing a fixture, since it keeps loaded fixtures in memory.

`date.json`'s dates are fixed, and the report's "Last updated" line is the newest date in a daily report for the last 30 days. Once those dates are older than 30 days the line is left out; move them forward to see it again.
