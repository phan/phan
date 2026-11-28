<?php

declare(strict_types=1);

namespace Phan\Plugin\Internal;

use ast;
use ast\Node;
use Closure;
use Phan\CodeBase;
use Phan\Issue;
use Phan\Language\Context;
use Phan\Language\Element\FunctionInterface;
use Phan\PluginV3;
use Phan\PluginV3\AnalyzeFunctionCallCapability;

/**
 * NOTE: This is automatically loaded by phan. Do not include it in a config.
 *
 * This internal plugin will warn if calls to internal string functions
 * or regex function appear to have arguments in the wrong order,
 *
 * e.g. explode($var, ':') or strpos(':', $x)
 */
final class StringFunctionPlugin extends PluginV3 implements
    AnalyzeFunctionCallCapability
{
    /**
     * The functions that search a string for a string: a list of characters can be what is searched (see isCharacterSet()).
     */
    private const SUBSTRING_SEARCH_FUNCTIONS = [
        'str_contains' => true,
        'strpos' => true,
        'stripos' => true,
        'strrpos' => true,
        'strripos' => true,
        'strstr' => true,
        'stristr' => true,
        'strchr' => true,
        'strrchr' => true,
        'substr_count' => true,
        'mb_strpos' => true,
        'mb_stripos' => true,
        'mb_strrpos' => true,
        'mb_strripos' => true,
        'mb_strstr' => true,
        'mb_stristr' => true,
        'mb_strrchr' => true,
        'mb_strrichr' => true,
        'mb_substr_count' => true,
    ];

    /**
     * @param Node|string|float|int|null $arg
     * @return bool whether this is a string literal that lists characters, which is searched for a character:
     * `str_contains('0123456789', $character)`, `strpos('+-=', $operator)`, `strpos('abcdefABCDEF', $digit)`.
     *
     * That is a string of at least two characters that are all different, in which every letter is part of a run of
     * at least three consecutive characters (`abc`). A word (`'/admin'`, `'.php'`, `'key'`) is not one.
     */
    private static function isCharacterSet(Node|float|int|null|string $arg): bool
    {
        if (!\is_string($arg)) {
            return false;
        }
        $length = \strlen($arg);
        if ($length < 2 || \count(\array_unique(\str_split($arg))) !== $length) {
            return false;
        }
        for ($i = 0; $i < $length; $i++) {
            if (!\ctype_alpha($arg[$i])) {
                continue;
            }
            // The run of consecutive characters that this letter is in
            $start = $i;
            while ($start > 0 && \ord($arg[$start - 1]) === \ord($arg[$start]) - 1) {
                $start--;
            }
            $end = $i;
            while ($end + 1 < $length && \ord($arg[$end + 1]) === \ord($arg[$end]) + 1) {
                $end++;
            }
            if ($end - $start < 2) {
                return false;
            }
        }
        return true;
    }

    /**
     * The constants of PHP with a value that depends on the system, the build or the way that PHP is run:
     * they are the text that is searched or matched (`strpos(PHP_OS, 'WIN')`), like a variable.
     */
    private const ENVIRONMENT_CONSTANTS = [
        'PHP_OS' => true,
        'PHP_OS_FAMILY' => true,
        'PHP_VERSION' => true,
        'PHP_EXTRA_VERSION' => true,
        'PHP_SAPI' => true,
        'PHP_BINARY' => true,
        'PHP_BINDIR' => true,
        'PHP_PREFIX' => true,
        'PHP_EXTENSION_DIR' => true,
        'PHP_CONFIG_FILE_PATH' => true,
        'PHP_CONFIG_FILE_SCAN_DIR' => true,
        'DEFAULT_INCLUDE_PATH' => true,
        'PEAR_INSTALL_DIR' => true,
        'PEAR_EXTENSION_DIR' => true,
        'PHP_DATADIR' => true,
        'PHP_LIBDIR' => true,
        'PHP_SYSCONFDIR' => true,
        'PHP_LOCALSTATEDIR' => true,
        'PHP_MANDIR' => true,
        'PHP_SHLIB_SUFFIX' => true,
    ];

    /**
     * @param Node|string|float|int|null $arg
     * @param bool $is_subject whether $arg is in the place of the text that is searched or matched
     * @return bool true if the expression is simple to look up.
     */
    private static function isSimpleExpression(Node|float|int|null|string $arg, bool $is_subject = false): bool
    {
        if (\is_scalar($arg)) {
            return true;
        }
        if ($arg === null) {
            return true;
        }
        if ($arg instanceof Node) {
            $kind = $arg->kind;
            if ($kind === ast\AST_CONST) {
                if (!$is_subject) {
                    return true;
                }
                // A constant that describes where the code runs is not out of place as the text that is searched: `preg_match($pattern, PHP_OS)`
                // (It is not out of place as the needle either: `strpos('Linux Darwin', PHP_OS)`)
                $name = $arg->children['name']->children['name'] ?? null;
                return !\is_string($name) || !isset(self::ENVIRONMENT_CONSTANTS[\strtoupper(\ltrim($name, '\\'))]);
            }
            if ($kind === ast\AST_CLASS_CONST || $kind === ast\AST_CLASS_NAME) {
                return true;
            }
            if ($kind === ast\AST_BINARY_OP) {
                // E.g. flags == BINARY_CONCAT
                return self::isSimpleExpression($arg->children['left'], $is_subject) && self::isSimpleExpression($arg->children['right'], $is_subject);
            } elseif ($kind === ast\AST_ARRAY) {
                foreach ($arg->children as $child) {
                    if (!($child instanceof Node)) {
                        continue;
                    }
                    if (!self::isSimpleExpression(($child->children['key'] ?? null), $is_subject)) {
                        return false;
                    }
                    if (!self::isSimpleExpression(($child->children['value'] ?? null), $is_subject)) {
                        return false;
                    }
                }
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string,Closure(CodeBase,Context,FunctionInterface,array,?Node):void>
     */
    private static function getAnalyzeFunctionCallClosuresStatic(): array
    {
        $make_order_warner = static function (int $expected_const_pos, int $expected_variable_pos): Closure {
            /**
             * @param array<int, Node|int|float|string> $args
             */
            return static function (
                CodeBase $code_base,
                Context $context,
                FunctionInterface $function,
                array $args,
                ?Node $_
            ) use (
                $expected_const_pos,
                $expected_variable_pos
            ): void {
                if (!\array_key_exists($expected_const_pos, $args) || !\array_key_exists($expected_variable_pos, $args)) {
                    return;
                }
                if (!self::isSimpleExpression($args[$expected_const_pos])) {
                    if ($args[$expected_variable_pos] === '' && \strcasecmp($function->getName(), 'preg_match') === 0) {
                        // `preg_match($pattern, '') === false`: a check of whether the pattern is valid
                        return;
                    }
                    if (self::isSimpleExpression($args[$expected_variable_pos], true) && !(isset(self::SUBSTRING_SEARCH_FUNCTIONS[\strtolower($function->getName())]) && self::isCharacterSet($args[$expected_variable_pos]))) {
                        Issue::maybeEmit(
                            $code_base,
                            $context,
                            Issue::ParamSuspiciousOrder,
                            $context->getLineNumberStart(),
                            $expected_const_pos + 1,
                            $function->getFQSEN(),
                            $expected_variable_pos + 1
                        );
                    }
                }
            };
        };
        $var_1_const_2 = $make_order_warner(1, 0);
        $var_2_const_1 = $make_order_warner(0, 1);
        $var_3_const_1 = $make_order_warner(0, 2);
        $var_1_const_3 = $make_order_warner(2, 0);

        return [
            // Start of string functions from https://secure.php.net/manual/en/ref.strings.php
            'addcslashes'               => $var_1_const_2,
            'addslashes'                => $var_1_const_2,
            'chunk_split'               => $var_1_const_3,
            'convert_cyr_string'        => $var_1_const_2,
            'crypt'                     => $var_1_const_2,
            'explode'                   => $var_2_const_1,
            'htmlspecialchars_decode'   => $var_1_const_2,
            'htmlspecialchars_encode'   => $var_1_const_2,
            'ltrim'                     => $var_1_const_2,
            'md5_file'                  => $var_1_const_2,
            'md5'                       => $var_1_const_2,
            'metaphone'                 => $var_1_const_2,
            'mb_convert_case'           => $var_1_const_3,
            'mb_convert_encoding'       => $var_1_const_2,
            'mb_convert_kana'           => $var_1_const_2,
            'mb_convert_variables'      => $var_3_const_1,
            'mb_detect_encoding'        => $var_1_const_2,
            'mb_encoding_mimeheader'    => $var_1_const_2,
            'mb_ereg_match'             => $var_2_const_1,
            'mb_ereg_replace_callback'  => $var_3_const_1,
            'mb_ereg_replace'           => $var_3_const_1,
            'mb_ereg_search_init'       => $var_1_const_2,
            'mb_ereg_search_pos'        => $var_1_const_2,
            'mb_ereg'                   => $var_2_const_1,
            'mb_eregi_replace'          => $var_3_const_1,
            'mb_eregi'                  => $var_2_const_1,
            'mb_split'                  => $var_2_const_1,
            'mb_strcut'                 => $var_1_const_2,
            'mb_strimwidth'             => $var_1_const_2,
            'mb_stripos'                => $var_1_const_2,
            'mb_stristr'                => $var_1_const_2,
            'mb_strlen'                 => $var_1_const_2,
            'mb_strpos'                 => $var_1_const_2,
            'mb_strrchr'                => $var_1_const_2,  // what about mb_strchr?
            'mb_strrichr'               => $var_1_const_2,
            'mb_strripos'               => $var_1_const_2,
            'mb_strtolower'             => $var_1_const_2,
            'mb_strtoupper'             => $var_1_const_2,
            'mb_strwidth'               => $var_1_const_2,
            'mb_substr_count'           => $var_1_const_2,
            'mb_substr'                 => $var_1_const_2,
            'money_format'              => $var_2_const_1,
            'nl2br'                     => $var_1_const_2,
            'number_format'             => $var_1_const_2,
            'rtrim'                     => $var_1_const_2,
            'sha1_file'                 => $var_1_const_2,
            'sha1'                      => $var_1_const_2,
            'sscanf'                    => $var_1_const_2,
            'strchr'                    => $var_1_const_2,
            'str_contains'              => $var_1_const_2,
            'strcspn'                   => $var_1_const_2,
            'str_ends_with'             => $var_1_const_2,
            'str_getcsv'                => $var_1_const_2,
            'stripos'                   => $var_1_const_2,
            'strip_tags'                => $var_1_const_2,
            'str_ireplace'              => $var_3_const_1,
            'stristr'                   => $var_1_const_2,
            'str_pad'                   => $var_1_const_2,
            'strpbrk'                   => $var_1_const_2,
            'strpos'                    => $var_1_const_2,
            'str_replace'               => $var_3_const_1,
            'str_starts_with'           => $var_1_const_2,
            'strripos'                  => $var_1_const_2,
            'strrpos'                   => $var_1_const_2,
            'str_split'                 => $var_1_const_2,
            'strspn'                    => $var_1_const_2,
            'strstr'                    => $var_1_const_2,
            'strtr'                     => $var_1_const_2,
            'str_word_count'            => $var_1_const_2,
            'substr_count'              => $var_1_const_2,
            'substr_replace'            => $var_1_const_2,
            'trim'                      => $var_1_const_2,
            'ucwords'                   => $var_1_const_2,
            'wordwrap'                  => $var_1_const_2,
            // End of string functions from https://secure.php.net/manual/en/ref.strings.php

            // Start of PCRE preg_* functions
            'preg_filter'               => $var_3_const_1,
            'preg_grep'                 => $var_2_const_1,
            'preg_match_all'            => $var_2_const_1,
            'preg_match'                => $var_2_const_1,
            'preg_quote'                => $var_1_const_2,
            'preg_replace_callback'     => $var_3_const_1,
            'preg_replace'              => $var_3_const_1,
            'preg_split'                => $var_2_const_1,
            // End of PCRE preg_* functions

        ];
    }

    /**
     * @param CodeBase $code_base @phan-unused-param
     * @return array<string,Closure(CodeBase,Context,FunctionInterface,array,?Node):void>
     * @override
     */
    public function getAnalyzeFunctionCallClosures(CodeBase $code_base): array
    {
        // Unit tests invoke this repeatedly. Cache it.
        static $analyzers = null;
        if ($analyzers === null) {
            $analyzers = self::getAnalyzeFunctionCallClosuresStatic();
        }
        return $analyzers;
    }
}
