<?php

namespace servd\AssetStorage\StaticCache;

use craft\helpers\App;

class Env
{
    /**
     * Whether an environment variable is set to true. App::env() turns "true" and "false" into booleans,
     * so it's never compared with the string 'true'
     */
    public static function flag(string $name): bool
    {
        return filter_var(App::env($name), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * An environment variable as the string it was set to. App::env() turns some strings into numbers
     */
    public static function string(string $name): ?string
    {
        $value = App::env($name);
        if (is_bool($value) || $value === null) {
            return null;
        }
        return is_scalar($value) ? (string)$value : null;
    }
}
