<?php

declare(strict_types=1);

namespace Verti\Seismo\Telemetry;

final class RedisCommandLabel
{
    private const int MAX_KEY_LENGTH = 200;

    /** Commands whose first argument is a secret or a server setting, not a key. */
    private const array WITHOUT_KEY = ['auth', 'hello', 'config', 'script', 'client', 'acl', 'migrate'];

    /**
     * Only the command and its key: the values hold tokens and player data.
     *
     * @param  array<int|string, mixed>  $parameters
     */
    public static function make(string $connection, string $command, array $parameters): string
    {
        $command = strtolower($command);
        $key = in_array($command, self::WITHOUT_KEY, true) ? null : self::key($command, array_values($parameters));
        $label = $key === null ? $command : $command.' '.$key;

        return $connection !== '' ? $connection.' · '.$label : $label;
    }

    /**
     * @param  list<mixed>  $parameters
     */
    private static function key(string $command, array $parameters): ?string
    {
        // Laravel passes eval and evalsha as (script, [keys..., args...], numberOfKeys).
        if ($command === 'eval' || $command === 'evalsha') {
            $arguments = is_array($parameters[1] ?? null) ? array_values($parameters[1]) : [];
            $keys = array_slice($arguments, 0, max(0, (int) ($parameters[2] ?? 0)));

            return self::describe($keys);
        }

        $first = $parameters[0] ?? null;

        return self::describe(is_array($first) ? array_values($first) : [$first]);
    }

    /**
     * @param  list<mixed>  $keys
     */
    private static function describe(array $keys): ?string
    {
        $first = $keys[0] ?? null;

        if (! is_string($first) && ! is_int($first)) {
            return null;
        }

        $key = mb_strimwidth((string) $first, 0, self::MAX_KEY_LENGTH, '…');

        return count($keys) > 1 ? $key.' (+'.(count($keys) - 1).')' : $key;
    }
}
