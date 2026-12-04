<?php

namespace Checkout;

use Checkout\Common\AbstractQueryFilter;
use Checkout\Files\FileRequest;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Stream;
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
        ?string $baseUri = null
    ) {
        $this->configuration = $configuration;
        $this->client = $configuration->getHttpClientBuilder()->getClient();
        $this->jsonSerializer = new JsonSerializer();
        $this->logger = $this->configuration->getLogger();
        $this->baseUri = $baseUri !== null
            ? $baseUri
            : $this->configuration->getEnvironment()->getBaseUri();
    }

    /**
     * @param string $path
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function get(
        string $path,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ): array {
        return $this->invoke("GET", $path, null, $authorization);
    }

    /**
     * @param string $path
     * @param mixed $body
     * @param SdkAuthorization $authorization
     * @param string|null $idempotencyKey
     * @return array
     * @throws CheckoutApiException
     */
    public function post(
        string $path,
        #[\SensitiveParameter]
        $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        ?string $idempotencyKey = null
    ): array {
        return $this->invoke("POST", $path, $body, $authorization, $idempotencyKey);
    }

    /**
     * @param string $path
     * @param mixed $body
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function put(
        string $path,
        #[\SensitiveParameter]
        $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ): array {
        return $this->invoke("PUT", $path, $body, $authorization);
    }

    /**
     * @param string $path
     * @param mixed $body
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function patch(
        string $path,
        #[\SensitiveParameter]
        $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ): array {
        return $this->invoke("PATCH", $path, $body, $authorization);
    }

    /**
     * @param string $path
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function delete(
        string $path,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ): array {
        return $this->invoke("DELETE", $path, null, $authorization);
    }

    /**
     * @param string $path
     * @param AbstractQueryFilter $body
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException if a filter property holds a value that cannot be sent as a query value
     */
    public function query(
        string $path,
        AbstractQueryFilter $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ): array {
        $this->logger->info("GET " . $path);
        $queryParameters = $body->getEncodedQueryParameters();
        if (!empty($queryParameters)) {
            $path .= "?" . $queryParameters;
        }
        return $this->invoke("GET", $path, null, $authorization);
    }

    /**
     * @param string $path
     * @param FileRequest $fileRequest
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function submitFile(
        string $path,
        FileRequest $fileRequest,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ): array {
        return $this->submit($path, $fileRequest, $authorization, "file");
    }

    /**
     * @param string $path
     * @param FileRequest $fileRequest
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function submitFileFilesApi(
        string $path,
        FileRequest $fileRequest,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ): array {
        return $this->submit($path, $fileRequest, $authorization, "path");
    }

    /**
     * @param string $path
     * @param FileRequest $fileRequest
     * @param SdkAuthorization $authorization
     * @param string $multipart
     * @return array
     * @throws CheckoutApiException
     */
    private function submit(
        string $path,
        FileRequest $fileRequest,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        string $multipart
    ): array {
        try {
            $this->logger->info("POST " . $path);
            $headers = $this->getHeaders($authorization, null, null);

            // Provide a stream with explicit size so Guzzle can set Content-Length correctly.
            // Without this, stream->getSize() may return null (e.g. some stream wrappers),
            // causing Guzzle to use Transfer-Encoding: chunked, which many upload APIs reject.
            $filePath = $fileRequest->file;
            $fileSize = filesize($filePath);
            $fileHandle = fopen($filePath, "r");
            $fileStream = new Stream($fileHandle, ["size" => $fileSize]);

            $response = $this->client->request("POST", $this->getRequestUrl($path), [
                "headers" => $headers,
                "multipart" => [
                    [
                        "name" => $multipart,
                        "contents" => $fileStream,
                        "filename" => basename($filePath)
                    ],
                    [
                        "name" => "purpose",
                        "contents" => $fileRequest->purpose
                    ]
                ]
            ]);
            return $this->getResponseContents($response);
        } catch (\Throwable $e) {
            $description = CheckoutUtils::describeFailure($e);
            $this->logger->error($path . " error: " . $description);
            if ($e instanceof RequestException) {
                throw CheckoutApiException::from($e);
            }
            throw new CheckoutApiException($description);
        }
    }

    /**
     * @param string $method
     * @param string $path
     * @param mixed $body request object, serialized to JSON here; null sends no body
     * @param SdkAuthorization $authorization
     * @param string|null $idempotencyKey
     * @return array
     * @throws CheckoutApiException for any failure: with the status and the error details of an HTTP
     *     response, otherwise with a description of the failure (CheckoutUtils::describeFailure)
     */
    private function invoke(
        string $method,
        string $path,
        #[\SensitiveParameter]
        $body,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        ?string $idempotencyKey = null
    ): array {
        try {
            $this->logger->info($method . " " . $path);
            $json = $body === null ? null : $this->jsonSerializer->serialize($body);
            $headers = $this->getHeaders($authorization, "application/json", $idempotencyKey);
            $response = $this->client->request($method, $this->getRequestUrl($path), [
                "body" => $json,
                "headers" => $headers
            ]);
            return $this->getResponseContents($response);
        } catch (\Throwable $e) {
            $description = CheckoutUtils::describeFailure($e);
            $this->logger->error($path . " error: " . $description);
            if ($e instanceof RequestException) {
                throw CheckoutApiException::from($e);
            }
            throw new CheckoutApiException($description);
        }
    }

    private function getRequestUrl(string $path): string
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
        ?string $contentType,
        ?string $idempotencyKey
    ): array {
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

        // Every header value, Authorization included, is checked here once. Anything but a clean
        // "no match" (a PCRE error returns false) is refused.
        foreach ($headers as $value) {
            foreach (is_array($value) ? $value : [$value] as $item) {
                if (preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', (string)$item) !== 0) {
                    throw new CheckoutArgumentException("Invalid header value");
                }
            }
        }
        return $headers;
    }

    /**
     * @param Response $response
     * @return array
     */
    private function getResponseContents(Response $response): array
    {
        $contentType = $response->getHeader("Content-Type");
        // Strict: a loose comparison would convert a header value that is not text.
        if (in_array("text/csv", $contentType, true)) {
            return $this->createResponse($response, $response->getBody()->getContents());
        }
        $text = CheckoutUtils::contentsOf($response->getBody());
        return $this->createResponse($response, $text === null ? null : $this->jsonSerializer->deserialize($text));
    }

    /**
     * @param Response|null $http_response
     * @param string|array|null $data
     * @return array
     */
    private static function createResponse(?Response $http_response = null, $data = null): array
    {
        $response = [];
        if ($http_response !== null) {
            $response["http_metadata"] = CheckoutUtils::getHttpMetadata($http_response);
        }
        if ($data !== null) {
            if (is_array($data)) {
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
