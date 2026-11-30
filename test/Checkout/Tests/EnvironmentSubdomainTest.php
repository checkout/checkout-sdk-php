<?php

namespace Checkout\Tests;

use Checkout\Environment;
use Checkout\EnvironmentSubdomain;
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
}
