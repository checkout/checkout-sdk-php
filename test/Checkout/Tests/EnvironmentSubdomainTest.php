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
    public function subdomainIsAddedToTheHosts()
    {
        $environmentSubdomain = new EnvironmentSubdomain(Environment::sandbox(), "abc");

        $this->assertSame("https://abc.api.sandbox.checkout.com/", $environmentSubdomain->getBaseUri());
        $this->assertSame(
            "https://abc.access.sandbox.checkout.com/connect/token",
            $environmentSubdomain->getAuthorizationUri()
        );
    }

    /**
     * @test
     */
    public function subdomainWithTrailingNewlineIsNotUsed()
    {
        $environmentSubdomain = new EnvironmentSubdomain(Environment::sandbox(), "abc\n");

        $this->assertSame("https://api.sandbox.checkout.com/", $environmentSubdomain->getBaseUri());
        $this->assertSame(
            "https://access.sandbox.checkout.com/connect/token",
            $environmentSubdomain->getAuthorizationUri()
        );
    }

    /**
     * @return array
     */
    public function privateLinkSubdomainProvider()
    {
        return [
            "sandbox" => [
                Environment::sandbox(),
                "https://pl-vkuhvk4v.api.sandbox.checkout.com/",
                "https://vkuhvk4v.access.sandbox.checkout.com/connect/token",
            ],
            "production" => [
                Environment::production(),
                "https://pl-vkuhvk4v.api.checkout.com/",
                "https://vkuhvk4v.access.checkout.com/connect/token",
            ],
        ];
    }

    /**
     * @test
     * @dataProvider privateLinkSubdomainProvider
     * @param Environment $environment
     * @param string $expectedApiUrl
     * @param string $expectedTokenUrl
     */
    public function privateLinkPrefixIsKeptOnTheApiHostOnly(
        Environment $environment,
        $expectedApiUrl,
        $expectedTokenUrl
    ) {
        $environmentSubdomain = new EnvironmentSubdomain($environment, "pl-vkuhvk4v");

        $this->assertSame($expectedApiUrl, $environmentSubdomain->getBaseUri());
        $this->assertSame($expectedTokenUrl, $environmentSubdomain->getAuthorizationUri());
    }

    /**
     * @test
     */
    public function subdomainThatOnlyStartsWithPlIsUsedAsGiven()
    {
        $environmentSubdomain = new EnvironmentSubdomain(Environment::sandbox(), "plabc123");

        $this->assertSame("https://plabc123.api.sandbox.checkout.com/", $environmentSubdomain->getBaseUri());
        $this->assertSame(
            "https://plabc123.access.sandbox.checkout.com/connect/token",
            $environmentSubdomain->getAuthorizationUri()
        );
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
        $this->assertSame(
            "https://access.sandbox.checkout.com/connect/token",
            $environmentSubdomain->getAuthorizationUri()
        );
    }

    /**
     * @test
     */
    public function oAuthTokenRequestGoesToTheSubdomainWithoutThePrivateLinkPrefix()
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
            "https://vkuhvk4v.access.sandbox.checkout.com/connect/token",
            (string)$history[0]["request"]->getUri()
        );
    }
}
