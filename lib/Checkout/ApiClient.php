<?php

namespace Checkout;

use Checkout\Common\AbstractQueryFilter;
use Checkout\Files\FileRequest;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Response;

class ApiClient
{

    private $configuration;

    private $client;

    private $jsonSerializer;

    private $logger;

    private $baseUri;

    /**
     * @param CheckoutConfiguration $configuration
     * @param string|null $baseUri base URI of the API; the environment's base URI when null
     */
    public function __construct(
        #[\SensitiveParameter]
        CheckoutConfiguration $configuration,
        $baseUri = null
    ) {
        $this->configuration = $configuration;
        $this->client = $configuration->getHttpClientBuilder()->getClient();
        $this->jsonSerializer = new JsonSerializer();
        $this->logger = $this->configuration->getLogger();
        $this->baseUri = $baseUri != null ? $baseUri : $this->configuration->getEnvironment()->getBaseUri();
    }

    /**
     * @param $path
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function get(
        $path,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ) {
        return $this->invoke("GET", $path, null, $authorization);
    }

    /**
     * @param $path
     * @param mixed $body
     * @param SdkAuthorization $authorization
     * @param string|null $idempotencyKey
     * @return array
     * @throws CheckoutApiException
     */
    public function post(
        $path,
        #[\SensitiveParameter]
        $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        $idempotencyKey = null
    ) {
        return $this->invoke("POST", $path, $body, $authorization, $idempotencyKey);
    }

    /**
     * @param $path
     * @param mixed $body
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function put(
        $path,
        #[\SensitiveParameter]
        $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ) {
        return $this->invoke("PUT", $path, $body, $authorization);
    }

    /**
     * @param $path
     * @param mixed $body
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function patch(
        $path,
        #[\SensitiveParameter]
        $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ) {
        return $this->invoke("PATCH", $path, $body, $authorization);
    }

    /**
     * @param $path
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function delete(
        $path,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ) {
        return $this->invoke("DELETE", $path, null, $authorization);
    }

    /**
     * @param $path
     * @param AbstractQueryFilter $body
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException if a filter property holds a value that cannot be sent as a query value
     */
    public function query(
        $path,
        AbstractQueryFilter $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ) {
        $this->logger->info("GET " . $path);
        $queryParameters = $body->getEncodedQueryParameters();
        if (!empty($queryParameters)) {
            $path .= "?" . $queryParameters;
        }
        return $this->invoke("GET", $path, null, $authorization);
    }

    /**
     * @param $path
     * @param FileRequest $fileRequest
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function submitFile(
        $path,
        FileRequest $fileRequest,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ) {
        return $this->submit($path, $fileRequest, $authorization, "file");
    }

    /**
     * @param $path
     * @param FileRequest $fileRequest
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function submitFileFilesApi(
        $path,
        FileRequest $fileRequest,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ) {
        return $this->submit($path, $fileRequest, $authorization, "path");
    }

    /**
     * @param $path
     * @param FileRequest $fileRequest
     * @param SdkAuthorization $authorization
     * @param $multipart
     * @return array
     * @throws CheckoutApiException
     */
    private function submit(
        $path,
        FileRequest $fileRequest,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        $multipart
    ) {
        try {
            $this->logger->info("POST " . $path);
            $headers = $this->getHeaders($authorization, null, null);
            $response = $this->client->request("POST", $this->getRequestUrl($path), [
                "headers" => $headers,
                "multipart" => [
                    [
                        "name" => $multipart,
                        "contents" => fopen($fileRequest->file, "r")
                    ],
                    [
                        "name" => "purpose",
                        "contents" => $fileRequest->purpose
                    ]
                ]]);
            return $this->getResponseContents($response);
        } catch (\Exception $e) {
            throw $this->failure($path, $e);
        } catch (\Throwable $e) {
            throw $this->failure($path, $e);
        }
    }

