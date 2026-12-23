<?php

namespace Checkout;

use Checkout\Common\AbstractQueryFilter;
use Checkout\Files\FileRequest;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Stream;
use GuzzleHttp\Psr7\Response;

class ApiClient
{
    /**
     * Characters a multipart file name may not hold: double quote, backslash, control characters, line and
     * paragraph separators, and the bidirectional controls U+061C, U+200E, U+200F, U+202A to U+202E and
     * U+2066 to U+2069.
     */
    private const FILE_NAME_REFUSED = '/["\\\\\p{Cc}\p{Zl}\p{Zp}'
        . '\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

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
     * @param mixed $headers
     * @return array
     * @throws CheckoutApiException
     */
    public function get(
        #[\SensitiveParameter]
        string $path,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        #[\SensitiveParameter]
        $headers = null
    ): array {
        return $this->invoke("GET", $path, null, $authorization, null, $headers);
    }

    /**
     * @param string $path
     * @param mixed $requestBody
     * @param SdkAuthorization $authorization
     * @param string|null $idempotencyKey
     * @param mixed|null $headers
     * @return array
     * @throws CheckoutApiException
     */
    public function post(
        #[\SensitiveParameter]
        string $path,
        #[\SensitiveParameter]
        $requestBody,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        ?string $idempotencyKey = null,
        #[\SensitiveParameter]
        $headers = null
    ): array {
        return $this->invoke("POST", $path, $requestBody, $authorization, $idempotencyKey, $headers);
    }

    /**
     * @param string $path
     * @param mixed $requestBody
     * @param SdkAuthorization $authorization
     * @param mixed $headers
     * @return array
     * @throws CheckoutApiException
     */
    public function put(
        #[\SensitiveParameter]
        string $path,
        #[\SensitiveParameter]
        $requestBody,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        #[\SensitiveParameter]
        $headers = null
    ): array {
        return $this->invoke("PUT", $path, $requestBody, $authorization, null, $headers);
    }

    /**
     * @param string $path
     * @param mixed $requestBody
     * @param SdkAuthorization $authorization
     * @param mixed $headers
     * @return array
     * @throws CheckoutApiException
     */
    public function patch(
        #[\SensitiveParameter]
        string $path,
        #[\SensitiveParameter]
        $requestBody,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        #[\SensitiveParameter]
        $headers = null
    ): array {
        return $this->invoke("PATCH", $path, $requestBody, $authorization, null, $headers);
    }

    /**
     * @param string $path
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException
     */
    public function delete(
        #[\SensitiveParameter]
        string $path,
        #[\SensitiveParameter]
        SdkAuthorization $authorization
    ): array {
        return $this->invoke("DELETE", $path, null, $authorization);
    }

    /**
     * Performs a GET with an optional query filter.
     *
     * The filter is nullable: several clients expose an optional filter argument and pass it
     * straight through, so a null must behave exactly like a plain get().
     *
     * @param string $path
     * @param AbstractQueryFilter|null $requestBody
     * @param SdkAuthorization $authorization
     * @param mixed $headers
     * @return array
     * @throws CheckoutApiException
     * @throws CheckoutArgumentException if a filter property holds a value that cannot be sent as a query value
     */
    public function query(
        #[\SensitiveParameter]
        string $path,
        ?AbstractQueryFilter $requestBody,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        #[\SensitiveParameter]
        $headers = null
    ): array {
        if ($requestBody !== null) {
            $queryParameters = $requestBody->getEncodedQueryParameters();
            if (!empty($queryParameters)) {
                $path .= "?" . $queryParameters;
            }
        }
        return $this->invoke("GET", $path, null, $authorization, null, $headers);
    }

