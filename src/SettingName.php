<?php

declare(strict_types=1);

namespace MwCli;

/**
 * The name of a setting, with the keys of an array in it: `GroupPermissions[*][edit]`.
 *
 * @internal
 */
final class SettingName
{
    /**
     * @param list<int|string> $keys
     */
    public function __construct(public readonly string $global, public readonly array $keys = [])
    {
    }

    /**
     * Reads a name as in PHP, but the `$` and the quotes of the keys are optional.
     */
    public static function parse(string $text): self
    {
        $global = preg_replace('/^\$/', '', strtok($text, '[') ?: '') ?? '';
        $brackets = strstr($text, '[');
        if ($brackets === false) {
            return new self($global);
        }
        $quoted = '\'(?:[^\'\\\\]|\\\\.)*\'|"(?:[^"\\\\]|\\\\.)*"';
        $key = "\[\s*($quoted|[^\[\]'\"]*[^\[\]'\"\s])\s*\]";
        if (preg_match("/^(?:$key)+$/Ds", $brackets) !== 1) {
            Runner::error("Invalid keys in '$text'. Write them as in 'GroupPermissions[*][edit]'.");
        }
        preg_match_all("/$key/s", $brackets, $matches);
        return new self($global, array_map(self::parseKey(...), $matches[1]));
    }

    private static function parseKey(string $text): int|string
    {
        if (in_array($text[0], ["'", '"'], true)) {
            return self::key(
                self::unquote($text)
                    ?? Runner::error("Can't read the key $text. Put it in single quotes.")
            );
        }
        // Settings such as $wgNamespaceProtection have namespaces as keys. The string
        // 'NS_TEMPLATE' would do nothing there.
        if (preg_match('/^(\w+_)?NS_\w+$/', $text) === 1) {
            $value = defined($text) ? constant($text) : null;
            return is_int($value) ? $value : Runner::error("Undefined namespace '$text'.");
        }
        // Others, such as $wgObjectCaches, have constants such as CACHE_DB.
        $isConstant = preg_match('/^[A-Z]+_[A-Z_]+$/', $text) === 1 && defined($text);
        $value = $isConstant ? constant($text) : $text;
        return self::key(is_int($value) || is_string($value) ? $value : $text);
    }

    /**
     * The value of a PHP string in quotes, or null if it has escape sequences that only PHP can
     * read, such as "\n".
     */
    public static function unquote(string $code): ?string
    {
        $text = substr($code, 1, -1);
        return match (true) {
            $code[0] === "'" => preg_replace('/\\\\([\\\\\'])/', '$1', $text),
            $code[0] === '"' && !str_contains($text, '\\') => $text,
            default => null,
        };
    }

    /**
     * The key as PHP stores it in an array, where '1' is the integer 1.
     */
    public static function key(int|string $key): int|string
    {
        return array_key_first([$key => true]);
    }

    /**
     * The variable as PHP code. The keys come from the command line, so var_export() quotes them.
     */
    public function code(): string
    {
        $code = "\$$this->global";
        foreach ($this->keys as $key) {
            $code .= '[' . var_export($key, true) . ']';
        }
        return $code;
    }

    public function __toString(): string
    {
        return $this->global . ($this->keys ? '[' . implode('][', $this->keys) . ']' : '');
    }
}