    /**
     * @param string $method
     * @param string $path
     * @param mixed $body request body, serialized to JSON here; null sends no body
     * @param SdkAuthorization $authorization
     * @param string|null $idempotencyKey
     * @return array
     * @throws CheckoutApiException for any failure: with the status and the error details of an HTTP
     *     response, otherwise with a description of the failure (CheckoutUtils::describeFailure)
     */
    private function invoke(
        $method,
        $path,
        #[\SensitiveParameter]
        $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        $idempotencyKey = null
    ) {
        try {
            $this->logger->info($method . " " . $path);
            $serialized = is_null($body) ? null : $this->jsonSerializer->serialize($body);
            $headers = $this->getHeaders($authorization, "application/json", $idempotencyKey);
            $response = $this->client->request($method, $this->getRequestUrl($path), [
                "body" => $serialized,
                "headers" => $headers
            ]);
            return $this->getResponseContents($response);
        } catch (\Exception $e) {
            throw $this->failure($path, $e);
        } catch (\Throwable $e) {
            throw $this->failure($path, $e);
        }
    }

    /**
     * Logs a failed request and gives the exception to throw for it.
     *
     * @param string $path
     * @param \Throwable|\Exception $failure the failure (untyped: PHP 5.6 has no Throwable)
     * @return CheckoutApiException with the status and the error details of an HTTP response,
     *     otherwise with a description of the failure (CheckoutUtils::describeFailure)
     */
    private function failure(
        $path,
        #[\SensitiveParameter]
        $failure
    ) {
        $description = CheckoutUtils::describeFailure($failure);
        $this->logger->error($path . " error: " . $description);
        if ($failure instanceof RequestException) {
            return CheckoutApiException::from($failure);
        }
        return new CheckoutApiException($description);
    }

    /**
     * @param string $path
     * @return string
     */
    private function getRequestUrl($path)
    {
        return $this->baseUri . $path;
    }

    /**
     * @param SdkAuthorization $authorization
     * @param string|null $contentType
     * @param string|null $idempotencyKey
     * @return array
     * @throws CheckoutAuthorizationException when the authorization value cannot be sent
     * @throws CheckoutArgumentException when a header value holds a control character other than tab;
     *     the message names no value
     */
    private function getHeaders(
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        $contentType,
        $idempotencyKey
    ) {
        $headers = [
            "User-agent" => CheckoutUtils::PROJECT_NAME . "/" . CheckoutUtils::PROJECT_VERSION,
            "Accept" => "application/json",
            "Authorization" => $authorization->getAuthorizationHeader()
        ];
        if (!empty($contentType)) {
            $headers["Content-Type"] = $contentType;
        }
        if (!empty($idempotencyKey)) {
            $headers["Cko-Idempotency-Key"] = $idempotencyKey;
        }
        // Every header value, Authorization included, is checked here once. A value that is not
        // scalar is refused before the cast: below PHP 8, casting an object without __toString is
        // a fatal error no catch can handle, and the HTTP client refuses objects and arrays anyway.
        // Anything but a clean "no match" (a PCRE error returns false) is refused.
        foreach ($headers as $value) {
            foreach (is_array($value) ? $value : array($value) as $item) {
                if (!is_scalar($item) || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', (string)$item) !== 0) {
                    throw new CheckoutArgumentException("Invalid header value");
                }
            }
        }
        return $headers;
    }

    /**
     * @param $response
     * @return array
     */
    private function getResponseContents($response)
    {
        $contentType = $response->getHeader("Content-Type");
        // A body that is not text is treated as no body (CheckoutUtils::contentsOf).
        $contents = CheckoutUtils::contentsOf($response->getBody());
        if (in_array("text/csv", $contentType, true)) {
            return $this->createResponse($response, $contents);
        }
        return $this->createResponse(
            $response,
            $contents === null ? null : $this->jsonSerializer->deserialize($contents)
        );
    }

    /**
     * @param Response|null $http_response
     * @param string|array $data
     * @return array
     */
    private static function createResponse($http_response = null, $data = null)
    {
        $response = array();
        if ($http_response != null) {
            $response["http_metadata"] = CheckoutUtils::getHttpMetadata($http_response);
        }
        if ($data != null) {
            if (is_array($data)) {
                //Validate if array is sequential, basically list contents
                if (array_keys($data) !== range(0, count($data) - 1)) {
                    $response = array_merge($response, $data);
                } else {
                    $response["items"] = $data;
                }
            }
            if (is_string($data)) {
                $response["contents"] = $data;
            }
        }
        return $response;
    }
}
