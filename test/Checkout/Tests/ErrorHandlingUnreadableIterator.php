<?php

namespace Checkout\Tests;

/**
 * A request field that fails when it is iterated.
 */
class ErrorHandlingUnreadableIterator implements \IteratorAggregate
{
    #[\ReturnTypeWillChange]
    public function getIterator()
    {
        throw new \RuntimeException("cannot iterate");
    }
}
