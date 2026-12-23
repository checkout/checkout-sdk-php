<?php

namespace Checkout\Tests;

use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

/**
 * The lib/ classes that hold payment data, read from the declared and documented types of their
 * public properties, and the method parameters that take one of them. Used by ErrorHandlingTest.
 */
final class PaymentDataTypes
{
    /**
     * Fields that hold payment data: card number, security code, PIN, card-present data,
     * cryptograms, payment and wallet tokens and their payloads, payment session data, one-time
     * passwords, bank account numbers, IBAN and BBAN.
     */
    const PAYMENT_FIELDS = '/^(number|cvv|cvc|pin|track|track2|emv|cryptogram|token|card_token|cvv_token|token_data'
        . '|signed_message|signedMessage|session_data|authorization_token|otp|otp_value|account_number|iban'
        . '|account_iban|bban)$/';

    /**
     * Field names that look like payment data; each one is in PAYMENT_FIELDS or NOT_PAYMENT_FIELDS,
     * so a new name is classified, not missed.
     */
    const PAYMENT_LIKE_NAMES = '/(^|_)(iban|bban|cvv\d?|cvc\d?|pan|fpan|dpan|pin|otp|emv|track\d*|cryptogram|token|cavv'
        . '|xid|eci)(_|$)|iban$|card_?number|account_?number|security_?code|authentication_?value'
        . '|payment_?data|pin_?block|session_?data|signed|[a-z](Token|Cvv|Cvc|Pin|Pan|Iban|Bban)$/i';

    /**
     * Field names that look like payment data but are not: flags, result codes, an algorithm name,
     * option objects, page tokens, token types, the Klarna widget token, an event filter id and
     * 3-D Secure result codes and transaction ids.
     */
    const NOT_PAYMENT_FIELDS = [
        "card_number_type", "client_token", "cryptogram_algorithm", "cvv_result", "eci", "eci_value",
        "network_token", "pagination_token", "pan_preference", "provision_network_token",
        "request_cryptogram", "return_encrypted_cvv", "token_type", "track_id", "xid",
    ];

    /**
     * Fields whose name is a payment field but that hold phone, ticket or identity document numbers.
     */
    const NOT_PAYMENT_DATA = [
        "Checkout\\Common\\Phone::number",
        "Checkout\\Accounts\\AccountPhone::number",
        "Checkout\\Identities\\Entities\\PhoneNumber::number",
        "Checkout\\Payments\\AccommodationPhone::number",
        "Checkout\\Payments\\Ticket::number",
        "Checkout\\Payments\\Contexts\\PaymentContextsTicket::number",
        "Checkout\\Common\\AccountHolderIdentification::number",
        "Checkout\\Payments\\Setups\\Common\\PaymentMethods\\Ach\\AchAccountHolderIdentification::number",
    ];

    /**
     * Public properties without a type: plain text fields. Constant holders (every untyped
     * property has a string default) are accepted by class.
     */
    const UNTYPED_PROPERTIES = [
        "Checkout\\Payments\\Aggregator::sub_merchant_id",
        "Checkout\\Payments\\Aggregator::sub_merchant_name",
        "Checkout\\Payments\\Aggregator::sub_merchant_legal_name",
        "Checkout\\Payments\\Aggregator::sub_merchant_street",
        "Checkout\\Payments\\Aggregator::sub_merchant_city",
        "Checkout\\Payments\\Aggregator::sub_merchant_country",
        "Checkout\\Payments\\Aggregator::sub_merchant_postal_code",
        "Checkout\\Payments\\Aggregator::sub_merchant_state",
        "Checkout\\Payments\\Aggregator::sub_merchant_email",
        "Checkout\\Payments\\Aggregator::sub_merchant_phone",
        "Checkout\\Payments\\Aggregator::sub_merchant_industry_code",
        "Checkout\\Sessions\\SessionSecretSdkCredentials::secret",
        "Checkout\\Accounts\\AccountPhone::number",
    ];

