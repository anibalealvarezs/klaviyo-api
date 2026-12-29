# Klaviyo API SDK (`anibalealvarezs/klaviyo-api`)

PHP 8.3+ SDK for the Klaviyo JSON:API v3 platform, built on `anibalealvarezs/api-client-skeleton` for the APIs Hub ecosystem.

## Pinned API Revision

- **Default GA revision:** `KlaviyoApi::REVISION` (`2026-10-15`)
- Sent via constructor `defaultHeaders` (`revision`, `Accept`, `Content-Type`) so headers survive all skeleton retry paths.

## Usage

```php
use Anibalealvarezs\KlaviyoApi\KlaviyoApi;
use Anibalealvarezs\KlaviyoApi\Enums\AggregatedMeasurement;
use Anibalealvarezs\KlaviyoApi\Enums\Interval;
use Anibalealvarezs\KlaviyoApi\Support\KlaviyoFilter;

$api = new KlaviyoApi($privateApiKey);

$accounts = $api->getAccounts();
$metricIds = $api->resolveMetricIds(['Received Email', 'Opened Email', 'Placed Order'], 'shopify');

$api->getAllMetricAggregatesAndProcess(
    metricId: $metricIds['Placed Order'],
    measurements: [AggregatedMeasurement::count, AggregatedMeasurement::sum_value],
    interval: Interval::day,
    filter: [
        KlaviyoFilter::greaterOrEqual('datetime', new DateTimeImmutable('2026-01-01T00:00:00Z')),
        KlaviyoFilter::lessThan('datetime', new DateTimeImmutable('2026-02-01T00:00:00Z')),
    ],
    callback: static function (array $page): void {
        // process $page['data']['attributes']
    },
    by: ['$attributed_message'],
);
```

## Capabilities

- **Account & Metadata:** `getAccounts()`, `getMetrics()`, `getAllMetricsAndProcess()`, `resolveMetricIds()` (with preferred integration matching).
- **Metric Aggregates (Track A):** `getMetricAggregates()`, `getAllMetricAggregatesAndProcess()` (re-POSTs with `attributes.page_cursor` extracted from `links.next`).
- **Reporting API (Track A2):** `getCampaignValuesReport()`, `getFlowValuesReport()`, `getFlowSeriesReport()`.
- **Entities:** Campaigns (`messages.channel` required filter), campaign messages, flows, flow actions, flow messages, lists, segments, profiles, events, catalog items/variants/categories.
- **Safety:** Loop-guarded cursor pagination (`RuntimeException` on repeated cursors), `$shouldContinue` cancellation before each request, `KlaviyoFilter` escaping/formatting builder, and `KlaviyoErrorClassifier` (`fatal_auth`, `not_found`, `fatal_request`, `retryable`, `quota`).

## Testing

```bash
php vendor/bin/phpunit
```

Live integration tests in `tests/Integration/KlaviyoLiveTest.php` are skipped unless `KLAVIYO_LIVE_TESTS=1` and `config/config.yaml` defines `klaviyo_api_key`.