    /**
     * @param string $path
     * @param FileRequest $fileRequest
     * @param SdkAuthorization $authorization
     * @return array
     * @throws CheckoutApiException for any failure; before any request when the file name is empty or not
     *     UTF-8 text, holds a double quote, a backslash, a control character, a line or paragraph separator or
     *     a bidirectional control character, or when the path is not a readable file
     */
    public function submitFile(
        #[\SensitiveParameter]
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
     * @throws CheckoutApiException for any failure; before any request when the file name cannot be
     *     sent, as in submitFile
     */
    public function submitFileFilesApi(
        #[\SensitiveParameter]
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
     * @throws CheckoutApiException for any failure; before any request when the file name cannot be sent
     */
    private function submit(
        #[\SensitiveParameter]
        string $path,
        FileRequest $fileRequest,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        string $multipart
    ): array {
        try {
            $this->logger->info("POST " . $this->loggablePath($path));
            $headers = $this->getHeaders($authorization, null, null);

            // Provide a stream with explicit size so Guzzle can set Content-Length correctly.
            // Without this, stream->getSize() may return null (e.g. some stream wrappers),
            // causing Guzzle to use Transfer-Encoding: chunked, which many upload APIs reject.
            $filePath = $fileRequest->file;
            $fileName = self::multipartFileName($filePath);
            // Only a readable regular file is sent. PHP warnings from these checks are silenced: the
            // refusal is the only report.
            if (!@is_file($filePath) || !@is_readable($filePath)) {
                throw new CheckoutArgumentException("File cannot be read");
            }
            $fileSize = filesize($filePath);
            $fileHandle = fopen($filePath, "r");
            $fileStream = new Stream($fileHandle, ["size" => $fileSize]);

            $response = $this->client->request("POST", $this->getRequestUrl($path), [
                "headers" => $headers,
                "multipart" => [
                    [
                        "name" => $multipart,
                        "contents" => $fileStream,
                        "filename" => $fileName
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
            $this->logger->error($this->loggablePath($path) . " error: " . $description);
            if ($e instanceof RequestException) {
                throw CheckoutApiException::from($e);
            }
            throw new CheckoutApiException($description);
        }
    }

    /**
     * The file name sent with an upload: the last component of $filePath, sent between double quotes in
     * the part's Content-Disposition. Only UTF-8 text without the refused characters (FILE_NAME_REFUSED) is
     * sent, so the name received is the name of the file.
     *
     * @param mixed $filePath path of the file to upload
     * @return string the file name, unchanged
     * @throws CheckoutArgumentException when the name is empty or not UTF-8 text, or holds a double quote,
     *     a backslash, a control character, a line or paragraph separator or a bidirectional control
     *     character (U+061C, U+200E, U+200F, U+202A to U+202E, U+2066 to U+2069); the message names no file
     */
    private static function multipartFileName(
        #[\SensitiveParameter]
        $filePath
    ): string {
        $fileName = is_string($filePath) ? basename($filePath) : "";
        // Without a name the HTTP client would pick one. Anything but a clean "no match" (a PCRE error
        // returns false) is refused.
        if ($fileName === ""
            || preg_match('//u', $fileName) !== 1
            || preg_match(self::FILE_NAME_REFUSED, $fileName) !== 0) {
            throw new CheckoutArgumentException("Invalid file name");
        }
        return $fileName;
    }

    /**
     * @param string $method
     * @param string $path
     * @param mixed $requestBody
     * @param SdkAuthorization $authorization
     * @param string|null $idempotencyKey
     * @param mixed $headers
     * @return array
     * @throws CheckoutApiException for any failure: with the status and the error details of an HTTP
     *     response, otherwise with a description of the failure (CheckoutUtils::describeFailure)
     */
    private function invoke(
        string $method,
        #[\SensitiveParameter]
        string $path,
        #[\SensitiveParameter]
        $requestBody,
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        ?string $idempotencyKey = null,
        #[\SensitiveParameter]
        $headers = null
    ): array {
        try {
            $this->logger->info($method . " " . $this->loggablePath($path));

            // Determine body and content type for the request depending on the incoming requestBody
            if ($requestBody !== null) {
                if (is_array($requestBody) && $this->isMultipartFormData($requestBody)) {
                    // Handle multipart form data content
                    $body = $requestBody;
                    $contentType = null; // Let Guzzle set multipart content type
                } elseif (is_string($requestBody) && $this->isFormUrlEncodedContent($requestBody)) {
                    // Handle form URL encoded content
                    $body = $requestBody;
                    $contentType = "application/x-www-form-urlencoded";
                } else {
                    // Default: JSON call, serialize body to JSON
                    $body = $this->jsonSerializer->serialize($requestBody);
                    $contentType = "application/json";
                }
            } else {
                // Empty default
                $body = null;
                $contentType = "application/json";
            }

            // Build up the headers with correct content type
            $requestHeaders = $this->getHeaders($authorization, $contentType, $idempotencyKey, $headers);

            // Make the call
            $response = $this->client->request($method, $this->getRequestUrl($path), [
                "body" => $body,
                "headers" => $requestHeaders
            ]);
            return $this->getResponseContents($response);
        } catch (\Throwable $e) {
            $description = CheckoutUtils::describeFailure($e);
            $this->logger->error($this->loggablePath($path) . " error: " . $description);
            if ($e instanceof RequestException) {
                throw CheckoutApiException::from($e);
            }
            throw new CheckoutApiException($description);
        }
    }

    /**
     * Writes a request path for a log line, without its query string or fragment. A segment that
     * holds "tok_" in any letter case, once percent-decoded, is written as tok_***; a segment that
     * holds anything other than printable ASCII once decoded is written as ***.
     *
     * @param string $path
     * @return string
     */
    private function loggablePath(
        #[\SensitiveParameter]
        string $path
    ): string {
        $segments = explode("/", preg_split('/[?#]/', $path, 2)[0]);
        foreach ($segments as $index => $segment) {
            $decoded = $segment;
            do {
                $previous = $decoded;
                $decoded = rawurldecode($decoded);
            } while ($decoded !== $previous);
            if (stripos($decoded, "tok_") !== false) {
                $segments[$index] = "tok_***";
            } elseif (preg_match('/[^\x20-\x7E]/', $decoded) === 1) {
                $segments[$index] = "***";
            }
        }
        return implode("/", $segments);
    }

    /**
     * @param string $path
     * @return string the base URI of the environment followed by $path
     */
    private function getRequestUrl(
        #[\SensitiveParameter]
        string $path
    ): string {
        return $this->baseUri . $path;
    }

    /**
     * @param SdkAuthorization $authorization
     * @param string|null $contentType
     * @param string|null $idempotencyKey
     * @param mixed $customHeaders
     * @return array
     * @throws CheckoutAuthorizationException when the authorization value cannot be sent
     * @throws CheckoutArgumentException when a header value holds a control character other than tab;
     *     the message names no value
     */
    private function getHeaders(
        #[\SensitiveParameter]
        SdkAuthorization $authorization,
        ?string $contentType,
        ?string $idempotencyKey,
        #[\SensitiveParameter]
        $customHeaders = null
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

        // Add custom headers using reflection
        if ($customHeaders !== null) {
            $reflection = new \ReflectionClass($customHeaders);
            
            // Check if the class defines custom header mappings
            $customMappings = [];
            if ($reflection->hasMethod('getHeaderMappings')) {
                $customMappings = $customHeaders->getHeaderMappings();
            }
            
            // Private properties are readable through reflection since PHP 8.1, the SDK floor,
            // so no setAccessible(): PHP 8.5 deprecates it and the call has no effect.
            foreach ($reflection->getProperties() as $property) {
                $value = $property->getValue($customHeaders);
                if ($value !== null && $value !== '') {
                    $propertyName = $property->getName();
                    
                    // Use custom mapping if available, otherwise convert using default logic
                    $headerName = isset($customMappings[$propertyName])
                        ? $customMappings[$propertyName]
                        : $this->convertPropertyToHeader($propertyName);
                    
                    $headers[$headerName] = (string)$value;
                }
            }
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
     * Convert PHP property name to HTTP header format
     * @param string $propertyName
     * @return string
     */
    private function convertPropertyToHeader(string $propertyName): string
    {
        // Convert snake_case to Pascal-Case for HTTP headers
        $parts = explode('_', $propertyName);
        return implode('-', array_map('ucfirst', $parts));
    }

    /**
     * Check if request body represents multipart form data
     * @param mixed $requestBody
     * @return bool
     */
    private function isMultipartFormData(
        #[\SensitiveParameter]
        $requestBody
    ): bool {
        // Check if it's an array with multipart structure (name, contents, filename)
        if (is_array($requestBody)) {
            foreach ($requestBody as $item) {
                if (is_array($item) && isset($item['name']) && isset($item['contents'])) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Check if request body is form URL encoded content
     * @param mixed $requestBody
     * @return bool
     */
    private function isFormUrlEncodedContent(
        #[\SensitiveParameter]
        $requestBody
    ): bool {
        // Check if it's a string that looks like URL encoded form data (key=value&key2=value2)
        if (is_string($requestBody)) {
            return preg_match('/^[^=]+=[^&]*(&[^=]+=[^&]*)*$/', $requestBody) === 1;
        }
        return false;
    }

    /**
     * @param Response $response
     * @return array
     */
    private function getResponseContents(Response $response): array
    {
        $contentType = $response->getHeader("Content-Type");
        if (in_array("text/csv", $contentType)) {
            return $this->createResponse($response, $response->getBody()->getContents());
        }
        return $this->createResponse($response, $this->jsonSerializer->deserialize($response->getBody()));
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
