<?php

namespace Checkout\Tests;

/**
 * A failure whose handler context is not an array.
 */
class ErrorHandlingObjectContextException extends \RuntimeException
{
    public function getHandlerContext()
    {
        return new \stdClass();
    }
}
