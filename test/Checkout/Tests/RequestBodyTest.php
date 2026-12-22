<?php

namespace Checkout\Tests;

use Checkout\ApiClient;
use Checkout\AuthorizationType;
use Checkout\CheckoutApiException;
use Checkout\CheckoutArgumentException;
use Checkout\CheckoutConfiguration;
use Checkout\Environment;
use Checkout\Files\FileRequest;
use Checkout\Files\FilesClient;
use Checkout\HttpClientBuilderInterface;
use Checkout\JsonSerializer;
use Checkout\Payments\PaymentsClient;
use Checkout\Payments\RefundRequest;
use Checkout\PlatformType;
use Checkout\SdkAuthorization;
use Checkout\SdkCredentialsInterface;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Mockery\Adapter\Phpunit\MockeryTestCase;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Psr\Http\Message\RequestInterface;

/**
 * Request bodies and file uploads: a request is sent exactly as built, or refused before any request
 * with an error and log lines that quote no request value.
 */
class RequestBodyTest extends MockeryTestCase
{
    /**
     * Marker put in every hostile value; it must not appear in an error or a log line.
     */
    const MARKER = "zqbody";

    /**
     * @var RequestInterface[] every request that reached the handler
     */
    private $requests = [];

    /**
     * @var TestHandler
     */
    private $logs;

    /**
     * @var CheckoutConfiguration
     */
    private $configuration;

    /**
     * @var ApiClient
     */
    private $apiClient;

    /**
     * @var string directory of the files created by a test
     */
    private $directory;

    /**
     * @var string|false xdebug.max_nesting_level before this class, false without Xdebug
     */
    private static $nestingLevel;

    /**
     * Bodies nested 512 levels deep need more PHP frames than Xdebug allows by default (512), in the
     * serializer and when PHPUnit prints a data set, before any @before method runs.
     *
     * @beforeClass
     */
    public static function allowDeepBodies()
    {
        self::$nestingLevel = ini_get("xdebug.max_nesting_level");
        if (self::$nestingLevel !== false) {
            ini_set("xdebug.max_nesting_level", "4096");
        }
    }

    /**
     * @afterClass
     */
    public static function restoreNestingLevel()
    {
        if (self::$nestingLevel !== false) {
            ini_set("xdebug.max_nesting_level", self::$nestingLevel);
        }
    }

    /**
     * @before
     */
    public function init()
    {
        $this->requests = [];
        $this->logs = new TestHandler();
        $stack = HandlerStack::create(function (RequestInterface $request) {
            $this->requests[] = $request;
            return Create::promiseFor(
                new Response(202, ["Content-Type" => "application/json"], '{"action_id":"act_1"}')
            );
        });
        $builder = $this->createMock(HttpClientBuilderInterface::class);
        $builder->method("getClient")->willReturn(new Client(["handler" => $stack]));
        $credentials = $this->createMock(SdkCredentialsInterface::class);
        $credentials->method("getAuthorization")->willReturn($this->authorization());
        $logger = new Logger("checkout-sdk-test-php");
        $logger->pushHandler($this->logs);
        $this->configuration = new CheckoutConfiguration($credentials, Environment::sandbox(), $builder, $logger);
        $this->apiClient = new ApiClient($this->configuration);
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . "checkout-upload-" . uniqid();
        mkdir($this->directory);
    }

    /**
     * @after
     */
    public function removeFiles()
    {
        // A recorded upload keeps its file open; Windows deletes an open file only once it is closed.
        foreach ($this->requests as $request) {
            $request->getBody()->close();
        }
        foreach (scandir($this->directory) as $name) {
            if ($name !== "." && $name !== "..") {
                unlink($this->directory . DIRECTORY_SEPARATOR . $name);
            }
        }
        rmdir($this->directory);
    }

    private function authorization()
    {
        return new SdkAuthorization(PlatformType::$default, "sk_sbox_m73dzbpy7cf3gfd46xr4yj5xo4e");
    }

    // Request bodies

    public static function bodiesThatCannotBeEncoded()
    {
        $deep = [];
        $level = &$deep;
        for ($i = 0; $i < 513; $i++) {
            $level["a"] = [];
            $level = &$level["a"];
        }
        $level = self::MARKER;
        unset($level);

        $object = new \stdClass();
        $object->reference = self::MARKER . "\xB1";

        return [
            "invalid UTF-8" => [["amount" => 100, "reference" => self::MARKER . "\xB1"]],
            "invalid UTF-8 in a nested object" => [["amount" => 100, "metadata" => $object]],
            "overlong UTF-8" => [["reference" => self::MARKER . "\xC0\xAF"]],
            "INF" => [["reference" => self::MARKER, "amount" => INF]],
            "minus INF" => [["reference" => self::MARKER, "amount" => -INF]],
            "NAN" => [["reference" => self::MARKER, "amount" => NAN]],
            "depth 513" => [$deep],
            "resource" => [["reference" => self::MARKER, "file" => fopen("php://memory", "r")]],
        ];
    }

