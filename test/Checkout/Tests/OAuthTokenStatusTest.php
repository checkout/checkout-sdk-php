<?php

namespace Checkout\Tests;

use Checkout\AuthorizationType;
use Checkout\CheckoutAuthorizationException;
use Checkout\HttpClientBuilderInterface;
use Checkout\OAuthSdkCredentials;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Mockery\Adapter\Phpunit\MockeryTestCase;

/**
 * A token response with a status other than 200 is rejected even when the HTTP client does
 * not throw on error statuses (http_errors set to false).
 */
class OAuthTokenStatusTest extends MockeryTestCase
{
    /**
     * A well formed token body, so only the status code can reject the response.
     */
    const VALID_TOKEN_BODY = '{"access_token":"tok","token_type":"Bearer","expires_in":3600}';

    /**
     * @param int $statusCode
     * @param string $body token response body
     * @return OAuthSdkCredentials
     */
    private function initOAuth($statusCode, $body = self::VALID_TOKEN_BODY)
    {
        $client = new Client([
            'handler' => HandlerStack::create(new MockHandler([
                new Response($statusCode, ['Content-Type' => 'application/json'], $body),
            ])),
            'http_errors' => false,
        ]);
        $builder = $this->createMock(HttpClientBuilderInterface::class);
        $builder->method('getClient')->willReturn($client);
        return OAuthSdkCredentials::init(
            $builder,
            'client_id',
            'client_secret',
            'https://access.sandbox.checkout.com/connect/token',
            ['gateway']
        );
    }

    /**
     * @return array
     */
    public static function nonSuccessStatusCodes()
    {
        return [
            '199' => [199],
            '201' => [201],
            '299' => [299],
            '302' => [302],
            '400' => [400],
            '401' => [401],
            '403' => [403],
            '500' => [500],
            '503' => [503],
        ];
    }

    /**
     * @test
     * @dataProvider nonSuccessStatusCodes
     * @param int $statusCode
     */
    public function nonSuccessTokenResponseIsRejectedWithItsStatus($statusCode)
    {
        try {
            $this->initOAuth($statusCode);
            $this->fail('A token response with status ' . $statusCode . ' was accepted');
        } catch (CheckoutAuthorizationException $e) {
            $this->assertSame('OAuth token request failed with status ' . $statusCode, $e->getMessage());
        }
    }

    /**
     * @test
     */
    public function errorTokenResponseKeepsItsOAuthErrorCode()
    {
        try {
            $this->initOAuth(400, '{"error":"invalid_client","error_description":"not repeated"}');
            $this->fail('A token response with status 400 was accepted');
        } catch (CheckoutAuthorizationException $e) {
            $this->assertSame('OAuth token request failed with status 400 (invalid_client)', $e->getMessage());
        }
    }

    /**
     * @test
     */
    public function okTokenResponseProducesAuthorization()
    {
        $credentials = $this->initOAuth(200);

        $authorization = $credentials->getAuthorization(AuthorizationType::$oAuth);

        $this->assertSame('Bearer tok', $authorization->getAuthorizationHeader());
    }
}
