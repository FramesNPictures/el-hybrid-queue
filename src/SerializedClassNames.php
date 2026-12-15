<?php

namespace FNP\ElHybridQueue;

use Closure;
use UnexpectedValueException;

/**
 * Renames the classes in a serialized string without unserializing it, so that no
 * models are loaded and the classes do not need to exist.
 *
 * Follows the serialization format instead of searching for the names, because
 * strings carry their length and job data may contain text that looks like a name.
 */
class SerializedClassNames
{
    private int $offset = 0;

    /**
     * @param  Closure(string): string  $rename
     */
    private function __construct(private string $input, private Closure $rename) {}

    /**
     * @param  Closure(string): string  $rename  Receives a class name and returns the new one
     */
    public static function rename(string $serialized, Closure $rename): string
    {
        $parser = new self($serialized, $rename);
        $output = $parser->value();

        if ($parser->offset !== strlen($serialized)) {
            throw new UnexpectedValueException('Unexpected data after the serialized value.');
        }

        return $output;
    }

    /**
     * @param  bool  $chained  Whether strings in this value are serialized jobs themselves
     */
    private function value(bool $chained = false): string
    {
        return match ($this->input[$this->offset] ?? '') {
            's' => $this->string($chained),
            'a' => $this->match('/\Ga:(\d+):\{/', $count) . $this->entries((int) $count, $chained) . $this->match('/\G\}/'),
            'O' => $this->object(),
            'C' => $this->customObject(),
            'E' => $this->match('/\GE:\d+:"[^"]+";/'),
            default => $this->match('/\G(?:N|[bidrR]:[^;]+);/'),
        };
    }

    private function string(bool $chained): string
    {
        $value = $this->readString();

        if ($chained && str_starts_with($value, 'O:')) {
            $value = self::rename($value, $this->rename);
        }

        return $this->writeString($value);
    }

    private function object(): string
    {
        $this->match('/\GO:\d+:"([^"]+)":/', $class);
        $head = $this->match('/\G(\d+):\{/', $count);

        return $this->className('O', $class) . $head . $this->entries((int) $count, object: true) . $this->match('/\G\}/');
    }

    /**
     * Objects using the old Serializable interface have a free-form body.
     */
    private function customObject(): string
    {
        $this->match('/\GC:\d+:"([^"]+)":/', $class);
        $head = $this->match('/\G(\d+):\{/', $length);

        return $this->className('C', $class) . $head . $this->read((int) $length) . $this->match('/\G\}/');
    }

    private function entries(int $count, bool $chained = false, bool $object = false): string
    {
        $output = '';

        while ($count-- > 0) {
            if ( ! $object || $this->input[$this->offset] !== 's') {
                $output .= $this->value() . $this->value($chained);

                continue;
            }

            $key = $this->readString();

            $output .= $this->writeString($this->propertyName($key)) . $this->value($key === 'chained');
        }

        return $output;
    }

    /**
     * The names of private properties include their class: "\0Class\0property".
     */
    private function propertyName(string $name): string
    {
        return preg_replace_callback(
            '/^\0([^*\0][^\0]*)\0/',
            fn (array $match): string => "\0" . ($this->rename)($match[1]) . "\0",
            $name,
        );
    }

    private function className(string $type, string $class): string
    {
        $class = ($this->rename)($class);

        return $type . ':' . strlen($class) . ':"' . $class . '":';
    }

    private function readString(): string
    {
        $this->match('/\Gs:(\d+):"/', $length);
        $value = $this->read((int) $length);
        $this->match('/\G";/');

        return $value;
    }

    private function writeString(string $value): string
    {
        return 's:' . strlen($value) . ':"' . $value . '";';
    }

    private function read(int $length): string
    {
        $value = substr($this->input, $this->offset, $length);
        $this->offset += $length;

        return $value;
    }

    private function match(string $pattern, ?string &$capture = null): string
    {
        if ( ! preg_match($pattern, $this->input, $match, 0, $this->offset)) {
            throw new UnexpectedValueException("Invalid serialized data at offset {$this->offset}.");
        }

        $this->offset += strlen($match[0]);
        $capture = $match[1] ?? null;

        return $match[0];
    }
}
