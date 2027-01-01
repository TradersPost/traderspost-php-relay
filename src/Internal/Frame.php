<?php

declare(strict_types=1);

namespace TradersPost\Relay\Internal;

/**
 * A message of the stream, as an object, so that what this server does not know goes on as it came.
 *
 * @internal
 */
final class Frame
{
    public static function encode(\stdClass $frame): string
    {
        return json_encode($frame, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function string(\stdClass $frame, string $name): string
    {
        $value = $frame->{$name} ?? null;

        return is_string($value) ? $value : '';
    }

    public static function time(float $at): string
    {
        return gmdate('Y-m-d\TH:i:s', (int) $at) . sprintf('.%03dZ', (int) (fmod($at, 1) * 1000));
    }
}
