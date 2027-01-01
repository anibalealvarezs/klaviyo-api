<?php

declare(strict_types=1);

namespace Anibalealvarezs\KlaviyoApi;

use Anibalealvarezs\ApiSkeleton\Clients\ApiKeyClient;
use Anibalealvarezs\ApiSkeleton\Enums\DelayUnit;
use Anibalealvarezs\KlaviyoApi\Enums\AggregatedMeasurement;
use Anibalealvarezs\KlaviyoApi\Enums\Interval;
use Anibalealvarezs\KlaviyoApi\Support\KlaviyoErrorClassifier;
use Anibalealvarezs\KlaviyoApi\Support\KlaviyoFilter;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use RuntimeException;

class KlaviyoApi extends ApiKeyClient
{
    /**
     * Latest verified GA Klaviyo API revision.
     */
    public const REVISION = '2026-10-15';

    public function __construct(
        string $apiKey,
        ?GuzzleClient $guzzleClient = null,
        ?LoggerInterface $logger = null,
        string $revision = self::REVISION,
    ) {
        parent::__construct(
            baseUrl: 'https://a.klaviyo.com/api/',
            apiKey: $apiKey,
            authSettings: [
                'location' => 'header',
                'name' => 'Authorization',
                'headerPrefix' => 'Klaviyo-API-Key ',
            ],
            // Default headers persist across api-client-skeleton retry paths.
            defaultHeaders: [
                'revision' => $revision,
                'Accept' => 'application/vnd.api+json',
                'Content-Type' => 'application/vnd.api+json',
            ],
            delayHeader: 'Retry-After',
            delayUnit: DelayUnit::second,
            guzzleClient: $guzzleClient,
            logger: $logger,
        );

        $this->setResponseErrorDetector('errors');
        $this->setErrorMessageParser(
            static fn (array $data): string => (string) ($data['errors'][0]['detail']
                ?? $data['errors'][0]['title']
                ?? json_encode($data))
        );
        $this->setRateLimitDetector([KlaviyoErrorClassifier::class, 'isRetryable']);
    }

    /**
     * @throws GuzzleException
     */
    public function getAccounts(): array
    {
        return $this->requestJson('GET', 'accounts');
    }

    /**
     * @param array<int, string> $filter
     * @throws GuzzleException
     */
    public function getMetrics(?string $cursor = null, array $filter = []): array
    {
        $query = [];
        if ($filter !== []) {
            $query['filter'] = KlaviyoFilter::and(...$filter);
        }
        if ($cursor !== null && $cursor !== '') {
            $query['page[cursor]'] = $cursor;
        }

        return $this->requestJson('GET', 'metrics', $query);
    }

