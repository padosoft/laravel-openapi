<?php

declare(strict_types=1);

namespace Padosoft\OpenApi\Events\StructuredFields;

/**
 * Parser for Structured Field Values, following the algorithms of RFC 9651 section 4.2
 * (which includes all of RFC 8941).
 */
final class Parser
{
    private int $at = 0;

    private readonly int $length;

    private function __construct(private readonly string $input)
    {
        $this->length = strlen($input);
    }

    /**
     * @return array<string, Item|InnerList>
     *
     * @throws MalformedField
     */
    public static function dictionary(string $input): array
    {
        $parser = self::start($input);
        $members = [];

        while (! $parser->done()) {
            $key = $parser->key();

            if ($parser->peek() === '=') {
                $parser->at++;
                $members[$key] = $parser->itemOrInnerList();
            } else {
                $members[$key] = new Item(true, $parser->parameters());
            }

            $parser->separator();
        }

        return $members;
    }

    /**
     * @return list<Item|InnerList>
     *
     * @throws MalformedField
     */
    public static function list(string $input): array
    {
        $parser = self::start($input);
        $members = [];

        while (! $parser->done()) {
            $members[] = $parser->itemOrInnerList();
            $parser->separator();
        }

        return $members;
    }

    /** @throws MalformedField */
    public static function item(string $input): Item
    {
        $parser = self::start($input);
        $item = $parser->parseItem();
        $parser->skip(' ');

        if (! $parser->done()) {
            throw new MalformedField('Unexpected characters after the item.');
        }

        return $item;
    }

    private static function start(string $input): self
    {
        if (preg_match('/[^\x00-\x7f]/', $input) === 1) {
            throw new MalformedField('The field is not ASCII.');
        }

        $parser = new self(rtrim($input, ' '));
        $parser->skip(' ');

        return $parser;
    }

    private function done(): bool
    {
        return $this->at >= $this->length;
    }

    private function peek(): string
    {
        return $this->at < $this->length ? $this->input[$this->at] : '';
    }

    private function skip(string $characters): void
    {
        $this->at += strspn($this->input, $characters, $this->at);
    }

    private function take(string $pattern): ?string
    {
        if (preg_match($pattern, $this->input, $match, 0, $this->at) !== 1) {
            return null;
        }

        $this->at += strlen($match[0]);

        return $match[0];
    }

    private function separator(): void
    {
        $this->skip(" \t");

        if ($this->done()) {
            return;
        }

        if ($this->peek() !== ',') {
            throw new MalformedField('A comma was expected.');
        }

        $this->at++;
        $this->skip(" \t");

        if ($this->done()) {
            throw new MalformedField('Trailing comma.');
        }
    }

    private function itemOrInnerList(): Item|InnerList
    {
        return $this->peek() === '(' ? $this->innerList() : $this->parseItem();
    }

    private function innerList(): InnerList
    {
        $this->at++;
        $items = [];

        while (! $this->done()) {
            $this->skip(' ');

            if ($this->peek() === ')') {
                $this->at++;

                return new InnerList($items, $this->parameters());
            }

            $items[] = $this->parseItem();

            if ($this->peek() !== ' ' && $this->peek() !== ')') {
                throw new MalformedField('Bad inner list.');
            }
        }

        throw new MalformedField('The inner list is not closed.');
    }

    private function parseItem(): Item
    {
        $value = $this->bareItem();

        return new Item($value, $this->parameters());
    }

    /** @return array<string, int|float|string|bool|Token|ByteSequence|Date|DisplayString> */
    private function parameters(): array
    {
        $parameters = [];

        while ($this->peek() === ';') {
            $this->at++;
            $this->skip(' ');
            $key = $this->key();
            $value = true;

            if ($this->peek() === '=') {
                $this->at++;
                $value = $this->bareItem();
            }

            $parameters[$key] = $value;
        }

        return $parameters;
    }

    private function key(): string
    {
        return $this->take('/\G[a-z*][a-z0-9_\-.*]*/') ?? throw new MalformedField('Bad key.');
    }

    private function bareItem(): int|float|string|bool|Token|ByteSequence|Date|DisplayString
    {
        $first = $this->peek();

        return match (true) {
            $first === '-' || ctype_digit($first) => $this->number(),
            $first === '"' => $this->string(),
            $first === '*' || ctype_alpha($first) => $this->token(),
            $first === ':' => $this->byteSequence(),
            $first === '?' => $this->boolean(),
            $first === '@' => $this->date(),
            $first === '%' => $this->displayString(),
            default => throw new MalformedField('Unknown item type.'),
        };
    }

    private function number(): int|float
    {
        $number = $this->take('/\G-?[0-9]+(\.[0-9]*)?/') ?? throw new MalformedField('Bad number.');
        $digits = ltrim($number, '-');
        $dot = strpos($digits, '.');

        if ($dot === false) {
            return strlen($digits) <= 15 ? (int) $number : throw new MalformedField('Integer too long.');
        }

        $fraction = strlen($digits) - $dot - 1;

        if ($dot > 12 || $fraction < 1 || $fraction > 3) {
            throw new MalformedField('Bad decimal.');
        }

        return (float) $number;
    }

    private function string(): string
    {
        $match = $this->take('/\G"(?:[\x20-\x21\x23-\x5b\x5d-\x7e]|\\\\["\\\\])*+"/')
            ?? throw new MalformedField('Bad string.');

        return strtr(substr($match, 1, -1), ['\\\\' => '\\', '\\"' => '"']);
    }

    private function token(): Token
    {
        return new Token($this->take('/\G[A-Za-z*][A-Za-z0-9!#$%&\'*+\-.^_`|~:\/]*/')
            ?? throw new MalformedField('Bad token.'));
    }

    private function byteSequence(): ByteSequence
    {
        $match = $this->take('/\G:[A-Za-z0-9+\/=]*+:/') ?? throw new MalformedField('Bad byte sequence.');
        $bytes = base64_decode(substr($match, 1, -1), true);

        return $bytes !== false ? new ByteSequence($bytes) : throw new MalformedField('Bad base64.');
    }

    private function boolean(): bool
    {
        $match = $this->take('/\G\?[01]/') ?? throw new MalformedField('Bad boolean.');

        return $match === '?1';
    }

    private function date(): Date
    {
        $this->at++;
        $value = $this->number();

        return is_int($value) ? new Date($value) : throw new MalformedField('A date is an integer.');
    }

    private function displayString(): DisplayString
    {
        $match = $this->take('/\G%"(?:[\x20-\x21\x23-\x24\x26-\x7e]|%[0-9a-f]{2})*+"/')
            ?? throw new MalformedField('Bad display string.');
        $text = rawurldecode(substr($match, 2, -1));

        return preg_match('//u', $text) === 1 ? new DisplayString($text) : throw new MalformedField('Bad UTF-8.');
    }
}
