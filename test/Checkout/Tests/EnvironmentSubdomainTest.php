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
}