    /**
     * @param array<int, string> $filter
     * @throws GuzzleException
     */
    public function getAllMetricsAndProcess(
        callable $callback,
        array $filter = [],
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
    ): void {
        $query = [];
        if ($filter !== []) {
            $query['filter'] = KlaviyoFilter::and(...$filter);
        }

        $this->paginate('metrics', $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * Resolves Klaviyo metric IDs by metric name. When multiple metrics share a name,
     * prefers the integration whose name/key matches $preferredIntegration (case-insensitive).
     *
     * @param array<int, string> $names
     * @return array<string, string> Map of metric name => first/preferred metric ID
     * @throws GuzzleException
     */
    public function resolveMetricIds(array $names, ?string $preferredIntegration = null): array
    {
        $grouped = $this->resolveAllMetricIds($names, $preferredIntegration);
        $resolved = [];
        foreach ($grouped as $name => $ids) {
            if ($ids !== []) {
                $resolved[$name] = $ids[0];
            }
        }

        return $resolved;
    }

    /**
     * Resolves all matching Klaviyo metric IDs per metric name.
     * - When $preferredIntegration is specified and matches at least one metric for a name,
     *   returns only the IDs matching that integration.
     * - When $preferredIntegration is null/empty (or matches none), returns all IDs for that name
     *   so callers can aggregate across multiple integrations (e.g. WooCommerce + Shopify + API).
     *
     * @param array<int, string> $names
     * @return array<string, array<int, string>> Map of metric name => list of metric IDs
     * @throws GuzzleException
     */
    public function resolveAllMetricIds(array $names, ?string $preferredIntegration = null): array
    {
        $wanted = array_values(array_unique(array_filter($names, static fn ($n): bool => is_string($n) && $n !== '')));
        if ($wanted === []) {
            return [];
        }

        $wantedLookup = array_fill_keys($wanted, true);
        $normalizedPreferred = $preferredIntegration !== null ? strtolower(trim($preferredIntegration)) : '';
        $preferred = ($normalizedPreferred !== '' && $normalizedPreferred !== 'all')
            ? $normalizedPreferred
            : null;

        $allByName = [];
        $preferredByName = [];

        $this->getAllMetricsAndProcess(
            callback: static function (array $items) use ($wantedLookup, $preferred, &$allByName, &$preferredByName): void {
                foreach ($items as $metric) {
                    $id = (string) ($metric['id'] ?? '');
                    $attributes = is_array($metric['attributes'] ?? null) ? $metric['attributes'] : [];
                    $name = (string) ($attributes['name'] ?? '');

                    if ($id === '' || $name === '' || !isset($wantedLookup[$name])) {
                        continue;
                    }

                    $allByName[$name][$id] = $id;

                    if ($preferred !== null) {
                        $integration = is_array($attributes['integration'] ?? null) ? $attributes['integration'] : [];
                        $integrationName = strtolower(trim((string) ($integration['name'] ?? '')));
                        $integrationKey = strtolower(trim((string) ($integration['key'] ?? '')));

                        if ($integrationName === $preferred || $integrationKey === $preferred) {
                            $preferredByName[$name][$id] = $id;
                        }
                    }
                }
            }
        );

        $resolved = [];
        foreach ($allByName as $name => $idsMap) {
            if (!empty($preferredByName[$name])) {
                $resolved[$name] = array_values($preferredByName[$name]);
            } else {
                $resolved[$name] = array_values($idsMap);
            }
        }

        return $resolved;
    }

    /**
     * @param array<int, AggregatedMeasurement|string> $measurements
     * @param array<int, string> $filter
     * @param array<int, string> $by
     * @throws GuzzleException
     */
    public function getMetricAggregates(
        string $metricId,
        array $measurements,
        Interval $interval,
        array $filter,
        array $by = [],
        ?string $timezone = null,
        ?string $pageCursor = null,
        int $pageSize = 500,
    ): array {
        $attributes = [
            'metric_id' => $metricId,
            'measurements' => array_map(
                static fn (AggregatedMeasurement|string $m): string => $m instanceof AggregatedMeasurement ? $m->value : $m,
                array_values($measurements)
            ),
            'interval' => $interval->value,
            'filter' => array_values($filter),
            'page_size' => $pageSize,
        ];

        if ($by !== []) {
            $attributes['by'] = array_values($by);
        }
        if ($timezone !== null && $timezone !== '') {
            $attributes['timezone'] = $timezone;
        }
        if ($pageCursor !== null && $pageCursor !== '') {
            $attributes['page_cursor'] = $pageCursor;
        }

        return $this->requestJson('POST', 'metric-aggregates', [], [
            'data' => [
                'type' => 'metric-aggregate',
                'attributes' => $attributes,
            ],
        ]);
    }

    /**
     * Streams POST /api/metric-aggregates pages by re-POSTing with attributes.page_cursor
     * extracted from links.next (GET on links.next returns 405).
     *
     * @param array<int, AggregatedMeasurement|string> $measurements
     * @param array<int, string> $filter
     * @param array<int, string> $by
     * @throws GuzzleException
     */
    public function getAllMetricAggregatesAndProcess(
        string $metricId,
        array $measurements,
        Interval $interval,
        array $filter,
        callable $callback,
        array $by = [],
        ?string $timezone = null,
        ?callable $shouldContinue = null,
        int $pageSize = 500,
        ?int $loopLimit = null,
    ): void {
        $cursor = null;
        $seenCursors = [];
        $iterations = 0;

        do {
            if ($shouldContinue !== null && !$shouldContinue()) {
                throw new RuntimeException('Klaviyo pagination cancelled');
            }

            $response = $this->getMetricAggregates(
                metricId: $metricId,
                measurements: $measurements,
                interval: $interval,
                filter: $filter,
                by: $by,
                timezone: $timezone,
                pageCursor: $cursor,
                pageSize: $pageSize,
            );

            $callback($response);
            $iterations++;

            if ($loopLimit !== null && $iterations >= $loopLimit) {
                break;
            }

            $nextCursor = $this->extractCursorFromNextLink($response['links']['next'] ?? null);
            if ($nextCursor === null) {
                break;
            }

            if (isset($seenCursors[$nextCursor])) {
                throw new RuntimeException("Klaviyo metric-aggregates pagination loop detected for cursor: {$nextCursor}");
            }

            $seenCursors[$nextCursor] = true;
            $cursor = $nextCursor;
        } while (true);
    }

    /**
     * @param array<int, string> $extraFilters
     * @param array<int, string> $include
     * @throws GuzzleException
     */
    public function getCampaigns(
        ?string $channel = null,
        array $extraFilters = [],
        array $include = ['campaign-messages'],
        ?string $cursor = null,
    ): array {
        $query = $this->buildCampaignsQuery($channel, $extraFilters, $include);
        if ($cursor !== null && $cursor !== '') {
            $query['page[cursor]'] = $cursor;
        }

        return $this->requestJson('GET', 'campaigns', $query);
    }

    /**
     * @param array<int, string> $extraFilters
     * @param array<int, string> $include
     * @throws GuzzleException
     */
    public function getAllCampaignsAndProcess(
        ?string $channel,
        callable $callback,
        array $extraFilters = [],
        array $include = ['campaign-messages'],
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
    ): void {
        $query = $this->buildCampaignsQuery($channel, $extraFilters, $include);
        $this->paginate('campaigns', $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @throws GuzzleException
     */
    public function getAllCampaignMessagesAndProcess(
        string $campaignId,
        callable $callback,
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
    ): void {
        $endpoint = sprintf('campaigns/%s/campaign-messages', rawurlencode($campaignId));
        $this->paginate($endpoint, [], $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @param array<int, string> $filter
     * @throws GuzzleException
     */
    public function getAllFlowsAndProcess(
        callable $callback,
        array $filter = [],
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
        int $pageSize = 50,
    ): void {
        $query = ['page[size]' => min(50, max(1, $pageSize))];
        if ($filter !== []) {
            $query['filter'] = KlaviyoFilter::and(...$filter);
        }

        $this->paginate('flows', $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @throws GuzzleException
     */
    public function getAllFlowActionsAndProcess(
        string $flowId,
        callable $callback,
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
        int $pageSize = 50,
    ): void {
        $endpoint = sprintf('flows/%s/flow-actions', rawurlencode($flowId));
        $query = ['page[size]' => min(50, max(1, $pageSize))];

        $this->paginate($endpoint, $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @throws GuzzleException
     */
    public function getAllFlowMessagesAndProcess(
        string $flowActionId,
        callable $callback,
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
        int $pageSize = 50,
    ): void {
        $endpoint = sprintf('flow-actions/%s/flow-messages', rawurlencode($flowActionId));
        $query = ['page[size]' => min(50, max(1, $pageSize))];

        $this->paginate($endpoint, $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @throws GuzzleException
     */
    public function getAllListsAndProcess(
        callable $callback,
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
    ): void {
        $this->paginate('lists', [], $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @throws GuzzleException
     */
    public function getAllSegmentsAndProcess(
        callable $callback,
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
    ): void {
        $this->paginate('segments', [], $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @param array<int, string> $additionalFields
     * @param array<int, string> $filter
     * @throws GuzzleException
     */
    public function getAllProfilesAndProcess(
        callable $callback,
        array $additionalFields = ['predictive_analytics', 'subscriptions'],
        array $filter = [],
        ?callable $shouldContinue = null,
        int $pageSize = 100,
        ?int $loopLimit = null,
    ): void {
        $query = ['page[size]' => min(100, max(1, $pageSize))];
        if ($additionalFields !== []) {
            $query['additional-fields[profile]'] = implode(',', $additionalFields);
        }
        if ($filter !== []) {
            $query['filter'] = KlaviyoFilter::and(...$filter);
        }

        $this->paginate('profiles', $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @param array<int, string> $filter
     * @param array<int, string> $include
     * @throws GuzzleException
     */
    public function getAllEventsAndProcess(
        callable $callback,
        array $filter = [],
        array $include = ['profile'],
        ?callable $shouldContinue = null,
        int $pageSize = 200,
        ?int $loopLimit = null,
    ): void {
        $query = ['page[size]' => min(200, max(1, $pageSize))];
        if ($filter !== []) {
            $query['filter'] = KlaviyoFilter::and(...$filter);
        }
        if ($include !== []) {
            $query['include'] = implode(',', $include);
        }

        $this->paginate('events', $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @param array<int, string> $filter
     * @param array<int, string> $include
     * @throws GuzzleException
     */
    public function getAllCatalogItemsAndProcess(
        callable $callback,
        array $filter = [],
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
        array $include = [],
    ): void {
        $query = [];
        if ($filter !== []) {
            $query['filter'] = KlaviyoFilter::and(...$filter);
        }
        if ($include !== []) {
            $query['include'] = implode(',', $include);
        }

        $this->paginate('catalog-items', $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @param array<int, string> $filter
     * @param array<int, string> $include
     * @throws GuzzleException
     */
    public function getAllCatalogVariantsAndProcess(
        callable $callback,
        array $filter = [],
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
        array $include = [],
    ): void {
        $query = [];
        if ($filter !== []) {
            $query['filter'] = KlaviyoFilter::and(...$filter);
        }
        if ($include !== []) {
            $query['include'] = implode(',', $include);
        }

        $this->paginate('catalog-variants', $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @param array<int, string> $filter
     * @throws GuzzleException
     */
    public function getAllCatalogCategoriesAndProcess(
        callable $callback,
        array $filter = [],
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
    ): void {
        $query = [];
        if ($filter !== []) {
            $query['filter'] = KlaviyoFilter::and(...$filter);
        }

        $this->paginate('catalog-categories', $query, $callback, $shouldContinue, $loopLimit);
    }

    /**
     * @param array<int, string> $statistics
     * @param array<string, string> $timeframe
     * @throws GuzzleException
     */
    public function getCampaignValuesReport(
        array $statistics,
        array $timeframe,
        string $conversionMetricId,
        ?string $filter = null,
        ?string $cursor = null,
    ): array {
        return $this->requestReport(
            endpoint: 'campaign-values-reports',
            type: 'campaign-values-report',
            statistics: $statistics,
            timeframe: $timeframe,
            conversionMetricId: $conversionMetricId,
            filter: $filter,
            cursor: $cursor,
        );
    }

    /**
     * @param array<int, string> $statistics
     * @param array<string, string> $timeframe
     * @throws GuzzleException
     */
    public function getFlowValuesReport(
        array $statistics,
        array $timeframe,
        string $conversionMetricId,
        ?string $filter = null,
        ?string $cursor = null,
    ): array {
        return $this->requestReport(
            endpoint: 'flow-values-reports',
            type: 'flow-values-report',
            statistics: $statistics,
            timeframe: $timeframe,
            conversionMetricId: $conversionMetricId,
            filter: $filter,
            cursor: $cursor,
        );
    }

    /**
     * @param array<int, string> $statistics
     * @param array<string, string> $timeframe
     * @throws GuzzleException
     */
    public function getFlowSeriesReport(
        array $statistics,
        array $timeframe,
        string $interval,
        string $conversionMetricId,
        ?string $filter = null,
        ?string $cursor = null,
    ): array {
        return $this->requestReport(
            endpoint: 'flow-series-reports',
            type: 'flow-series-report',
            statistics: $statistics,
            timeframe: $timeframe,
            conversionMetricId: $conversionMetricId,
            filter: $filter,
            interval: $interval,
            cursor: $cursor,
        );
    }

    /**
     * @param array<int, string> $statistics
     * @param array<string, string> $timeframe
     * @throws GuzzleException
     */
    private function requestReport(
        string $endpoint,
        string $type,
        array $statistics,
        array $timeframe,
        string $conversionMetricId,
        ?string $filter = null,
        ?string $interval = null,
        ?string $cursor = null,
    ): array {
        $attributes = [
            'statistics' => array_values($statistics),
            'timeframe' => $timeframe,
            'conversion_metric_id' => $conversionMetricId,
        ];

        if ($interval !== null && $interval !== '') {
            $attributes['interval'] = $interval;
        }
        if ($filter !== null && $filter !== '') {
            $attributes['filter'] = $filter;
        }

        $query = [];
        if ($cursor !== null && $cursor !== '') {
            $query['page_cursor'] = $cursor;
        }

        return $this->requestJson('POST', $endpoint, $query, [
            'data' => [
                'type' => $type,
                'attributes' => $attributes,
            ],
        ]);
    }

    /**
     * @param array<int, string> $extraFilters
     * @param array<int, string> $include
     * @return array<string, string>
     */
    private function buildCampaignsQuery(?string $channel, array $extraFilters, array $include): array
    {
        $filters = $extraFilters;
        if ($channel !== null && $channel !== '') {
            array_unshift($filters, KlaviyoFilter::equals('messages.channel', $channel));
        }

        $query = [];
        if ($filters !== []) {
            $query['filter'] = KlaviyoFilter::and(...$filters);
        }

        if ($include !== []) {
            $query['include'] = implode(',', $include);
        }

        return $query;
    }

    /**
     * @param array<string, mixed> $query
     * @throws GuzzleException
     */
    private function paginate(
        string $endpoint,
        array $query,
        callable $callback,
        ?callable $shouldContinue = null,
        ?int $loopLimit = null,
    ): void {
        $cursor = null;
        $seenCursors = [];
        $iterations = 0;

        do {
            if ($shouldContinue !== null && !$shouldContinue()) {
                throw new RuntimeException('Klaviyo pagination cancelled');
            }

            $pageQuery = $query;
            if ($cursor !== null) {
                $pageQuery['page[cursor]'] = $cursor;
            }

            $response = $this->requestJson('GET', $endpoint, $pageQuery);
            $callback($response['data'] ?? [], $response['included'] ?? []);
            $iterations++;

            if ($loopLimit !== null && $iterations >= $loopLimit) {
                break;
            }

            $nextCursor = $this->extractCursorFromNextLink($response['links']['next'] ?? null);
            if ($nextCursor === null) {
                break;
            }

            if (isset($seenCursors[$nextCursor])) {
                throw new RuntimeException("Klaviyo pagination loop detected for cursor: {$nextCursor}");
            }

            $seenCursors[$nextCursor] = true;
            $cursor = $nextCursor;
        } while (true);
    }

    private function extractCursorFromNextLink(mixed $nextUrl): ?string
    {
        if (!is_string($nextUrl) || trim($nextUrl) === '') {
            return null;
        }

        $queryString = parse_url($nextUrl, PHP_URL_QUERY);
        if (!is_string($queryString) || $queryString === '') {
            return null;
        }

        parse_str($queryString, $params);
        $cursor = $params['page']['cursor'] ?? $params['page_cursor'] ?? null;

        return is_string($cursor) && $cursor !== '' ? $cursor : null;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     * @throws GuzzleException
     */
    private function requestJson(string $method, string $endpoint, array $query = [], ?array $body = null): array
    {
        $encodedBody = $body !== null ? json_encode($body, JSON_THROW_ON_ERROR) : '';

        $response = $this->performRequest(
            method: $method,
            endpoint: $endpoint,
            query: $query,
            body: $encodedBody,
        );

        $contents = (string) $response->getBody()->getContents();
        if ($contents === '') {
            return [];
        }

        $decoded = json_decode($contents, true);

        return is_array($decoded) ? $decoded : [];
    }
}
