<?php

declare(strict_types=1);

namespace Phan\Library;

/**
 * An object representing a conversion specifier of a format string, such as "%1$d".
 * @phan-pure
 */
class ConversionSpec
{
    /** @var string Original text of the directive */
    public $directive;
    /** @var ?int Which argument this refers to, starting from 1 */
    public $position;
    /** @var string Character used for padding (commonly confused with $position) */
    public $padding_char;
    /** @var string indicates which side is used for alignment */
    public $alignment;
    /** @var string minimum width of output */
    public $width;
    /** @var string precision of output */
    public $precision;
    /** @var string Type to print (s,d,f,etc.), or '*' if the argument is the width or precision of the directive */
    public $arg_type;

    /**
     * Create a conversion specifier from a match.
     * @param array{0:string,1:string,2:string,3:string,4:string,5:string} $match groups in a match.
     */
    protected function __construct(array $match)
    {
        [$this->directive, $position_str, $flags, $this->width, $this->precision, $this->arg_type] = $match;
        // PHP accepts the flags in any order. If there is more than one padding specifier, the last one is used.
        \preg_match_all('/' . self::FLAG_REGEX_PART . '/', $flags, $flag_matches);
        if ($this->width === '' && \count($flag_matches[0]) > 1 && \end($flag_matches[0]) === '0') {
            // A 0 after other flags with no digits behind it is a width of 0, e.g. '%+0d' or '%00d'.
            \array_pop($flag_matches[0]);
            $this->width = '0';
        }
        $padding_chars = \array_diff($flag_matches[0], ['-', '+']);
        $this->padding_char = (string)\end($padding_chars);
        $this->alignment = (\in_array('-', $flag_matches[0], true) ? '-' : '') . (\in_array('+', $flag_matches[0], true) ? '+' : '');
        if ($position_str !== "") {
            $this->position = \intval(\substr($position_str, 0, -1));
        }
    }

    /**
     * Create the specifier for the int argument that the width or precision of a directive is read from (since PHP 8.0).
     * @param string $directive the directive with the width or precision, e.g. '%2$*1$d' or '%.*f'
     * @param string $asterisk the width or precision, e.g. '*1$' or '.*'
     */
    private static function fromAsterisk(string $directive, string $asterisk): self
    {
        return new self([$directive, \ltrim($asterisk, '.*'), '', '', '', '*']);
    }

    // A flag is an alignment or sign specifier (- or +), or a padding specifier (a space or 0).
    // Alternate padding specifiers may be specified by prefixing it with a single quote. Any byte is allowed, including a newline.
    private const FLAG_REGEX_PART = '[-+0 ]|\'(?s:.)';

    /**
     * Based on https://secure.php.net/manual/en/function.sprintf.php
     */
    public const FORMAT_STRING_INNER_REGEX_PART =
        '%'  // Every format string begins with a percent
        . '(\d+\$)?'  // Optional n$ position specifier must go immediately after percent
        . '((?:' . self::FLAG_REGEX_PART . ')*)'  // optional padding, alignment and sign specifiers, in any order
        . '(\*(?:\d+\$)?|\d*)'  // optional width specifier. '*' or '*n$' reads the width from an argument.
        . '(\.(?:\*(?:\d+\$)?|\d*))?'   // Optional precision specifier in the form of a period followed by an optional decimal digit string, '*' or '*n$'
        . '(?:l)?' // Optional length specifier (ignored)
        . '([bcdeEfFgGhHosuxX])';  // A type specifier


    public const FORMAT_STRING_REGEX = '/%%|' . self::FORMAT_STRING_INNER_REGEX_PART . '/';

    /**
     * Compute the number of additional arguments expected when sprintf is called
     * with a format string of $fmt_str.
     */
    public static function computeExpectedArgumentCount(string $fmt_str): int
    {
        $result = 0;
        foreach (self::extractAll($fmt_str) as $i => $_) {
            $result = \max($result, $i);
        }
        return $result;
    }

    /**
     * Extract a list of directives from a format string.
     * @param string $fmt_str a format string to extract directives from.
     * @return associative-array<int,non-empty-list<ConversionSpec>> array(int position => array of ConversionSpec referring to arg at that position)
     * @suppress PhanAccessReadOnlyProperty this fills in the position, width and precision of the instances it creates
     */
    public static function extractAll(string $fmt_str): array
    {
        // echo "format is $fmt_str\n";
        $directives = [];
        \preg_match_all(self::FORMAT_STRING_REGEX, $fmt_str, $matches, \PREG_SET_ORDER);
        $unnamed_count = 0;
        foreach ($matches as $match) {
            if ($match[0] === '%%') {
                continue;
            }
            $directive = new self($match);
            // PHP reads the arguments without an explicit position in this order: width, precision, value.
            if (\str_contains($directive->width, '*')) {
                $width_spec = self::fromAsterisk($directive->directive, $directive->width);
                $width_spec->position ??= ++$unnamed_count;
                $directive->width = $width_spec->toCanonicalString();
                $directives[$width_spec->position][] = $width_spec;
            }
            if (\str_contains($directive->precision, '*')) {
                $precision_spec = self::fromAsterisk($directive->directive, $directive->precision);
                $precision_spec->position ??= ++$unnamed_count;
                $directive->precision = '.' . $precision_spec->toCanonicalString();
                $directives[$precision_spec->position][] = $precision_spec;
            }
            $directive->position ??= ++$unnamed_count;
            $directives[$directive->position][] = $directive;
        }
        \ksort($directives);
        return $directives;
    }

    /**
     * @return string an unambiguous way of referring to this conversion spec.
     */
    public function toCanonicalString(): string
    {
        if ($this->arg_type === '*') {
            return '*' . $this->position . '$';
        }
        if ($this->width !== '') {
            $padding_char = $this->padding_char;
            $alignment = $this->alignment;
        } else {
            $padding_char = '';
            $alignment = '';
        }
        return '%' . $this->position . '$' . $padding_char . $alignment . $this->width . $this->precision . $this->arg_type;
    }

    /**
     * @return string the conversion spec if the width was used as a position instead.
     */
    public function toCanonicalStringWithWidthAsPosition(): string
    {
        return '%' . $this->width . '$' . $this->padding_char . $this->alignment . $this->precision . $this->arg_type;
    }
    public const ARG_TYPE_LOOKUP = [
        '*' => 'int',
        'b' => 'int',
        'c' => 'int',
        'd' => 'int',
        'e' => 'float',
        'E' => 'float',
        'f' => 'float',
        'F' => 'float',
        'g' => 'float',
        'G' => 'float',
        'h' => 'float',
        'H' => 'float',
        'o' => 'int',
        's' => 'string',
        'u' => 'int',
        'x' => 'int',
        'X' => 'int',
    ];

    /**
     * @return string the name of the union type expected for the arg for this conversion spec
     */
    public function getExpectedUnionTypeName(): string
    {
        return self::ARG_TYPE_LOOKUP[$this->arg_type] ?? 'string';
    }
}
