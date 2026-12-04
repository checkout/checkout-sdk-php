<?php

namespace Checkout\Tests;

/**
 * A value whose string conversion throws.
 */
class ErrorHandlingThrowingText
{
    public function __toString()
    {
        throw new \RuntimeException("string conversion");
    }
}
