<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Policy;

use stdClass;

/** Fills `{/json/pointer}` placeholders of a `describe` sentence from validated input. */
final class DescribeTemplate
{
    private const MAX_VALUE_LENGTH = 200;

    public function fill(string $template, stdClass $input): string
    {
        return (string) preg_replace_callback(
            '~\{(/[^{}]*)\}~',
            fn (array $match): string => $this->text($input, $match[1]),
            $template,
        );
    }

    private function text(stdClass $input, string $pointer): string
    {
        $value = $input;

        foreach (explode('/', substr($pointer, 1)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);

            if ($value instanceof stdClass && property_exists($value, $segment)) {
                $value = $value->{$segment};
            } elseif (is_array($value) && array_key_exists($segment, $value)) {
                $value = $value[$segment];
            } else {
                return '(not given)';
            }
        }

        $text = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        // Caller text is shown to a person: no line breaks or hidden direction marks.
        $text = trim((string) preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\s]+/u', ' ', $text));

        return mb_strlen($text) > self::MAX_VALUE_LENGTH ? mb_substr($text, 0, self::MAX_VALUE_LENGTH).'…' : $text;
    }
}
