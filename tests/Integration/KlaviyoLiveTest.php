<?php

declare(strict_types=1);

namespace Tests\Integration;

use Anibalealvarezs\KlaviyoApi\KlaviyoApi;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class KlaviyoLiveTest extends TestCase
{
    public function testGetAccountsLive(): void
    {
        if (getenv('KLAVIYO_LIVE_TESTS') !== '1') {
            $this->markTestSkipped('Set KLAVIYO_LIVE_TESTS=1 to run live Klaviyo integration tests.');
        }

        $configFile = dirname(__DIR__, 2) . '/config/config.yaml';
        if (!is_readable($configFile)) {
            $this->markTestSkipped('config/config.yaml not found.');
        }

        $config = Yaml::parseFile($configFile);
        $apiKey = (string) ($config['klaviyo_api_key'] ?? '');
        if ($apiKey === '') {
            $this->markTestSkipped('klaviyo_api_key missing from config/config.yaml.');
        }

        $api = new KlaviyoApi($apiKey);
        $response = $api->getAccounts();

        $this->assertArrayHasKey('data', $response);
        $this->assertNotEmpty($response['data']);
    }
}
