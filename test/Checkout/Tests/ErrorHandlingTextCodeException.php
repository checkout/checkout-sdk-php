<?php

namespace Checkout\Tests;

use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\RequestInterface;

/**
 * A failure of the HTTP client whose code is text.
 */
class ErrorHandlingTextCodeException extends RequestException
{
    public function __construct($message, RequestInterface $request)
    {
        parent::__construct($message, $request);
        $this->code = ErrorHandlingTest::FAILURE_CODE;
    }
}