    /**
     * Public properties typed only as object or mixed: caller-defined values, not SDK types.
     */
    const LOOSE_PROPERTIES = [
        "Checkout\\Payments\\ReversePaymentRequest::metadata",
        "Checkout\\Accounts\\EntityRequirementUpdateRequest::value",
        "Checkout\\ComplianceRequests\\Entities\\ComplianceRespondedField::value",
    ];

    /**
     * Property types that name a class that does not exist; read as untyped.
     */
    const UNRESOLVED_TYPES = [
        "Checkout\\Apm\\Previous\\Klarna\\Klarna::shipping_info",
    ];

    /**
     * @return array class name => why it holds payment data: the field it declares, the payment
     *     field whose type it is, the class it holds, or a subclass that does (abstract source and
     *     destination types)
     */
    public static function carriers()
    {
        return self::carrierGraph()["reasons"];
    }

    /**
     * @return array "Class::method $parameter" => [Class::method, parameter] for every parameter of
     *     a lib/ method whose declared or documented type holds payment data
     */
    public static function parameters()
    {
        static $parameters = null;
        if ($parameters !== null) {
            return $parameters;
        }
        $carriers = self::carriers();
        $parameters = [];
        foreach (self::libraryClasses() as $class) {
            foreach ($class->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    $types = array_merge(self::documentedTypes($method, $parameter), self::namedTypes($parameter));
                    foreach ($types as $type) {
                        if (isset($carriers[$type])) {
                            $id = $class->getName() . "::" . $method->getName();
                            $parameters[$id . " $" . $parameter->getName()] = [$id, $parameter->getName()];
                            break;
                        }
                    }
                }
            }
        }
        return $parameters;
    }

    /**
     * @param string $class a class that holds payment data
     * @param string $value the text written in every payment data field
     * @param array $path classes being built, to stop on a type that holds itself
     * @return object an instance of $class (or of a subclass that holds payment data, for an
     *     abstract type) with $value in every payment data field it reaches
     */
    public static function sample(string $class, string $value, array $path = [])
    {
        $carriers = self::carriers();
        $graph = self::propertyTypeGraph();
        $reflection = new ReflectionClass($class);
        if ($reflection->isAbstract() || $reflection->isInterface() || !self::reachesDirectly($class)) {
            foreach (array_keys($carriers) as $candidate) {
                if (is_subclass_of($candidate, $class) && !(new ReflectionClass($candidate))->isAbstract()
                    && self::reachesDirectly($candidate)) {
                    return self::sample($candidate, $value, $path);
                }
            }
        }
        $sample = $reflection->getConstructor() !== null
            && $reflection->getConstructor()->getNumberOfRequiredParameters() > 0
            ? $reflection->newInstanceWithoutConstructor()
            : $reflection->newInstance();
        $path[] = $class;
        foreach ($graph["properties"][$class] ?? [] as $name => $property) {
            $held = array_values(array_diff(array_intersect($property["types"], array_keys($carriers)), $path));
            if (self::isPaymentField($class, $name)) {
                $sample->$name = $value;
            } elseif (!empty($held)) {
                $nested = self::sample($held[0], $value, $path);
                $sample->$name = $property["list"] ? [$nested] : $nested;
            }
        }
        return $sample;
    }

    public static function isPaymentField(string $class, string $name)
    {
        return preg_match(self::PAYMENT_FIELDS, $name) === 1
            && !in_array($class . "::" . $name, self::NOT_PAYMENT_DATA, true);
    }

    /**
     * @return array "properties": class => property => ["types" => classes, "list" => bool] for
     *     every public instance property of lib/; "names": every property name; "unresolved":
     *     property types that name no class; "untyped": properties without a declared or documented
     *     type, outside UNTYPED_PROPERTIES and constant holders; "loose": properties typed only as
     *     object or mixed, outside LOOSE_PROPERTIES; "unclassified": names that match
     *     PAYMENT_LIKE_NAMES and neither list
     */
    public static function propertyTypeGraph()
    {
        static $graph = null;
        if ($graph !== null) {
            return $graph;
        }
        $graph = [
            "properties" => [], "names" => [], "unresolved" => [], "untyped" => [], "loose" => [],
            "unclassified" => [],
        ];
        foreach (self::libraryClasses() as $class) {
            $graph["properties"][$class->getName()] = [];
            $untyped = [];
            foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
                if ($property->isStatic()) {
                    continue;
                }
                $name = $property->getName();
                $id = $class->getName() . "::" . $name;
                $declared = $property->getDeclaringClass();
                $own = $declared->getName() === $class->getName();
                $expression = self::varType((string)$property->getDocComment());
                if ($property->hasType()) {
                    $expression = trim($expression . "|" . (string)$property->getType(), "|");
                }
                $graph["names"][$name] = $name;
                if ($own && preg_match(self::PAYMENT_LIKE_NAMES, $name) === 1
                    && preg_match(self::PAYMENT_FIELDS, $name) !== 1
                    && !in_array($name, self::NOT_PAYMENT_FIELDS, true)) {
                    $graph["unclassified"][] = $id;
                }
                if ($expression === "") {
                    // Kept, so that a payment field without a type still marks its class.
                    $graph["properties"][$class->getName()][$name] = ["types" => [], "list" => false];
                    if ($own && !in_array($id, self::UNTYPED_PROPERTIES, true)) {
                        $untyped[] = $id;
                    }
                    continue;
                }
                list($types, $unresolved) = self::resolveTypeNames($expression, $declared);
                foreach ($unresolved as $unresolvedName) {
                    if ($own && !in_array($id, self::UNRESOLVED_TYPES, true)) {
                        $graph["unresolved"][] = "$id @var $unresolvedName";
                    }
                }
                if ($own && empty($types) && preg_match('/^\??(object|mixed)(\|null)?$/i', $expression) === 1
                    && !in_array($id, self::LOOSE_PROPERTIES, true)) {
                    $graph["loose"][] = $id;
                }
                $graph["properties"][$class->getName()][$name] = [
                    "types" => $types,
                    "list" => preg_match('/\[\]|array|iterable/i', $expression) === 1,
                ];
            }
            // A constant holder: every untyped property has a string default.
            $defaults = $class->getDefaultProperties();
            $constants = array_filter($untyped, function ($id) use ($defaults) {
                return is_string($defaults[explode("::", $id)[1]] ?? null);
            });
            if (count($constants) !== count($untyped)) {
                $graph["untyped"] = array_merge($graph["untyped"], array_values(array_diff($untyped, $constants)));
            }
        }
        $graph["names"] = array_values($graph["names"]);
        return $graph;
    }

    /**
     * @return string[] "Class::method $parameter @param Name" for every @param type that names no class
     */
    public static function documentedTypeProblems()
    {
        $problems = [];
        foreach (self::libraryClasses() as $class) {
            foreach ($class->getMethods() as $method) {
                if ($method->getDeclaringClass()->getName() !== $class->getName()) {
                    continue;
                }
                foreach ($method->getParameters() as $parameter) {
                    foreach (self::documentedTypes($method, $parameter, true) as $name) {
                        $problems[] = $class->getName() . "::" . $method->getName() . " $" . $parameter->getName()
                            . " @param " . $name;
                    }
                }
            }
        }
        return $problems;
    }

    /**
     * @param bool $unresolved true to return the names that resolve to no class instead
     * @return string[] the classes a method's @param tag gives for $parameter
     */
    public static function documentedTypes(
        ReflectionMethod $method,
        ReflectionParameter $parameter,
        bool $unresolved = false
    ) {
        $pattern = '/@param\s+((?:[^\s$<]|<[^>]*>)+(?:\s+of\s+[\w\\\\]+)?)\s+(?:\.\.\.)?\$'
            . preg_quote($parameter->getName(), '/') . '\b/';
        if (preg_match($pattern, (string)$method->getDocComment(), $param) !== 1) {
            return [];
        }
        $names = self::resolveTypeNames(self::paramType($param[1]), $method->getDeclaringClass());
        return $names[$unresolved ? 1 : 0];
    }

    /**
     * @return string[] the names of a parameter's declared type, each member of a union included
     */
    public static function namedTypes(ReflectionParameter $parameter)
    {
        $type = $parameter->getType();
        $members = $type === null ? [] : (method_exists($type, "getTypes") ? $type->getTypes() : [$type]);
        $names = [];
        foreach ($members as $member) {
            if (method_exists($member, "getName")) {
                $names[] = $member->getName();
            }
        }
        return $names;
    }

    /**
     * @return ReflectionClass[] every class, interface, trait and enum declared in lib/
     */
    public static function libraryClasses()
    {
        static $classes = null;
        if ($classes !== null) {
            return $classes;
        }
        $root = realpath(__DIR__ . "/../../../lib");
        $classes = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if ($file->getExtension() !== "php") {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            if (!preg_match('/^namespace\s+([^;]+);/m', $source, $namespace)
                || !preg_match(
                    '/^(?:(?:abstract|final|readonly)\s+)*(?:class|interface|trait|enum)\s+(\w+)/m',
                    $source,
                    $class
                )) {
                continue;
            }
            $classes[] = new ReflectionClass($namespace[1] . "\\" . $class[1]);
        }
        return $classes;
    }

    /**
     * @return array "reasons": class => why it holds payment data; "throughSubclass": class => true
     *     for the classes that hold it only through a subclass
     */
    private static function carrierGraph()
    {
        static $carriers = null;
        if ($carriers !== null) {
            return $carriers;
        }
        $graph = self::propertyTypeGraph();
        $reasons = [];
        $throughSubclass = [];
        foreach ($graph["properties"] as $class => $properties) {
            foreach ($properties as $name => $property) {
                if (self::isPaymentField($class, $name)) {
                    $reasons[$class] = $reasons[$class] ?? "field $name";
                    foreach ($property["types"] as $payload) {
                        $reasons[$payload] = $reasons[$payload] ?? "type of $class::$name";
                    }
                }
            }
        }
        do {
            $added = false;
            foreach ($graph["properties"] as $class => $properties) {
                if (isset($reasons[$class])) {
                    continue;
                }
                foreach ($properties as $name => $property) {
                    foreach ($property["types"] as $type) {
                        if (isset($reasons[$type])) {
                            $reasons[$class] = "holds $type in $name";
                            $added = true;
                            continue 3;
                        }
                    }
                }
                foreach (array_keys($reasons) as $carrier) {
                    if (is_subclass_of($carrier, $class)) {
                        $reasons[$class] = "subclass $carrier";
                        $throughSubclass[$class] = true;
                        $added = true;
                        continue 2;
                    }
                }
            }
        } while ($added);
        ksort($reasons);
        $carriers = ["reasons" => $reasons, "throughSubclass" => $throughSubclass];
        return $carriers;
    }

    /**
     * @return bool true when $class declares a payment data field or holds a class that does,
     *     without going through a subclass
     */
    private static function reachesDirectly(string $class)
    {
        $carriers = self::carrierGraph();
        return isset($carriers["reasons"][$class]) && !isset($carriers["throughSubclass"][$class]);
    }

    /**
     * @return string the type expression of the first @var tag of $docComment, or "" when there is none
     */
    private static function varType(string $docComment)
    {
        $at = strpos($docComment, "@var");
        return $at === false ? "" : self::leadingType(ltrim(substr($docComment, $at + strlen("@var"))));
    }

    /**
     * @param string $text the text after a @param tag
     * @return string its type expression, or "" when the tag starts with the parameter name
     */
    private static function paramType(string $text)
    {
        return self::leadingType(ltrim($text));
    }

    /**
     * @return string the type expression $text starts with, with generics (array<string, X>) and
     *     "array of X" read as one type, or "" when it starts with a variable
     */
    private static function leadingType(string $text)
    {
        $depth = 0;
        $length = 0;
        while ($length < strlen($text)) {
            $char = $text[$length];
            if ($char === "<" || $char === "(" || $char === "{") {
                $depth++;
            } elseif ($char === ">" || $char === ")" || $char === "}") {
                $depth--;
            } elseif ($depth === 0 && ctype_space($char)) {
                break;
            }
            $length++;
        }
        $expression = substr($text, 0, $length);
        if ($expression === "" || $expression[0] === "$") {
            return "";
        }
        if (preg_match('/^\s+of\s+([\w\\\\]+)/', substr($text, $length), $element) === 1) {
            $expression .= "|" . $element[1] . "[]";
        }
        return $expression;
    }

    /**
     * Resolves the class names of a type expression (unions, nullable, arrays and generics
     * included) the way PHP resolves them in the file: imports, then the namespace. A name that
     * does not resolve that way is read as a reader would: a name starting with Checkout\\ as a
     * full name, otherwise every lib/ class of that short name (all of them when several share it,
     * so a wrong guess can only add classes), then a PHP built-in class of that name.
     *
     * @return array [resolved class names, names that resolve to no class]
     */
    private static function resolveTypeNames(string $expression, ReflectionClass $context)
    {
        static $imports = [];
        $file = $context->getFileName();
        if (!isset($imports[$file])) {
            preg_match_all('/^use\s+([\w\\\\]+)(?:\s+as\s+(\w+))?;/m', file_get_contents($file), $uses, PREG_SET_ORDER);
            $imports[$file] = [];
            foreach ($uses as $use) {
                $parts = explode("\\", $use[1]);
                $imports[$file][strtolower($use[2] ?? end($parts))] = $use[1];
            }
        }
        // "strings" is in lib/ docblocks ("array of strings").
        $builtin = '/^(string|int|integer|float|double|bool|boolean|array|mixed|null|object|callable|iterable'
            . '|resource|true|false|self|static|void|list|strings)$/i';
        $resolved = [];
        $unresolved = [];
        preg_match_all('/\\\\?[A-Za-z_][\w\\\\]*/', $expression, $names);
        foreach ($names[0] as $name) {
            if (preg_match($builtin, $name) === 1) {
                continue;
            }
            if ($name[0] === "\\") {
                $class = substr($name, 1);
            } else {
                $first = explode("\\", $name)[0];
                $class = isset($imports[$file][strtolower($first)])
                    ? $imports[$file][strtolower($first)] . substr($name, strlen($first))
                    : $context->getNamespaceName() . "\\" . $name;
            }
            if (class_exists($class) || interface_exists($class)) {
                $resolved[] = (new ReflectionClass($class))->getName();
                continue;
            }
            $shortName = strtolower(ltrim(strrchr("\\" . $name, "\\"), "\\"));
            $byShortName = self::libraryClassesByShortName()[$shortName] ?? [];
            if (strpos($name, "Checkout\\") === 0 && class_exists($name)) {
                $resolved[] = (new ReflectionClass($name))->getName();
            } elseif (strpos($name, "\\") === false && !empty($byShortName)) {
                $resolved = array_merge($resolved, $byShortName);
            } elseif (strpos($name, "\\") === false && class_exists($name)
                && (new ReflectionClass($name))->isInternal()) {
                // A PHP class such as DateTime named without its import.
                $resolved[] = $name;
            } else {
                $unresolved[] = $name;
            }
        }
        return [$resolved, $unresolved];
    }

    /**
     * @return array lower-case short class name => the lib/ classes with that name
     */
    private static function libraryClassesByShortName()
    {
        static $classes = null;
        if ($classes === null) {
            $classes = [];
            foreach (self::libraryClasses() as $class) {
                $classes[strtolower($class->getShortName())][] = $class->getName();
            }
        }
        return $classes;
    }
}