    /**
     * @test
     * @dataProvider bodiesThatCannotBeEncoded
     */
    public function serializerRefusesABodyThatCannotBeEncoded($body)
    {
        try {
            (new JsonSerializer())->serialize($body);
            $this->fail("expected " . CheckoutArgumentException::class);
        } catch (CheckoutArgumentException $e) {
            $this->assertStringStartsWith("Request body could not be encoded as JSON", $e->getMessage());
            $this->assertStringNotContainsString(self::MARKER, $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
    }

    /**
     * @test
     * @dataProvider bodiesThatCannotBeEncoded
     */
    public function bodyThatCannotBeEncodedIsRefusedBeforeAnyRequest($body)
    {
        $e = $this->failure(function () use ($body) {
            $this->apiClient->post("payments/pay_123/refunds", $body, $this->authorization());
        });

        $this->assertSame([], $this->requests, "no request may be sent");
        $this->assertStringStartsWith(
            "Checkout\\CheckoutArgumentException: Request body could not be encoded as JSON",
            $e->getMessage()
        );
        $this->assertClean($e);
    }

    /**
     * @test
     */
    public function refundWithATextThatCannotBeEncodedIsRefusedBeforeAnyRequest()
    {
        $request = new RefundRequest();
        $request->amount = 100;
        $request->reference = self::MARKER . "\xB1";
        $client = new PaymentsClient($this->apiClient, $this->configuration);

        $e = $this->failure(function () use ($client, $request) {
            $client->refundPayment("pay_123", $request);
        });

        $this->assertSame([], $this->requests, "no request may be sent");
        $this->assertClean($e);
    }

    /**
     * @test
     */
    public function anEmptyRequestIsNotSentAsNoRequest()
    {
        $client = new PaymentsClient($this->apiClient, $this->configuration);

        $client->refundPayment("pay_123");
        $client->refundPayment("pay_123", new RefundRequest());

        $this->assertCount(2, $this->requests);
        $this->assertSame("", (string)$this->requests[0]->getBody());
        $this->assertNotSame("", (string)$this->requests[1]->getBody());
    }

    public static function bodiesThatCanBeEncoded()
    {
        return [
            "text and number" => [["amount" => 100, "reference" => "ORD-1"], '{"amount":100,"reference":"ORD-1"}'],
            "slashes kept" => [["url" => "https://a.example/b"], '{"url":"https://a.example/b"}'],
            "non-ASCII" => [["reference" => "café 文件"], '{"reference":"caf\u00e9 \u6587\u4ef6"}'],
            "float" => [["rate" => 1.5], '{"rate":1.5}'],
            "nulls dropped" => [["a" => 1, "b" => null], '{"a":1}'],
            "depth 512" => [self::nested(512), self::nestedJson(512)],
        ];
    }

    /**
     * @test
     * @dataProvider bodiesThatCanBeEncoded
     */
    public function bodyThatCanBeEncodedIsSentAsItsExactEncoding($body, string $expected)
    {
        $this->apiClient->post("payments/pay_123/refunds", $body, $this->authorization());

        $this->assertCount(1, $this->requests);
        $this->assertSame($expected, (string)$this->requests[0]->getBody());
        $this->assertSame("application/json", $this->requests[0]->getHeaderLine("Content-Type"));
    }

    public static function bodiesThatReferToThemselves()
    {
        $object = new \stdClass();
        $object->reference = self::MARKER;
        $object->self = $object;

        $array = ["reference" => self::MARKER];
        $array["self"] = &$array;

        $first = new \stdClass();
        $second = new \stdClass();
        $first->next = $second;
        $second->next = $first;

        return [
            "object" => [$object],
            "array by reference" => [$array],
            "two objects" => [["reference" => self::MARKER, "first" => $first]],
        ];
    }

    /**
     * @test
     * @dataProvider bodiesThatReferToThemselves
     */
    public function bodyThatRefersToItselfIsRefusedBeforeAnyRequest($body)
    {
        $e = $this->failure(function () use ($body) {
            $this->apiClient->post("payments/pay_123/refunds", $body, $this->authorization());
        });

        $this->assertSame([], $this->requests);
        $this->assertSame(
            "Checkout\\CheckoutArgumentException: Request body could not be encoded as JSON: "
                . "Maximum stack depth exceeded",
            $e->getMessage()
        );
        $this->assertClean($e);
    }

    /**
     * Guard, unchanged behaviour: a multipart-shaped array given as a JSON body is refused by the HTTP
     * client before any request. Guzzle 7.11 and later also report an array "body" as deprecated, hence the
     * legacy group: that notice is expected here and must not fail the run.
     *
     * @test
     * @group legacy
     */
    public function multipartShapedArrayIsNeverSent()
    {
        $body = [["name" => "file", "contents" => self::MARKER, "filename" => "a\"b"]];

        $e = $this->failure(function () use ($body) {
            $this->apiClient->post("files", $body, $this->authorization());
        });

        $this->assertSame([], $this->requests);
        $this->assertClean($e);
    }

    // File uploads

    public static function fileNamesThatCannotBeSent()
    {
        return [
            "double quote" => ["ev" . self::MARKER . "\".pdf"],
            "backslash" => ["ev" . self::MARKER . "\\.pdf"],
            "CR LF" => ["ev" . self::MARKER . "\r\n.pdf"],
            "LF" => ["ev" . self::MARKER . "\n.pdf"],
            "CR" => ["ev" . self::MARKER . "\r.pdf"],
            "tab" => ["ev" . self::MARKER . "\t.pdf"],
            "DEL" => ["ev" . self::MARKER . "\x7F.pdf"],
            "escape" => ["ev" . self::MARKER . "\x1B.pdf"],
            "NEL" => ["ev" . self::MARKER . "\u{0085}.pdf"],
            "line separator" => ["ev" . self::MARKER . "\u{2028}.pdf"],
            "paragraph separator" => ["ev" . self::MARKER . "\u{2029}.pdf"],
            "right-to-left override" => ["ev" . self::MARKER . "\u{202E}.pdf"],
            "left-to-right mark" => ["ev" . self::MARKER . "\u{200E}.pdf"],
            "right-to-left mark" => ["ev" . self::MARKER . "\u{200F}.pdf"],
            "left-to-right embedding" => ["ev" . self::MARKER . "\u{202A}.pdf"],
            "pop directional isolate" => ["ev" . self::MARKER . "\u{2069}.pdf"],
            "right-to-left isolate" => ["ev" . self::MARKER . "\u{2067}.pdf"],
            "Arabic letter mark" => ["ev" . self::MARKER . "\u{061C}.pdf"],
            "invalid UTF-8" => ["ev" . self::MARKER . "\xB1.pdf"],
        ];
    }

    /**
     * @test
     * @dataProvider fileNamesThatCannotBeSent
     */
    public function fileNameThatCannotBeSentIsRefusedBeforeAnyRequest(string $name)
    {
        $request = $this->refusedFileRequest($name);

        $e = $this->failure(function () use ($request) {
            $this->apiClient->submitFile("files", $request, $this->authorization());
        });

        $this->assertSame([], $this->requests, "no request may be sent");
        $this->assertSame("Checkout\\CheckoutArgumentException: Invalid file name", $e->getMessage());
        $this->assertClean($e);
    }

    /**
     * @test
     * @dataProvider fileNamesThatCannotBeSent
     */
    public function fileNameThatCannotBeSentIsRefusedOnTheFilesApi(string $name)
    {
        $request = $this->refusedFileRequest($name);

        $e = $this->failure(function () use ($request) {
            $this->apiClient->submitFileFilesApi("files", $request, $this->authorization());
        });

        $this->assertSame([], $this->requests);
        $this->assertClean($e);
    }

    /**
     * @test
     */
    public function fileNameIsCheckedBeforeTheFileIsOpened()
    {
        $request = new FileRequest();
        $request->file = $this->directory . DIRECTORY_SEPARATOR . "missing" . self::MARKER . "\".pdf";
        $request->purpose = "dispute_evidence";

        $e = $this->failure(function () use ($request) {
            $this->apiClient->submitFile("files", $request, $this->authorization());
        });

        $this->assertSame("Checkout\\CheckoutArgumentException: Invalid file name", $e->getMessage());
        $this->assertClean($e);
    }

    public static function pathsWithoutAFileName()
    {
        return [
            "empty" => [""],
            "root" => ["/"],
        ];
    }

    /**
     * A path without a file name is refused.
     *
     * @test
     * @dataProvider pathsWithoutAFileName
     */
    public function pathWithoutAFileNameIsRefused(string $path)
    {
        $request = new FileRequest();
        $request->file = $path;
        $request->purpose = "dispute_evidence";

        $e = $this->failure(function () use ($request) {
            $this->apiClient->submitFile("files", $request, $this->authorization());
        });

        $this->assertSame([], $this->requests);
        $this->assertSame("Checkout\\CheckoutArgumentException: Invalid file name", $e->getMessage());
    }

    public static function pathsThatAreNotReadableFiles()
    {
        return [
            "current directory" => ["."],
            "parent directory" => [".."],
            "directory" => ["{dir}"],
            "directory with a trailing slash" => ["{dir}/"],
            "missing file" => ["{dir}/missing" . self::MARKER . ".pdf"],
        ];
    }

    /**
     * Nothing is sent for a path the request body cannot be read from, and PHP writes no warning that
     * names the path.
     *
     * @test
     * @dataProvider pathsThatAreNotReadableFiles
     */
    public function pathThatIsNotAReadableFileIsRefusedBeforeAnyRequest(string $path)
    {
        $request = new FileRequest();
        $request->file = str_replace("{dir}", $this->directory, $path);
        $request->purpose = "dispute_evidence";

        $e = $this->failure(function () use ($request) {
            $this->apiClient->submitFile("files", $request, $this->authorization());
        });

        $this->assertSame([], $this->requests);
        $this->assertSame("Checkout\\CheckoutArgumentException: File cannot be read", $e->getMessage());
        $this->assertClean($e);
    }

    /**
     * A path outside open_basedir is refused like any unreadable path, without a PHP warning that names it.
     *
     * open_basedir cannot be loosened once set, so the upload runs in a child PHP process.
     *
     * @test
     */
    public function pathOutsideOpenBasedirIsRefusedWithoutAWarning()
    {
        $root = dirname(__DIR__, 3);
        $script = <<<'PHP'
<?php
require $argv[1] . "/vendor/autoload.php";
$warnings = [];
set_error_handler(function ($level, $message) use (&$warnings) {
    // As PHP documents for handlers: a silenced error leaves $level out of error_reporting().
    if ((error_reporting() & $level) !== 0) {
        $warnings[] = $message;
    }
    return true;
});
$sent = 0;
$builder = new class ($sent) implements \Checkout\HttpClientBuilderInterface {
    private $sent;
    public function __construct(&$sent)
    {
        $this->sent = &$sent;
    }
    public function getClient(): \GuzzleHttp\Client
    {
        $sent = &$this->sent;
        return new \GuzzleHttp\Client(["handler" => function () use (&$sent) {
            $sent++;
            return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200, [], "{}"));
        }]);
    }
};
$credentials = new class implements \Checkout\SdkCredentialsInterface {
    public function getAuthorization($authorizationType)
    {
        return new \Checkout\SdkAuthorization(\Checkout\PlatformType::$default, "sk_sbox_m73dzbpy7cf3gfd46xr4yj5xo4e");
    }
};
$configuration = new \Checkout\CheckoutConfiguration(
    $credentials,
    \Checkout\Environment::sandbox(),
    $builder,
    new \Monolog\Logger("test")
);
$request = new \Checkout\Files\FileRequest();
$request->file = $argv[2];
$request->purpose = "dispute_evidence";
$message = null;
try {
    (new \Checkout\ApiClient($configuration))->submitFile(
        "files",
        $request,
        $credentials->getAuthorization(null)
    );
} catch (\Checkout\CheckoutApiException $e) {
    $message = $e->getMessage();
}
echo json_encode(["message" => $message, "warnings" => $warnings, "sent" => $sent]);
PHP;
        // The script goes in a file: on Windows escapeshellarg replaces double quotes with spaces.
        $scriptFile = $this->directory . DIRECTORY_SEPARATOR . "child.php";
        file_put_contents($scriptFile, $script);
        $command = escapeshellarg(PHP_BINARY)
            . " -d " . escapeshellarg("open_basedir=" . $root . PATH_SEPARATOR . sys_get_temp_dir())
            . " " . escapeshellarg($scriptFile)
            . " " . escapeshellarg($root)
            . " " . escapeshellarg(DIRECTORY_SEPARATOR . "missing" . self::MARKER . ".pdf");

        $result = json_decode((string)shell_exec($command), true);

        $this->assertIsArray($result, "child process output");
        $this->assertSame("Checkout\\CheckoutArgumentException: File cannot be read", $result["message"]);
        $this->assertSame(0, $result["sent"]);
        $this->assertSame([], $result["warnings"]);
    }

