<?php

namespace Tests\Support;

/**
 * A small JSON Schema checker for contract tests (draft 2020-12 subset: $ref to #/$defs, type, enum, required,
 * properties, additionalProperties=false, items, minItems, maxItems, minimum, maximum, minLength, pattern).
 * Data is the json_decode(..., true) form: objects and arrays are both PHP arrays; lists are arrays with list keys.
 */
final class JsonSchema
{
    /**
     * @param  array<string, mixed>  $schema
     * @return list<string> error messages ("path: problem"); empty when valid
     */
    public static function errors(mixed $data, array $schema): array
    {
        return self::check($data, $schema, $schema, '$');
    }

    /**
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $root
     * @return list<string>
     */
    private static function check(mixed $data, array $schema, array $root, string $path): array
    {
        if (isset($schema['$ref'])) {
            return self::check($data, self::resolve($schema['$ref'], $root), $root, $path);
        }

        $errors = [];

        if (isset($schema['type']) && ! self::typeMatches($data, (array) $schema['type'])) {
            return ["$path: expected ".implode('|', (array) $schema['type']).', got '.get_debug_type($data)];
        }
        if (isset($schema['enum']) && ! in_array($data, $schema['enum'], true)) {
            $errors[] = "$path: not one of ".json_encode($schema['enum']);
        }

        if (is_string($data)) {
            if (isset($schema['minLength']) && mb_strlen($data) < $schema['minLength']) {
                $errors[] = "$path: shorter than {$schema['minLength']}";
            }
            if (isset($schema['pattern']) && preg_match('/'.str_replace('/', '\/', $schema['pattern']).'/', $data) !== 1) {
                $errors[] = "$path: does not match {$schema['pattern']}";
            }
        }

        if ((is_int($data) || is_float($data))) {
            if (isset($schema['minimum']) && $data < $schema['minimum']) {
                $errors[] = "$path: below minimum {$schema['minimum']}";
            }
            if (isset($schema['maximum']) && $data > $schema['maximum']) {
                $errors[] = "$path: above maximum {$schema['maximum']}";
            }
        }

        if (is_array($data) && array_is_list($data) && ($data !== [] || ($schema['type'] ?? null) === 'array')) {
            if (isset($schema['minItems']) && count($data) < $schema['minItems']) {
                $errors[] = "$path: fewer than {$schema['minItems']} items";
            }
            if (isset($schema['maxItems']) && count($data) > $schema['maxItems']) {
                $errors[] = "$path: more than {$schema['maxItems']} items";
            }
            foreach ($data as $i => $item) {
                if (isset($schema['items'])) {
                    $errors = array_merge($errors, self::check($item, $schema['items'], $root, "{$path}[$i]"));
                }
            }
        } elseif (is_array($data)) {
            foreach ($schema['required'] ?? [] as $key) {
                if (! array_key_exists($key, $data)) {
                    $errors[] = "$path: missing required '$key'";
                }
            }
            foreach ($data as $key => $value) {
                if (isset($schema['properties'][$key])) {
                    $errors = array_merge($errors, self::check($value, $schema['properties'][$key], $root, "$path.$key"));
                } elseif (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = "$path: unexpected property '$key'";
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $root
     * @return array<string, mixed>
     */
    private static function resolve(string $ref, array $root): array
    {
        $node = $root;
        foreach (explode('/', ltrim($ref, '#/')) as $part) {
            $node = $node[$part] ?? throw new \InvalidArgumentException("Unresolvable \$ref $ref");
        }

        return $node;
    }

    /** @param  list<string>  $types */
    private static function typeMatches(mixed $data, array $types): bool
    {
        foreach ($types as $type) {
            $ok = match ($type) {
                'object' => is_array($data) && ($data === [] || ! array_is_list($data)),
                'array' => is_array($data) && array_is_list($data),
                'string' => is_string($data),
                'integer' => is_int($data) || (is_float($data) && floor($data) === $data && abs($data) < 1e15),
                'number' => is_int($data) || is_float($data),
                'boolean' => is_bool($data),
                'null' => $data === null,
                default => false,
            };
            if ($ok) {
                return true;
            }
        }

        return false;
    }
}
