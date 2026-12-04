<?php

namespace Checkout\Tests;

/**
 * A failure whose handler context cannot be read.
 */
class ErrorHandlingFailingContextException extends \RuntimeException
{
    public function getHandlerContext()
    {
        throw new \LogicException("no context");
    }
}