    /**
     * FilesClient reads the MIME type of the file before the upload, so the file must exist: the name
     * holds a right-to-left override, which Windows allows in a file name.
     *
     * @test
     */
    public function publicUploadMethodRefusesAFileNameThatCannotBeSent()
    {
        $request = $this->fileRequest("ev" . self::MARKER . "\u{202E}.pdf");
        $client = new FilesClient($this->apiClient, $this->configuration, AuthorizationType::$secretKeyOrOAuth);

        $e = $this->failure(function () use ($client, $request) {
            $client->uploadFile($request);
        });

        $this->assertSame([], $this->requests);
        $this->assertClean($e);
    }

    public static function fileNamesThatCanBeSent()
    {
        return [
            "plain" => ["evidence.pdf"],
            "spaces" => ["dispute evidence 1.pdf"],
            "apostrophe" => ["merchant's receipt.pdf"],
            "accents" => ["reçu-café.pdf"],
            "CJK" => ["证据文件.pdf"],
            "full-width quote" => ["\u{FF02}quoted\u{FF02}.pdf"],
            "semicolon and equals" => ["a;b=c.pdf"],
            "zero" => ["0"],
            "zero width non-joiner (Persian)" => ["\u{0645}\u{06CC}\u{200C}\u{062E}\u{0648}\u{0627}\u{0645}.pdf"],
            "zero width joiner (emoji)" => ["\u{1F469}\u{200D}\u{1F4BB}.pdf"],
            "zero width space" => ["a\u{200B}b.pdf"],
            "byte order mark" => ["\u{FEFF}evidence.pdf"],
        ];
    }

