<?php

declare(strict_types=1);

namespace Tests;

use Anibalealvarezs\KlaviyoApi\Enums\AggregatedMeasurement;
use Anibalealvarezs\KlaviyoApi\Enums\Interval;
use Anibalealvarezs\KlaviyoApi\KlaviyoApi;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class KlaviyoApiTest extends TestCase
{
    /**
     * @param array<int, Response> $responses
     * @param array<int, array<string, mixed>> $history
     */
    private function createClient(array $responses, array &$history = []): KlaviyoApi
    {
        $mock = new MockHandler($responses);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        return new KlaviyoApi(
            apiKey: 'pk_test_key',
            guzzleClient: new GuzzleClient(['handler' => $stack]),
        );
    }

    public function testDefaultHeadersSentOnGetAndPost(): void
    {
        $history = [];
        $api = $this->createClient([
            new Response(200, [], json_encode(['data' => []])),
            new Response(200, [], json_encode(['data' => ['attributes' => ['dates' => [], 'data' => []]]])),
        ], $history);

        $api->getAccounts();
        $api->getMetricAggregates(
            metricId: 'M1',
            measurements: [AggregatedMeasurement::count],
            interval: Interval::day,
            filter: ['greater-or-equal(datetime,2026-01-01T00:00:00Z)'],
        );

        $this->assertCount(2, $history);

        foreach ($history as $tx) {
            $req = $tx['request'];
            $this->assertSame('Klaviyo-API-Key pk_test_key', $req->getHeaderLine('Authorization'));
            $this->assertSame(KlaviyoApi::REVISION, $req->getHeaderLine('revision'));
            $this->assertSame('application/vnd.api+json', $req->getHeaderLine('Accept'));
            $this->assertSame('application/vnd.api+json', $req->getHeaderLine('Content-Type'));
            $this->assertStringNotContainsString('api_key=', (string) $req->getUri());
        }

        $this->assertSame('GET', $history[0]['request']->getMethod());
        $this->assertSame('POST', $history[1]['request']->getMethod());
    }

    public function testGetAccountsReturnsDecodedPayload(): void
    {
        $history = [];
        $api = $this->createClient([
            new Response(200, [], json_encode([
                'data' => [
                    [
                        'type' => 'account',
                        'id' => 'ACC123',
                        'attributes' => [
                            'contact_information' => ['organization_name' => 'Acme'],
                            'preferred_currency' => 'USD',
                            'timezone' => 'UTC',
                        ],
                    ],
                ],
            ])),
        ], $history);

        $result = $api->getAccounts();

        $this->assertSame('ACC123', $result['data'][0]['id']);
        $this->assertSame('/api/accounts', $history[0]['request']->getUri()->getPath());
    }

    public function testPaginationFollowsLinksNextAcrossTwoPagesAndStops(): void
    {
        $history = [];
        $api = $this->createClient([
            new Response(200, [], json_encode([
                'data' => [['id' => 'L1']],
                'links' => ['next' => 'https://a.klaviyo.com/api/lists?page%5Bcursor%5D=cursor_2'],
            ])),
            new Response(200, [], json_encode([
                'data' => [['id' => 'L2']],
                'links' => ['next' => null],
            ])),
        ], $history);

        $collected = [];
        $api->getAllListsAndProcess(static function (array $items) use (&$collected): void {
            $collected = array_merge($collected, $items);
        });

        $this->assertSame([['id' => 'L1'], ['id' => 'L2']], $collected);
        $this->assertCount(2, $history);
        $this->assertStringContainsString('page%5Bcursor%5D=cursor_2', (string) $history[1]['request']->getUri());
    }

    public function testRepeatedCursorThrowsRuntimeException(): void
    {
        $api = $this->createClient([
            new Response(200, [], json_encode([
                'data' => [['id' => 'L1']],
                'links' => ['next' => 'https://a.klaviyo.com/api/lists?page%5Bcursor%5D=dup'],
            ])),
            new Response(200, [], json_encode([
                'data' => [['id' => 'L2']],
                'links' => ['next' => 'https://a.klaviyo.com/api/lists?page%5Bcursor%5D=dup'],
            ])),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('loop detected');

        $api->getAllListsAndProcess(static fn (array $items): null => null);
    }

    public function testCancellationBeforeFirstFetchMakesZeroRequests(): void
    {
        $history = [];
        $api = $this->createClient([], $history);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('cancelled');

        try {
            $api->getAllProfilesAndProcess(
                callback: static fn (array $items): null => null,
                shouldContinue: static fn (): bool => false,
            );
        } finally {
            $this->assertCount(0, $history);
        }
    }

    public function testMetricAggregatesBodyAndSecondPageCursor(): void
    {
        $history = [];
        $api = $this->createClient([
            new Response(200, [], json_encode([
                'data' => ['type' => 'metric-aggregate', 'attributes' => ['dates' => ['2026-01-01'], 'data' => []]],
                'links' => ['next' => 'https://a.klaviyo.com/api/metric-aggregates?page_cursor=cur_2'],
            ])),
            new Response(200, [], json_encode([
                'data' => ['type' => 'metric-aggregate', 'attributes' => ['dates' => ['2026-01-02'], 'data' => []]],
                'links' => ['next' => null],
            ])),
        ], $history);

        $pages = 0;
        $api->getAllMetricAggregatesAndProcess(
            metricId: 'METRIC_ID',
            measurements: [AggregatedMeasurement::count, AggregatedMeasurement::sum_value],
            interval: Interval::day,
            filter: [
                'greater-or-equal(datetime,2026-01-01T00:00:00Z)',
                'less-than(datetime,2026-01-03T00:00:00Z)',
            ],
            callback: static function () use (&$pages): void {
                $pages++;
            },
            by: ['$attributed_message'],
            timezone: 'America/New_York',
        );

        $this->assertSame(2, $pages);
        $this->assertCount(2, $history);

        $body1 = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('metric-aggregate', $body1['data']['type']);
        $this->assertSame('METRIC_ID', $body1['data']['attributes']['metric_id']);
        $this->assertSame(['count', 'sum_value'], $body1['data']['attributes']['measurements']);
        $this->assertSame('day', $body1['data']['attributes']['interval']);
        $this->assertSame(['$attributed_message'], $body1['data']['attributes']['by']);
        $this->assertSame([
            'greater-or-equal(datetime,2026-01-01T00:00:00Z)',
            'less-than(datetime,2026-01-03T00:00:00Z)',
        ], $body1['data']['attributes']['filter']);
        $this->assertSame('America/New_York', $body1['data']['attributes']['timezone']);
        $this->assertArrayNotHasKey('page_cursor', $body1['data']['attributes']);

        $body2 = json_decode((string) $history[1]['request']->getBody(), true);
        $this->assertSame('cur_2', $body2['data']['attributes']['page_cursor']);
        $this->assertSame('POST', $history[1]['request']->getMethod());
    }

    public function testResolveMetricIdsPrefersSpecifiedIntegration(): void
    {
        $api = $this->createClient([
            new Response(200, [], json_encode([
                'data' => [
                    [
                        'id' => 'M_API',
                        'attributes' => [
                            'name' => 'Placed Order',
                            'integration' => ['name' => 'API', 'key' => 'api'],
                        ],
                    ],
                    [
                        'id' => 'M_SHOPIFY',
                        'attributes' => [
                            'name' => 'Placed Order',
                            'integration' => ['name' => 'Shopify', 'key' => 'shopify'],
                        ],
                    ],
                    [
                        'id' => 'M_OPEN',
                        'attributes' => [
                            'name' => 'Opened Email',
                            'integration' => ['name' => 'Klaviyo', 'key' => 'klaviyo'],
                        ],
                    ],
                ],
                'links' => ['next' => null],
            ])),
        ]);

        $map = $api->resolveMetricIds(['Placed Order', 'Opened Email', 'Missing'], 'shopify');

        $this->assertSame([
            'Placed Order' => 'M_SHOPIFY',
            'Opened Email' => 'M_OPEN',
        ], $map);
    }

    public function testResolveAllMetricIdsReturnsAllWhenUnsetAndFiltersWhenPreferred(): void
    {
        $payload = json_encode([
            'data' => [
                [
                    'id' => 'M_WOO',
                    'attributes' => [
                        'name' => 'Placed Order',
                        'integration' => ['name' => 'WooCommerce', 'key' => 'woocommerce'],
                    ],
                ],
                [
                    'id' => 'M_API',
                    'attributes' => [
                        'name' => 'Placed Order',
                        'integration' => ['name' => 'API', 'key' => 'api'],
                    ],
                ],
            ],
            'links' => ['next' => null],
        ]);

        $apiAll = $this->createClient([new Response(200, [], $payload)]);
        $this->assertSame(
            ['Placed Order' => ['M_WOO', 'M_API']],
            $apiAll->resolveAllMetricIds(['Placed Order'])
        );

        $apiPreferred = $this->createClient([new Response(200, [], $payload)]);
        $this->assertSame(
            ['Placed Order' => ['M_API']],
            $apiPreferred->resolveAllMetricIds(['Placed Order'], 'api')
        );
    }

    public function testCampaignsIncludesChannelFilter(): void
    {
        $history = [];
        $api = $this->createClient([
            new Response(200, [], json_encode(['data' => [], 'links' => ['next' => null]])),
        ], $history);

        $api->getAllCampaignsAndProcess('email', static fn (array $items): null => null);

        $this->assertCount(1, $history);
        parse_str($history[0]['request']->getUri()->getQuery(), $query);
        $this->assertSame("equals(messages.channel,'email')", $query['filter']);
        $this->assertSame('campaign-messages', $query['include']);
    }

    public function testReportingBodyContainsConversionMetricStatisticsAndTimeframe(): void
    {
        $history = [];
        $api = $this->createClient([
            new Response(200, [], json_encode(['data' => ['attributes' => ['results' => []]]])),
            new Response(200, [], json_encode(['data' => ['attributes' => ['results' => []]]])),
            new Response(200, [], json_encode(['data' => ['attributes' => ['results' => []]]])),
        ], $history);

        $timeframe = ['start' => '2026-11-01T00:00:00Z', 'end' => '2026-12-01T00:00:00Z'];
        $api->getCampaignValuesReport(['opens', 'clicks'], $timeframe, 'CONV_ID', "equals(campaign_id,'C1')");
        $api->getFlowValuesReport(['recipients'], $timeframe, 'CONV_ID');
        $api->getFlowSeriesReport(['clicks_unique'], $timeframe, 'daily', 'CONV_ID');

        $this->assertCount(3, $history);

        $campaignBody = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame('campaign-values-report', $campaignBody['data']['type']);
        $this->assertSame('CONV_ID', $campaignBody['data']['attributes']['conversion_metric_id']);
        $this->assertSame(['opens', 'clicks'], $campaignBody['data']['attributes']['statistics']);
        $this->assertSame($timeframe, $campaignBody['data']['attributes']['timeframe']);
        $this->assertSame("equals(campaign_id,'C1')", $campaignBody['data']['attributes']['filter']);

        $flowBody = json_decode((string) $history[1]['request']->getBody(), true);
        $this->assertSame('flow-values-report', $flowBody['data']['type']);
        $this->assertSame('CONV_ID', $flowBody['data']['attributes']['conversion_metric_id']);

        $seriesBody = json_decode((string) $history[2]['request']->getBody(), true);
        $this->assertSame('flow-series-report', $seriesBody['data']['type']);
        $this->assertSame('daily', $seriesBody['data']['attributes']['interval']);
        $this->assertSame('CONV_ID', $seriesBody['data']['attributes']['conversion_metric_id']);
    }

    public function testRetryOn429WithRetryAfterSucceeds(): void
    {
        $history = [];
        $api = $this->createClient([
            new Response(
                429,
                ['Retry-After' => '1'],
                json_encode(['errors' => [['status' => 429, 'code' => 'throttled', 'detail' => 'Rate limit exceeded']]])
            ),
            new Response(200, [], json_encode(['data' => [['id' => 'ACC1']]])),
        ], $history);
        $api->setMaxBackoffSleepMicroseconds(1000);

        $result = $api->getAccounts();

        $this->assertSame('ACC1', $result['data'][0]['id']);
        $this->assertCount(2, $history);
        $this->assertSame(KlaviyoApi::REVISION, $history[1]['request']->getHeaderLine('revision'));
    }
}
