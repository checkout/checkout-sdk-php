<?php

namespace Checkout\Tests;

use Checkout\AbstractCheckoutSdkBuilder;
use Checkout\ApiClient;
use Checkout\CheckoutApiException;
use Checkout\CheckoutConfiguration;
use Checkout\CheckoutException;
use Checkout\CheckoutSdk;
use Checkout\DefaultHttpClientBuilder;
use Checkout\Environment;
use Checkout\OAuthSdkCredentials;
use Checkout\PlatformType;
use Checkout\SdkAuthorization;
use Checkout\SdkCredentialsInterface;
use Mockery\Adapter\Phpunit\MockeryTestCase;
use Monolog\Handler\NullHandler;
use Monolog\Logger;
use ReflectionProperty;

/**
 * The HTTP client the SDK creates is bounded by default timeouts. A client the merchant
 * provides through httpClientBuilder() is used as is.
 */
class HttpClientTimeoutsTest extends MockeryTestCase
{
    /**
     * Timeout, in seconds, of the client used against the server that never answers.
     */
    const SHORT_TIMEOUT_SECONDS = 1;

    /**
     * Upper bound, in seconds, for a request against the server that never answers to fail.
     */
    const MAX_ELAPSED_SECONDS = 10;

    /**
     * @param AbstractCheckoutSdkBuilder $sdkBuilder
     * @return \GuzzleHttp\Client
     */
    private static function clientOf(AbstractCheckoutSdkBuilder $sdkBuilder)
    {
        $property = new ReflectionProperty(AbstractCheckoutSdkBuilder::class, 'httpClientBuilder');
        $property->setAccessible(true);
        return $property->getValue($sdkBuilder)->getClient();
    }

    /**
     * Opens a local TCP server that completes the connection and never sends a byte back.
     *
     * @return resource
     */
    private static function openSilentServer()
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errorNumber, $errorMessage);
        if ($server === false) {
            self::fail('Cannot open a local server: ' . $errorMessage);
        }
        return $server;
    }

    /**
     * @param resource $server
     * @return string
     */
    private static function urlOf($server)
    {
        return 'http://' . stream_socket_get_name($server, false) . '/';
    }

    /**
     * @return DefaultHttpClientBuilder
     */
    private static function shortTimeoutBuilder()
    {
        return new DefaultHttpClientBuilder([
            'connect_timeout' => self::SHORT_TIMEOUT_SECONDS,
            'timeout' => self::SHORT_TIMEOUT_SECONDS,
        ]);
    }

    /**
     * @test
     */
    public function sdkCreatedClientHasDefaultTimeouts()
    {
        $this->assertSame(10, AbstractCheckoutSdkBuilder::DEFAULT_CONNECT_TIMEOUT_SECONDS);
        $this->assertSame(60, AbstractCheckoutSdkBuilder::DEFAULT_TIMEOUT_SECONDS);

        $sdkBuilders = [
            CheckoutSdk::builder()->staticKeys(),
            CheckoutSdk::builder()->oAuth(),
            CheckoutSdk::builder()->previous()->staticKeys(),
        ];
        foreach ($sdkBuilders as $sdkBuilder) {
            $client = self::clientOf($sdkBuilder);
            $this->assertSame(10, $client->getConfig('connect_timeout'));
            $this->assertSame(60, $client->getConfig('timeout'));
        }
    }

    /**
     * @test
     */
    public function customClientKeepsItsOwnOptions()
    {
        $withTimeout = new DefaultHttpClientBuilder(['timeout' => 5]);
        $withoutTimeouts = new DefaultHttpClientBuilder([]);

        $sdkBuilder = CheckoutSdk::builder()->staticKeys()->httpClientBuilder($withTimeout);
        $client = self::clientOf($sdkBuilder);
        $this->assertSame($withTimeout->getClient(), $client);
        $this->assertSame(5, $client->getConfig('timeout'));
        $this->assertNull($client->getConfig('connect_timeout'));

        $sdkBuilder = CheckoutSdk::builder()->oAuth()->httpClientBuilder($withoutTimeouts);
        $client = self::clientOf($sdkBuilder);
        $this->assertSame($withoutTimeouts->getClient(), $client);
        $this->assertNull($client->getConfig('timeout'));
        $this->assertNull($client->getConfig('connect_timeout'));
    }

    /**
     * @test
     */
    public function apiRequestToServerThatNeverAnswersFailsWithApiException()
    {
        $server = self::openSilentServer();
        $logger = new Logger('checkout-sdk-test-php');
        $logger->pushHandler(new NullHandler());
        $apiClient = new ApiClient(new CheckoutConfiguration(
            $this->createMock(SdkCredentialsInterface::class),
            Environment::sandbox(),
            self::shortTimeoutBuilder(),
            $logger
        ), self::urlOf($server));

        $start = microtime(true);
        try {
            $apiClient->get('payments/pay_123', new SdkAuthorization(PlatformType::$default, 'sk_test_xxx'));
            $this->fail('The request to a server that never answers did not fail');
        } catch (CheckoutApiException $e) {
            $this->assertLessThan(self::MAX_ELAPSED_SECONDS, microtime(true) - $start);
        } finally {
            fclose($server);
        }
    }

    /**
     * @test
     */
    public function tokenRequestToServerThatNeverAnswersFailsWithCheckoutException()
    {
        $server = self::openSilentServer();

        $start = microtime(true);
        try {
            OAuthSdkCredentials::init(
                self::shortTimeoutBuilder(),
                'client_id',
                'secret_marker_5f2c',
                self::urlOf($server) . 'connect/token',
                ['gateway']
            );
            $this->fail('The token request to a server that never answers did not fail');
        } catch (CheckoutException $e) {
            $this->assertLessThan(self::MAX_ELAPSED_SECONDS, microtime(true) - $start);
            $this->assertFalse(strpos($e->getMessage(), 'secret_marker_5f2c') !== false);
        } finally {
            fclose($server);
        }
    }
}