    /**
     * @test
     * @dataProvider fileNamesThatCanBeSent
     */
    public function fileNameThatCanBeSentIsSentUnchanged(string $name)
    {
        $request = $this->fileRequest($name);

        $this->apiClient->submitFile("files", $request, $this->authorization());

        $this->assertCount(1, $this->requests);
        $body = (string)$this->requests[0]->getBody();
        $this->assertStringContainsString(
            "Content-Disposition: form-data; name=\"file\"; filename=\"" . $name . "\"\r\n",
            $body
        );
        $this->assertStringContainsString("Content-Disposition: form-data; name=\"purpose\"\r\n", $body);
        $this->assertSame(1, substr_count($body, "name=\"purpose\""));
    }

    /**
     * @param string $name name of a file created for the test
     * @return FileRequest
     */
    private function fileRequest(string $name)
    {
        $path = $this->directory . DIRECTORY_SEPARATOR . $name;
        $this->assertNotFalse(file_put_contents($path, "%PDF-1.4"), "test file could not be created");
        $request = new FileRequest();
        $request->file = $path;
        $request->purpose = "dispute_evidence";
        return $request;
    }

    /**
     * Like fileRequest, for a name the upload must refuse. Windows does not allow some of these names
     * (double quote, control characters), so there the file is not created: the name is checked before
     * the file is opened (fileNameIsCheckedBeforeTheFileIsOpened). A backslash separates paths on Windows,
     * so that name does not apply there.
     *
     * @param string $name file name the upload must refuse
     * @return FileRequest
     */
    private function refusedFileRequest(string $name)
    {
        if (PHP_OS_FAMILY !== "Windows") {
            return $this->fileRequest($name);
        }
        if (strpos($name, "\\") !== false) {
            $this->markTestSkipped("a backslash separates paths on Windows");
        }
        $request = new FileRequest();
        $request->file = $this->directory . DIRECTORY_SEPARATOR . $name;
        $request->purpose = "dispute_evidence";
        return $request;
    }

    // Helpers

    /**
     * Runs $call and returns the CheckoutApiException it must throw.
     */
    private function failure(callable $call)
    {
        try {
            $call();
        } catch (CheckoutApiException $e) {
            return $e;
        }
        $this->fail("expected " . CheckoutApiException::class . "; requests sent: " . count($this->requests));
    }

    /**
     * The marker is in no message, previous exception, public property or log record.
     */
    private function assertClean(\Throwable $e)
    {
        $texts = [];
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $texts[] = $current->getMessage();
            $texts[] = print_r(get_object_vars($current), true);
        }
        foreach ($this->logs->getRecords() as $record) {
            $texts[] = print_r($record, true);
        }
        foreach ($texts as $text) {
            $this->assertStringNotContainsString(self::MARKER, $text);
        }
    }

    /**
     * @param int $levels nested arrays below the top-level one
     */
    private static function nested(int $levels)
    {
        $value = ["a" => 1];
        for ($i = 0; $i < $levels - 1; $i++) {
            $value = ["a" => $value];
        }
        return $value;
    }

    private static function nestedJson(int $levels)
    {
        return str_repeat('{"a":', $levels) . "1" . str_repeat("}", $levels);
    }
}
