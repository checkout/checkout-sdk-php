<?php

namespace Checkout;

use Checkout\Common\DateOnly;
use Checkout\Common\EmptyAsObject;
use DateTime;
use ReflectionClass;

class JsonSerializer
{

    /**
     * Deepest nesting json_encode accepts by default. Normalizing stops at the same depth, so a body
     * that refers to itself is refused with the same error as one nested too deep.
     */
    private const MAX_DEPTH = 512;

    /**
     * Start of the message of every encoding failure; the reason follows, never a value of the body.
     */
    private const ENCODING_FAILED = "Request body could not be encoded as JSON: ";

    const KEYS_TRANSFORMATIONS = array(
        "three_ds" => "3ds",
        "if_match" => "if-match"
    );

    /**
     * Per-class map of property name => whether it is annotated #[DateOnly]. Populated by
     * reflection on first use of each class.
     *
     * @var array<string, array<string, bool>>
     */
    private static $dateOnlyCache = array();

    /**
     * Per-class flag: whether the class or one of its parents is annotated #[EmptyAsObject].
     * Populated by reflection on first use of each class.
     *
     * @var array<string, bool>
     */
    private static $emptyAsObjectCache = array();

    /**
     * Encodes a request body as JSON.
     *
     * @param mixed $body the request: an array or an object
     * @return string the complete JSON encoding of $body
     * @throws CheckoutArgumentException when $body cannot be encoded (for example invalid UTF-8 text, INF or
     *     NAN, or nesting deeper than 512 levels); the message names the reason, never a value of $body
     */
    public function serialize(
        #[\SensitiveParameter]
        $body
    ) {
        $json = json_encode(
            is_array($body)
                ? $this->normalize($body, null, 1)
                : $this->normalizeObject($body, 1),
            JSON_UNESCAPED_SLASHES
        );
        if (!is_string($json)) {
            throw new CheckoutArgumentException(self::ENCODING_FAILED . json_last_error_msg());
        }
        return $json;
    }

    /**
     * @param array $props properties to normalize
     * @param object|null $owner the object $props came from, or null when normalizing a raw
     *                           array. Needed to resolve #[DateOnly] by reflection.
     * @param int $depth nesting level of $props, 1 for the body itself
     * @return array
     */
    private function normalize(
        #[\SensitiveParameter]
        array $props,
        #[\SensitiveParameter]
        $owner = null,
        $depth = 1
    ) {
        if ($depth > self::MAX_DEPTH) {
            throw new CheckoutArgumentException(self::ENCODING_FAILED . "Maximum stack depth exceeded");
        }
        $array = array_filter($props, function ($value) {
            return !is_null($value);
        });
        foreach ($array as $key => $value) {
            if ($value instanceof DateTime) {
                $array[$key] = $this->isDateOnly($owner, $key)
                    ? CheckoutUtils::formatDateOnly($value)
                    : CheckoutUtils::formatDate($value);
            } elseif (is_array($value)) {
                $array[$key] = $this->normalize($value, null, $depth + 1);
            } elseif (is_object($value)) {
                if (PHP_VERSION_ID >= 70100 && is_iterable($value)) {
                    $array[$key] = $this->normalize($this->iterableToArray($value), null, $depth + 1);
                } else {
                    $array[$key] = $this->normalizeObject($value, $depth + 1);
                }
            }
            $array = $this->applyKeysTransformations($array, $key);
        }
        return $array;
    }

    /**
     * Reads an iterable object into an array, keys kept, as iterator_to_array does.
     *
     * @param \Traversable $value
     * @return array
     */
    private function iterableToArray(
        #[\SensitiveParameter]
        $value
    ): array {
        $array = [];
        foreach ($value as $key => $item) {
            $array[$key] = $item;
        }
        return $array;
    }

    /**
     * Normalizes a non iterable object. An object of a class annotated #[EmptyAsObject] with nothing set
     * becomes an empty stdClass, so it is written as {} instead of [].
     *
     * @param object $value
     * @param int $depth nesting level of $value
     * @return array|\stdClass
     */
    private function normalizeObject(
        #[\SensitiveParameter]
        $value,
        $depth = 1
    ) {
        $normalized = $this->normalize(get_object_vars($value), $value, $depth);
        if (empty($normalized) && $this->isEmptyAsObject($value)) {
            return new \stdClass();
        }
        return $normalized;
    }

    /**
     * Whether the class of $value, or one of its parent classes, is annotated #[EmptyAsObject].
     *
     * Cached per class, so reflection runs once per class per process.
     *
     * @param object $value
     * @return bool
     */
    private function isEmptyAsObject(
        #[\SensitiveParameter]
        $value
    ) {
        $class = get_class($value);
        if (!isset(self::$emptyAsObjectCache[$class])) {
            $annotated = false;
            for ($reflected = new ReflectionClass($class); $reflected; $reflected = $reflected->getParentClass()) {
                if (count($reflected->getAttributes(EmptyAsObject::class)) > 0) {
                    $annotated = true;
                    break;
                }
            }
            self::$emptyAsObjectCache[$class] = $annotated;
        }
        return self::$emptyAsObjectCache[$class];
    }

    /**
     * Whether $property on $owner is annotated #[DateOnly], i.e. the swagger declares it
     * `format: date` and it must serialize as yyyy-MM-dd.
     *
     * Cached per class, so reflection runs once per class per process.
     *
     * @param object|null $owner
     * @param string $property
     * @return bool
     */
    private function isDateOnly(
        #[\SensitiveParameter]
        $owner,
        $property
    ) {
        if (!is_object($owner)) {
            return false;
        }
        $class = get_class($owner);
        if (!isset(self::$dateOnlyCache[$class])) {
            $map = array();
            foreach ((new ReflectionClass($class))->getProperties() as $reflected) {
                $map[$reflected->getName()] = count($reflected->getAttributes(DateOnly::class)) > 0;
            }
            self::$dateOnlyCache[$class] = $map;
        }
        return isset(self::$dateOnlyCache[$class][$property])
            && self::$dateOnlyCache[$class][$property];
    }

    /**
     * Renames $key in $arr to its wire name in KEYS_TRANSFORMATIONS, if it has one.
     *
     * @param array $arr
     * @param int|string $key
     * @return array
     */
    private function applyKeysTransformations(
        #[\SensitiveParameter]
        array $arr,
        $key
    ) {
        foreach (self::KEYS_TRANSFORMATIONS as $originalKey => $modifiedKey) {
            if ($key == $originalKey && array_key_exists($originalKey, $arr)) {
                $keys = array_keys($arr);
                $keys[array_search($originalKey, $keys)] = $modifiedKey;
                $arr = array_combine($keys, $arr);
            }
        }
        return $arr;
    }

    /**
     * @param mixed $object
     * @return mixed
     */
    public function deserialize($object)
    {
        return json_decode($object, true);
    }

}
