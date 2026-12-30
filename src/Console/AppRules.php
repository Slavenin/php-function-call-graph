<?php

declare(strict_types=1);

namespace PhpCallGraph\Console;

use RuntimeException;

final class AppRules
{
    public static function read(mixed $value): array
    {
        $apps = self::mapping($value, 'app_rules');
        foreach ($apps as $app => &$rules) {
            $path = 'app_rules.' . $app;
            $rules = self::mapping($rules, $path, ['sender_locators', 'transitions']);
            $locators = self::mapping(array_key_exists('sender_locators', $rules) ? $rules['sender_locators'] : [], $path . '.sender_locators');
            foreach ($locators as $name => &$rule) {
                $location = $path . '.sender_locators.' . $name;
                $rule = self::mapping($rule, $location, ['bus', 'locator', 'message', 'map_argument', 'fallback_argument', 'other_messages']);
                foreach (['bus', 'locator', 'message'] as $key) {
                    self::requireString($rule[$key] ?? null, $location . '.' . $key);
                }
                $rule['message'] = ltrim($rule['message'], '\\');

                if ($rule['message'] === '' || !is_int($rule['map_argument'] ?? null) || $rule['map_argument'] < 0
                    || (array_key_exists('fallback_argument', $rule)
                        && (!is_int($rule['fallback_argument']) || $rule['fallback_argument'] < 0
                            || $rule['fallback_argument'] === $rule['map_argument']))
                    || (array_key_exists('other_messages', $rule) && $rule['other_messages'] !== 'continue')) {
                    throw new RuntimeException('Invalid sender locator rule ' . $location . '.');
                }
            }
            unset($rule);
            $transitions = array_key_exists('transitions', $rules) ? $rules['transitions'] : [];

            if (!is_array($transitions) || !array_is_list($transitions)) {
                throw new RuntimeException('Expected a list in ' . $path . '.transitions.');
            }
            $routes = [];
            foreach ($transitions as $index => &$rule) {
                $location = $path . '.transitions.' . $index;
                $rule = self::mapping($rule, $location, ['from', 'to', 'route', 'queue', 'event', 'dispatcher', 'sender', 'key']);
                foreach (['from', 'to', 'route', ...array_keys($rule)] as $key) {
                    self::requireString($rule[$key] ?? null, $location . '.' . $key);
                }
                foreach (['from', 'to'] as $key) {
                    $rule[$key] = ltrim($rule[$key], '\\');

                    if ($rule[$key] === '') {
                        throw new RuntimeException('Expected an indexed method or function in ' . $location . '.' . $key . '.');
                    }
                }

                if (isset($rule['sender']) !== isset($rule['key'])
                    || (isset($rule['sender']) && (!isset($locators[$rule['sender']]) || isset($rule['queue'])))
                    || (isset($rule['dispatcher']) && !isset($rule['event']))) {
                    throw new RuntimeException('Invalid selector in ' . $location . '.');
                }
                $event = $rule['event'] ?? '';
                $route = $rule['route'];

                if (isset($routes[$route]) && $routes[$route] !== $event) {
                    throw new RuntimeException('A route must identify one event in ' . $location . '.');
                }
                $routes[$route] = $event;
            }
            unset($rule);
            $rules = ['sender_locators' => $locators, 'transitions' => $transitions];
        }
        unset($rules);

        return $apps;
    }

    private static function mapping(mixed $value, string $path, ?array $keys = null): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('Expected a mapping in ' . $path . '.');
        }
        foreach ($value as $key => $_) {
            if (!is_string($key) || ($keys !== null && !in_array($key, $keys, true))) {
                throw new RuntimeException('Unknown field in ' . $path . '.');
            }
        }

        return $value;
    }

    private static function requireString(mixed $value, string $path): void
    {
        if (!is_string($value) || trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            throw new RuntimeException('Expected a non-empty string in ' . $path . '.');
        }
    }
}
