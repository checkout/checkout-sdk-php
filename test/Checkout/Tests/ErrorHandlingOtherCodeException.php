<?php

namespace Checkout\Tests;

use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * A failure of the HTTP client whose code differs from the status of its response.
 */
class ErrorHandlingOtherCodeException extends RequestException
{
    public function __construct($message, RequestInterface $request, ResponseInterface $response)
    {
        parent::__construct($message, $request, $response);
        $this->code = 500;
    }
}
