<?php

namespace Checkout\Tests;

use Checkout\CheckoutSdk;
use Checkout\Environment;
use Checkout\EnvironmentSubdomain;
use Checkout\HttpClientBuilderInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

class EnvironmentSubdomainTest extends TestCase
{
    /**
     * @test
     */
    public function subdomainIsAddedToTheHost()
    {
        $environmentSubdomain = new EnvironmentSubdomain(Environment::sandbox(), "abc");

        $this->assertSame("https://abc.api.sandbox.checkout.com/", $environmentSubdomain->getBaseUri());
    }

    /**
     * @test
     */
    public function subdomainWithTrailingNewlineIsNotUsed()
    {
        $environmentSubdomain = new EnvironmentSubdomain(Environment::sandbox(), "abc\n");

        $this->assertSame("https://api.sandbox.checkout.com/", $environmentSubdomain->getBaseUri());
    }

    /**
     * @return array
     */
    public function privateLinkSubdomainProvider()
    {
        return [
            "sandbox" => [Environment::sandbox(), "https://pl-vkuhvk4v.api.sandbox.checkout.com/"],
            "production" => [Environment::production(), "https://pl-vkuhvk4v.api.checkout.com/"],
        ];
    }

    /**
     * @test
     * @dataProvider privateLinkSubdomainProvider
     * @param Environment $environment
     * @param string $expectedApiUrl
     */
    public function privateLinkPrefixIsKeptOnTheApiHost(Environment $environment, $expectedApiUrl)
    {
        $environmentSubdomain = new EnvironmentSubdomain($environment, "pl-vkuhvk4v");

        $this->assertSame($expectedApiUrl, $environmentSubdomain->getBaseUri());
    }

    /**
     * @test
     */
    public function subdomainThatOnlyStartsWithPlIsUsedAsGiven()
    {
        $environmentSubdomain = new EnvironmentSubdomain(Environment::sandbox(), "plabc123");

        $this->assertSame("https://plabc123.api.sandbox.checkout.com/", $environmentSubdomain->getBaseUri());
    }

    /**
     * @return array
     */
    public function invalidPrivateLinkSubdomainProvider()
    {
        return [
            "prefix only" => ["pl-"],
            "double prefix" => ["pl-pl-abc"],
            "uppercase prefix" => ["PL-abc"],
            "trailing newline" => ["pl-abc\n"],
            "hyphen elsewhere" => ["abc-pl"],
        ];
    }

    /**
     * @test
     * @dataProvider invalidPrivateLinkSubdomainProvider
     * @param string $subdomain
     */
    public function invalidPrivateLinkSubdomainIsNotUsed($subdomain)
    {
        $environmentSubdomain = new EnvironmentSubdomain(Environment::sandbox(), $subdomain);

        $this->assertSame("https://api.sandbox.checkout.com/", $environmentSubdomain->getBaseUri());
    }

    /**
     * @test
     */
    public function oAuthTokenRequestKeepsTheEnvironmentTokenUrlWithPrivateLinkSubdomain()
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(
                200,
                ["Content-Type" => "application/json"],
                '{"access_token":"tok","token_type":"Bearer","expires_in":3600}'
            ),
        ]));
        $stack->push(Middleware::history($history));
        $httpClientBuilder = $this->createMock(HttpClientBuilderInterface::class);
        $httpClientBuilder->method("getClient")->willReturn(new Client(["handler" => $stack]));

        CheckoutSdk::builder()
            ->oAuth()
            ->clientCredentials("client_id", "client_secret")
            ->environment(Environment::sandbox())
            ->environmentSubdomain("pl-vkuhvk4v")
            ->httpClientBuilder($httpClientBuilder)
            ->build();

        $this->assertCount(1, $history);
        $this->assertSame("POST", $history[0]["request"]->getMethod());
        $this->assertSame(
            "https://access.sandbox.checkout.com/connect/token",
            (string)$history[0]["request"]->getUri()
        );
    }
}
