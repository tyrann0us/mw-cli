<?php

declare(strict_types=1);

namespace MwCli;

/**
 * Edits LocalSettings.php by its PHP tokens. Used by `mw config set` and `mw config delete`,
 * and to activate, deactivate and update extensions and skins.
 *
 * @internal
 */
final class LocalSettings
{
    /**
     * A global that updateFile()'s check finds the new value in.
     */
    public const TRIAL = 'wgMwCliTrial';

    private const ASSIGNMENTS = [
        T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_CONCAT_EQUAL,
        T_MOD_EQUAL, T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL,
        T_SR_EQUAL, T_POW_EQUAL, T_COALESCE_EQUAL, T_INC, T_DEC,
    ];

    /**
     * Updates or appends $name in a LocalSettings.php file, checking syntax before writing it.
     *
     * The syntax check runs on a private temp file. A copy next to the settings file would sit
     * in the web root with the database password. The checked contents are then written over
     * the original in place, because rename() would replace its owner, group and symlink, and
     * the web server might not be able to read the new file.
     *
     * @param \Closure(string):void|null $check Gets the new contents, which also assign the value
     * to the global TRIAL, and fails to refuse them.
     */
    public static function updateFile(
        string $file,
        SettingName $name,
        string $expr,
        ?string $anchor = null,
        string $placement = 'after',
        ?\Closure $check = null
    ): bool {

        $contents = self::read($file);
        [$updated, $added] = self::rewrite($contents, $name, $expr, $anchor, $placement);
        self::checkSyntax($file, $updated);
        if ($check !== null) {
            $trial = '$' . self::TRIAL . " = $expr";
            $check(self::rewrite($contents, $name, $trial, $anchor, $placement)[0]);
        }
        self::write($file, $contents, $updated);
        return $added;
    }

    /**
     * Removes the assignment to $name from a LocalSettings.php file, and its line if nothing else
     * is on it. It has to be the only code in the file that writes $name, a key in it or an array
     * it is in: after removing one of several, the setting wouldn't be back at its default.
     *
     * @param bool $hasDefault Whether the setting has a value before the file sets it. Otherwise
     * no later line may use it, because the variable wouldn't exist there.
     * @param \Closure(string):mixed|null $check Gets the new contents, and fails to refuse them.
     */
    public static function deleteFrom(
        string $file,
        SettingName $name,
        bool $hasDefault,
        ?\Closure $check = null
    ): void {

        $contents = self::read($file);
        $tokens = token_get_all($contents);
        $base = basename($file);
        $offsets = self::offsets($tokens);
        $lines = static fn (array $indices): string => implode(', ', array_unique(array_map(
            static fn (int $index): int => substr_count($contents, "\n", 0, $offsets[$index]) + 1,
            $indices
        )));
        $writes = self::writes($tokens, $name);
        $writes === [] && Runner::error("Setting '$name' isn't set in $base.");
        if (count($writes) > 1) {
            Runner::error("Can't delete '$name': $base writes it more than once. See line "
                . "{$lines($writes)}.");
        }
        $match = self::findAssignment($tokens, $name);
        if ($match === null || !self::canReplace($tokens, $match[2], $match[3], $name)) {
            Runner::error("Can't delete '$name': line {$lines($writes)} of $base writes it, but "
                . 'not as a plain assignment outside of any block.');
        }
        $uses = $hasDefault ? [] : array_keys(self::uses($tokens, $name, $match[3]));
        $uses === [] || Runner::error("Can't delete '$name': it has no default while $base runs, "
            . "and later code uses it. See line {$lines($uses)}.");
        $range = self::lineRange($contents, $offsets[$match[2]], $match[1]);
        $updated = substr_replace($contents, '', ...$range);
        self::checkSyntax($file, $updated);
        $check === null || $check($updated);
        self::write($file, $contents, $updated);
    }

    /**
     * The contents of a LocalSettings.php file, and the contents with the statements added as
     * lines at the end of its code, checked as updateFile() checks them. write() saves them.
     *
     * @param list<string> $statements
     * @return array{0:string,1:string}
     */
    public static function withStatements(string $file, array $statements): array
    {
        $contents = self::read($file);
        $tokens = token_get_all($contents);
        $insertAt = self::endOfCode($tokens);
        $atBoundary = self::statementBoundaryAt($tokens, $insertAt) !== null;
        $atBoundary || Runner::error("The end of '$file' isn't at a statement boundary.");
        $updated = self::insertLine($contents, $insertAt, implode("\n", $statements));
        self::checkSyntax($file, $updated);
        return [$contents, $updated];
    }

    /**
     * The contents of a LocalSettings.php file, the contents without the top-level statements
     * `$function( '<name>' );` for $names, and the names that have none, or that the file
     * mentions anywhere else, such as in a block or in wfLoadExtensions(). A statement on a
     * line of its own goes with its line.
     *
     * @param list<string> $names
     * @return array{0:string,1:string,2:list<string>}
     */
    public static function withoutLoads(string $file, string $function, array $names): array
    {
        $contents = self::read($file);
        $tokens = token_get_all($contents);
        $depths = self::tokenDepths($tokens);
        $offsets = self::offsets($tokens);
        $mentions = self::mentions($tokens, $names);
        $ranges = [];
        // The calls that can go: a name with another call, such as one in an if block, would
        // stay loaded.
        $removable = [];
        foreach ($tokens as $i => $token) {
            $call = is_array($token) && $token[0] === T_STRING
                && strcasecmp($token[1], $function) === 0;
            [$end, $name] = $call ? self::loadCall($tokens, $i, $names) : [null, null];
            if ($end === null) {
                continue;
            }
            $topLevel = $depths[$i] === 0
                && self::isBoundaryToken(self::nonTrivia($tokens, $i - 1, -1));
            $topLevel && $removable[$name] = ($removable[$name] ?? 0) + 1;
            $topLevel && $ranges[] = self::lineRange($contents, $offsets[$i], $offsets[$end + 1]);
        }
        // A load whose name is built at runtime could load any of them.
        $dynamic = self::hasDynamicLoad($tokens);
        $elsewhere = array_filter(
            $names,
            static fn (string $name): bool => $dynamic || ($removable[$name] ?? 0) === 0
                || ($mentions[$name] ?? 0) > $removable[$name]
        );
        $updated = $contents;
        foreach (array_reverse($ranges) as [$start, $length]) {
            $updated = substr_replace($updated, '', $start, $length);
        }
        $ranges === [] || $elsewhere !== [] || self::checkSyntax($file, $updated);
        return [$contents, $updated, array_values($elsewhere)];
    }

    /**
     * Whether a wfLoadExtension(s)() or wfLoadSkin(s)() call takes a variable, a constant or a
     * function call instead of plain strings, or one of them is used as a callback, or
     * ExtensionRegistry's queue() is called: any of these can load a name built at runtime.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function hasDynamicLoad(array $tokens): bool
    {
        $load = '/^\\\\?wfLoad(Extension|Skin)s?$/i';
        foreach ($tokens as $i => $token) {
            $text = is_array($token) ? $token[1] : $token;
            $type = is_array($token) ? $token[0] : null;
            $isLoad = in_array($type, [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                && preg_match($load, $text) === 1;
            // The function as a callback, such as array_map( 'wfLoadExtension', $list ), or
            // ExtensionRegistry's queue() called directly.
            $callback = $type === T_CONSTANT_ENCAPSED_STRING
                && preg_match($load, substr($text, 1, -1)) === 1;
            $before = self::nonTrivia($tokens, $i - 1, -1);
            $arrow = is_array($before)
                && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true);
            $queue = $arrow && $type === T_STRING && strcasecmp($text, 'queue') === 0;
            if ($callback || $queue || $isLoad && self::hasNameInArguments($tokens, $i + 1)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the arguments of the call whose `(` follows $index hold a variable, a constant or
     * a call.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function hasNameInArguments(array $tokens, int $index): bool
    {
        $depth = 0;
        $names = [T_VARIABLE, T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED];
        $found = false;
        $open = true;
        for ($i = $index; isset($tokens[$i]) && $open && !$found; $i++) {
            $token = $tokens[$i];
            $depth += $token === '(' ? 1 : ($token === ')' ? -1 : 0);
            $found = is_array($token) && in_array($token[0], $names, true);
            // The call ends at its closing parenthesis.
            $open = $depth > 0 || self::isTrivia($token);
        }
        return $found;
    }

    /**
     * The byte offset of each token, and of the end.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array<int,int>
     */
    private static function offsets(array $tokens): array
    {
        $offsets = [];
        $offset = 0;
        foreach ($tokens as $i => $token) {
            $offsets[$i] = $offset;
            $offset += strlen(is_array($token) ? $token[1] : $token);
        }
        $offsets[count($tokens)] = $offset;
        return $offsets;
    }

    /**
     * How often each of $names is quoted in the file. Every mention counts, so
     * wfLoadExtensions( [ 'Foo' ] ) and the like block a name too.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @param list<string> $names
     * @return array<string,int>
     */
    private static function mentions(array $tokens, array $names): array
    {
        $mentions = [];
        foreach ($tokens as $token) {
            $quoted = is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING
                ? substr($token[1], 1, -1)
                : null;
            in_array($quoted, $names, true) && $mentions[$quoted] = ($mentions[$quoted] ?? 0) + 1;
        }
        return $mentions;
    }

    /**
     * The index of the `;` of `( '<name>' );` after the function at $index, with one of
     * $names, or nulls.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @param list<string> $names
     * @return array{0:int|null,1:string|null}
     */
    private static function loadCall(array $tokens, int $index, array $names): array
    {
        $name = null;
        foreach (['(', 'name', ')', ';'] as $expected) {
            do {
                $index++;
            } while (isset($tokens[$index]) && self::isTrivia($tokens[$index]));
            $token = $tokens[$index] ?? null;
            $string = is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING
                ? substr($token[1], 1, -1)
                : null;
            $expected === 'name' && $name = $string;
            $matches = $expected === 'name'
                ? in_array($string, $names, true)
                : $token === $expected;
            if (!$matches) {
                return [null, null];
            }
        }
        return [$index, $name];
    }

    /**
     * The start and length to remove for the code from $start to $end: its whole line if
     * nothing else is on it.
     *
     * @return array{0:int,1:int}
     */
    private static function lineRange(string $contents, int $start, int $end): array
    {
        $before = strrpos(substr($contents, 0, $start), "\n");
        $lineStart = $before === false ? 0 : $before + 1;
        $newline = strpos($contents, "\n", $end);
        $lineEnd = $newline === false ? strlen($contents) : $newline + 1;
        $alone = trim(substr($contents, $lineStart, $start - $lineStart)) === ''
            && trim(substr($contents, $end, $lineEnd - $end)) === '';
        return $alone ? [$lineStart, $lineEnd - $lineStart] : [$start, $end - $start];
    }

    private static function read(string $file): string
    {
        if (!str_ends_with(strtolower($file), '.php')) {
            Runner::error("Can't update '$file': only PHP settings files are supported.");
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $contents = is_file($file) ? @file_get_contents($file) : false;
        if ($contents === false) {
            Runner::error("Can't read '$file'.");
        }
        return $contents;
    }

    /**
     * Fails if $updated, the new contents of $file, isn't valid PHP.
     */
    private static function checkSyntax(string $file, string $updated): void
    {
        function_exists('exec') || Runner::error("Can't check syntax: exec() is disabled.");
        $tmpDir = sys_get_temp_dir();
        $tmp = (string) tempnam($tmpDir, 'mw');
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $wrote = $tmp !== '' && @file_put_contents($tmp, $updated) !== false;
        $output = [];
        $code = 1;
        $cmd = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($tmp) . ' 2>&1';
        $wrote && exec($cmd, $output, $code);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the copy holds secrets; remove it first.
        @unlink($tmp);
        $wrote || Runner::error("Can't write a temporary file in '$tmpDir'.");
        if ($code !== 0) {
            // PHP names the temporary file, which is gone, and may print its error twice.
            $text = implode("\n", $output);
            $found = preg_match('/error: +(.+) in .+ on line (\d+)/', $text, $match) === 1;
            $error = $found ? "$match[1] on line $match[2]." : trim($text);
            Runner::error("The change would make '" . basename($file)
                . "' invalid PHP, so it wasn't written: $error");
        }
    }

    /**
     * Writes the contents to a private PHP file that MediaWiki can load instead of $file, and
     * returns its path. Outside of the web root, as for the syntax check, so __DIR__, __FILE__
     * and MW_CONFIG_FILE are replaced with the paths they have in $file. In a folder of its own,
     * because PHP also looks for included files next to it, and everyone can put files into the
     * folder around it.
     */
    public static function copy(string $file, string $contents): string
    {
        // PHP resolves symlinks in both.
        $file = (string) realpath($file);
        $paths = [T_DIR => dirname($file), T_FILE => $file];
        $code = '';
        foreach (token_get_all($contents) as $token) {
            $text = is_array($token) ? $token[1] : $token;
            $path = $text === 'MW_CONFIG_FILE' ? $file : ($paths[$token[0]] ?? null);
            $code .= $path === null ? $text : var_export($path, true);
        }
        $tmpDir = sys_get_temp_dir();
        $folder = "$tmpDir/mw-" . bin2hex(random_bytes(8));
        $copy = "$folder/LocalSettings.php";
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $wrote = @mkdir($folder, 0700) && @file_put_contents($copy, $code) !== false;
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort; the error follows.
        $wrote || (@unlink($copy) && @rmdir($folder));
        $wrote || Runner::error("Can't write a temporary file in '$tmpDir'.");
        return $copy;
    }

    /**
     * Writes $updated over $file, which holds $contents.
     */
    public static function write(string $file, string $contents, string $updated): void
    {
        if (self::read($file) !== $contents) {
            Runner::error("'$file' was changed meanwhile, so nothing was written. Try again.");
        }
        // A write that fails halfway leaves the file cut off, so the original goes back.
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Runner::error() reports it.
        $saved = @file_put_contents($file, $updated, LOCK_EX) === strlen($updated);
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- best effort; the error follows.
        $saved || @file_put_contents($file, $contents, LOCK_EX);
        $saved || Runner::error("Can't write '$file'.");
    }

    /**
     * Formats a CLI value as a PHP expression.
     */
    public static function formatValue(string $value, bool $raw): string
    {
        if ($raw) {
            if (trim($value) === '') {
                Runner::error("Raw value can't be empty.");
            }
            // `php -l` passes an undefined constant such as `yes`, which would then stop every
            // request and `mw` itself. Running the value to check it would run it in `mw`'s
            // context, which differs from LocalSettings.php's (__DIR__, extension defaults that
            // aren't loaded yet at that line), so valid values would fail and broken ones pass.
            // ponytail: only a bare word is checked; a longer expression is deliberate PHP.
            // Magic constants such as __DIR__ aren't defined() but are valid.
            $word = trim($value);
            if (preg_match('/^(?!__)[A-Za-z_]\w*$/', $word) === 1 && !defined($word)) {
                Runner::error("Undefined constant '$word'. Leave out --raw for a string.");
            }
            return $value;
        }
        return var_export($value, true);
    }

    /**
     * Replaces the last safe top-level assignment to $name, or appends one.
     *
     * The assignment is replaced in place only if canReplace() says the new value will be the
     * one that applies. Otherwise the new line goes at the end of the code, before a final
     * `?>`, or next to the line $anchor matches, and only between two top-level statements,
     * so that it isn't inside a block, closure, comment or HTML. "Top level" counts braces and
     * alternative syntax (`if: … endif;`).
     *
     * @return array{0:string,1:bool} Updated contents and whether a new line was added.
     */
    public static function rewrite(
        string $contents,
        SettingName $name,
        string $expr,
        ?string $anchor = null,
        string $placement = 'after'
    ): array {

        $tokens = token_get_all($contents);
        $match = self::findAssignment($tokens, $name);
        if ($match !== null && self::canReplace($tokens, $match[2], $match[3], $name)) {
            // The left side stays as written, such as a key that is a constant.
            $suffix = $match[4] ? ' ' : '';
            $updated = substr($contents, 0, $match[0]) . "= $expr;$suffix";
            return [$updated . substr($contents, $match[1]), false];
        }
        $insertAt = $anchor === null
            ? self::endOfCode($tokens)
            : self::anchorOffset($contents, $anchor, $placement);
        $tokenIndex = self::statementBoundaryAt($tokens, $insertAt);
        if ($tokenIndex === null) {
            Runner::error(
                $anchor === null
                    ? "The end of the file isn't at a top-level statement boundary. Use --anchor."
                    : "Anchor '$anchor' isn't at a top-level statement boundary."
            );
        }
        if (self::writes($tokens, $name, $tokenIndex) !== []) {
            Runner::error("Setting '$name' is written later in the file. Change it there, or use "
                . '--anchor to add the new line after it.');
        }
        return [self::insertLine($contents, $insertAt, "{$name->code()} = $expr;"), true];
    }

    /**
     * $contents with $statement as a line of its own at $insertAt.
     */
    private static function insertLine(string $contents, int $insertAt, string $statement): string
    {
        $before = substr($contents, 0, $insertAt);
        $prefix = $before === '' || str_ends_with($before, "\n") ? '' : "\n";
        return "$before$prefix$statement\n" . substr($contents, $insertAt);
    }

    /**
     * The last top-level assignment `$name = ...;` to exactly this setting or key: the byte
     * offsets of its `=` and its end, its first and last token index, and whether a close tag
     * ends it.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:int,1:int,2:int,3:int,4:bool}|null
     */
    private static function findAssignment(array $tokens, SettingName $name): ?array
    {
        $depths = self::tokenDepths($tokens);
        $offsets = self::offsets($tokens);
        $equals = null;
        $startToken = 0;
        $match = null;

        foreach ($tokens as $i => $token) {
            if ($depths[$i] !== 0) {
                continue;
            }
            $target = self::target($tokens, $i);
            if ($equals !== null && $token === ';') {
                $match = [$equals, $offsets[$i + 1], $startToken, $i, false];
                $equals = null;
            } elseif ($equals !== null && is_array($token) && $token[0] === T_CLOSE_TAG) {
                $match = [$equals, $offsets[$i], $startToken, $i - 1, true];
                $equals = null;
            } elseif (
                $target !== null
                && $target[0] === $name->global
                && $target[1] === $name->keys
                && ($tokens[$target[2]] ?? null) === '='
            ) {
                $equals = $offsets[$target[2]];
                $startToken = $i;
            }
        }
        return $match;
    }

    /**
     * Whether replacing the assignment keeps the new value in effect: the statement before it
     * has ended (so it isn't the body of an `if` without braces), it assigns nothing else, and
     * no later line writes $name. Reads don't count, e.g. `$wgResourceBasePath = $wgScriptPath;`
     * in the installer's LocalSettings.php.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function canReplace(array $tokens, int $startToken, int $endToken, SettingName $name): bool
    {
        if (!self::isBoundaryToken(self::nonTrivia($tokens, $startToken - 1, -1))) {
            return false;
        }
        // A chained `$wgA = $wgB = 1;` would lose the assignment to $wgB.
        $assignments = 0;
        for ($i = $startToken; $i <= $endToken; $i++) {
            $assignments += self::isAssignment($tokens[$i]) ? 1 : 0;
        }
        return $assignments === 1 && self::writes($tokens, $name, $endToken + 1) === [];
    }

    /**
     * Byte offset before or after the one line that contains $anchor.
     */
    private static function anchorOffset(string $contents, string $anchor, string $placement): int
    {
        $lines = preg_split('/(?<=\n)/', $contents) ?: [];
        $matched = [];
        $offset = 0;
        foreach ($lines as $line) {
            if ($anchor !== '' && str_contains($line, $anchor)) {
                $matched[] = [$offset, $offset + strlen($line)];
            }
            $offset += strlen($line);
        }
        if (!$matched) {
            Runner::error("Anchor '$anchor' not found.");
        }
        if (count($matched) > 1) {
            Runner::error("Anchor '$anchor' matched multiple lines.");
        }
        return $placement === 'before' ? $matched[0][0] : $matched[0][1];
    }

    /**
     * Token index at $byteOffset if it is in PHP code at depth 0 after `;`, `}`, or `<?php`.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function statementBoundaryAt(array $tokens, int $byteOffset): ?int
    {
        $depths = self::tokenDepths($tokens);
        $offset = 0;
        $inPhp = false;
        foreach ($tokens as $i => $token) {
            $len = strlen(is_array($token) ? $token[1] : $token);
            if ($offset + $len > $byteOffset) {
                $isWhitespace = is_array($token) && $token[0] === T_WHITESPACE;
                $atBoundary = $byteOffset === $offset || $isWhitespace;
                return $atBoundary && $inPhp && $depths[$i] === 0
                    && self::isBoundaryToken(self::nonTrivia($tokens, $i - 1, -1))
                    ? $i
                    : null;
            }
            $inPhp = self::phpTagState($token, $inPhp);
            $offset += $len;
        }
        $count = count($tokens);
        return $offset === $byteOffset && $inPhp
            && self::isBoundaryToken(self::nonTrivia($tokens, $count - 1, -1))
            ? $count
            : null;
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function phpTagState(array|string $token, bool $inPhp): bool
    {
        if (!is_array($token)) {
            return $inPhp;
        }
        return match ($token[0]) {
            T_OPEN_TAG => true,
            T_CLOSE_TAG => false,
            default => $inPhp,
        };
    }

    /**
     * @param array{0:int,1:string,2:int}|string|null $token
     */
    private static function isBoundaryToken(array|string|null $token): bool
    {
        return $token === ';' || $token === '}' || (is_array($token) && $token[0] === T_OPEN_TAG);
    }

    /**
     * The token indices, from $from on, of the code that changes $name.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return list<int>
     */
    private static function writes(array $tokens, SettingName $name, int $from = 0): array
    {
        $writes = [];
        foreach (self::uses($tokens, $name, $from) as $i => $next) {
            self::isWrite($tokens, $i, $next) && $writes[] = $i;
        }
        return $writes;
    }

    /**
     * The code from $from on that names $name, a key in it, or an array it is in: the index of
     * the variable, and of the first token after its keys. Another key of the same array doesn't
     * count. A name or key that only PHP can work out, such as a variable, could be any.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array<int,int>
     */
    private static function uses(array $tokens, SettingName $name, int $from): array
    {
        $uses = [];
        for ($i = $from; isset($tokens[$i]); $i++) {
            // "${wgA}" in a string.
            if ($tokens[$i][0] === T_STRING_VARNAME && $tokens[$i][1] === $name->global) {
                $uses[$i] = $i + 1;
                continue;
            }
            $target = self::target($tokens, $i);
            if ($target === null || !in_array($target[0], [null, $name->global], true)) {
                continue;
            }
            $overlaps = true;
            foreach (array_slice($name->keys, 0, count($target[1])) as $level => $key) {
                $overlaps = $overlaps && in_array($target[1][$level], [null, $key], true);
            }
            $overlaps && $uses[$i] = $target[2];
        }
        return $uses;
    }

    /**
     * The global that the variable at $index names, its keys, and the index of the first token
     * after them. `$GLOBALS['wgA']` and `${'wgA'}` are $wgA. A global or key is null if its value
     * isn't known, as in `$$name`.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:int|string|null,1:list<int|string|null>,2:int}|null
     */
    private static function target(array $tokens, int $index): ?array
    {
        $token = $tokens[$index];
        if ($token !== '$' && (!is_array($token) || $token[0] !== T_VARIABLE)) {
            return null;
        }
        // After a `$`, the name is the code in braces, or a variable, which leaves no code.
        $last = $token === '$' ? self::closingBracket($tokens, $index + 1) : $index;
        $code = array_slice($tokens, $index + 2, max(0, $last - $index - 2));
        $keys = [];
        for ($i = $last + 1; isset($tokens[$i]); $i++) {
            if (self::isTrivia($tokens[$i])) {
                continue;
            }
            if ($tokens[$i] !== '[') {
                break;
            }
            $close = self::closingBracket($tokens, $i);
            $keys[] = self::keyValue(array_slice($tokens, $i + 1, $close - $i - 1));
            $i = $close;
        }
        $global = match ($token[1] ?? null) {
            null => self::keyValue($code),
            '$GLOBALS' => array_shift($keys),
            default => substr($token[1], 1),
        };
        return [$global, $keys, $i];
    }

    /**
     * The array key that the code between two brackets stands for, or null if that isn't a plain
     * string, integer or constant.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function keyValue(array $tokens): int|string|null
    {
        $code = array_values(array_filter(
            $tokens,
            static fn (array|string $token): bool => !self::isTrivia($token)
        ));
        $sign = ($code[0] ?? null) === '-' ? '-' : '';
        $code = array_slice($code, strlen($sign));
        $token = $code[0] ?? null;
        if (count($code) !== 1 || !is_array($token)) {
            return null;
        }
        if ($token[0] === T_LNUMBER) {
            // Not octal, hexadecimal or with underscores.
            $decimal = preg_match('/^(0|[1-9]\d{0,17})$/', $token[1]) === 1;
            return $decimal ? (int) "$sign$token[1]" : null;
        }
        $value = match ($sign === '' ? $token[0] : null) {
            T_CONSTANT_ENCAPSED_STRING => SettingName::unquote($token[1]),
            T_STRING => defined($token[1]) ? constant($token[1]) : null,
            default => null,
        };
        return is_int($value) || is_string($value) ? SettingName::key($value) : null;
    }

    /**
     * Whether the variable at $index, whose keys end before $next, is changed there: assigned,
     * counted up or down, unset, taken by reference, or filled by list(), [...] or foreach.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function isWrite(array $tokens, int $index, int $next): bool
    {
        [$before, $operand] = self::twoBefore($tokens, $index);
        // After a value, & is the bitwise operator.
        $values = [T_VARIABLE, T_STRING, T_LNUMBER, ')', ']', '}'];
        $takes = $before === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG
            && !in_array($operand, $values, true);
        return $takes || in_array($before, [T_INC, T_DEC], true)
            || (isset($tokens[$next]) && self::isAssignment($tokens[$next]))
            || self::isChangedInBrackets($tokens, $index, $next);
    }

    /**
     * The types of the last two tokens before $index that aren't spaces or comments.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:int|string|null,1:int|string|null}
     */
    private static function twoBefore(array $tokens, int $index): array
    {
        $types = [];
        for ($i = $index - 1; $i >= 0 && count($types) < 2; $i--) {
            if (!self::isTrivia($tokens[$i])) {
                $types[] = is_array($tokens[$i]) ? $tokens[$i][0] : $tokens[$i];
            }
        }
        return [$types[0] ?? null, $types[1] ?? null];
    }

    /**
     * Whether the variable at $index is in unset(), list() or foreach's `as`, in an array that is
     * assigned to, such as `[ $wgA, $wgB ] = …`, or passed by reference. Looks at the brackets
     * around it, from the inside out.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function isChangedInBrackets(array $tokens, int $index, int $next): bool
    {
        $i = self::opener($tokens, $index);
        while (($tokens[$i] ?? null) === '[') {
            $before = self::nonTrivia($tokens, $i - 1, -1);
            $type = is_array($before) ? $before[0] : $before;
            // The variable is only in the key of another one, as in `$a[$wgA] = 1`.
            if (in_array($type, [T_VARIABLE, T_STRING, ']'], true)) {
                return false;
            }
            if (self::nonTrivia($tokens, self::closingBracket($tokens, $i) + 1) === '=') {
                return true;
            }
            $i = self::opener($tokens, $i);
        }
        $open = $tokens[$i] ?? null;
        $before = self::nonTrivia($tokens, $i - 1, -1);
        if ($open !== '(' || !is_array($before)) {
            return is_array($open) && $open[0] === T_AS;
        }
        return match ($before[0]) {
            T_UNSET, T_LIST => true,
            T_FOREACH => self::loopsByReference($tokens, $i, $next),
            default => self::takesReference($tokens, $i, $index, $next),
        };
    }

    /**
     * Whether the variable before $next is what the foreach whose `(` is at $open goes through,
     * and its items are references, as in `foreach ( $wgA as &$item )`.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function loopsByReference(array $tokens, int $open, int $next): bool
    {
        $items = array_slice($tokens, $next, max(0, self::closingBracket($tokens, $open) - $next));
        $types = array_map(static fn (array|string $token): int|string
            => is_array($token) ? $token[0] : $token, $items);
        return ($types[0] ?? null) === T_AS
            && in_array(T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, $types, true);
    }

    /**
     * Whether the variable at $index is an argument that the function called at $open takes by
     * reference, such as the array of array_push() or sort().
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function takesReference(array $tokens, int $open, int $index, int $next): bool
    {
        $before = self::nonTrivia($tokens, $open - 1, -1);
        $function = is_array($before) ? ltrim($before[1], '\\') : '';
        $isArgument = in_array(self::nonTrivia($tokens, $index - 1, -1), ['(', ','], true)
            && in_array($tokens[$next] ?? null, [')', ','], true);
        // A method or class can have the name of a function.
        $noFunction = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW];
        $isMethod = in_array(self::twoBefore($tokens, $open)[1], $noFunction, true);
        if (!$isArgument || $isMethod || !function_exists($function)) {
            return false;
        }
        $position = 0;
        for ($i = $open + 1; $i < $index; $i++) {
            $isBracket = self::bracketDelta($tokens[$i]) > 0;
            $i = $isBracket ? self::closingBracket($tokens, $i) : $i;
            $position += $tokens[$i] === ',' ? 1 : 0;
        }
        $parameters = (new \ReflectionFunction($function))->getParameters();
        // The last parameter may take any number of arguments, as in array_multisort().
        $parameter = $parameters[min($position, count($parameters) - 1)] ?? null;
        return $parameter !== null && $parameter->isPassedByReference();
    }

    /**
     * The index of the innermost bracket that is open at $index, or of a `;` or foreach's `as`
     * after it; -1 if there is none.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function opener(array $tokens, int $index): int
    {
        $depth = 0;
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            $delta = self::bracketDelta($token);
            $stops = $delta > 0 || $token === ';' || (is_array($token) && $token[0] === T_AS);
            if ($depth === 0 && $stops) {
                break;
            }
            $depth -= $delta;
        }
        return $i;
    }

    /**
     * The index of the bracket that closes the one at $index, or of the end.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function closingBracket(array $tokens, int $index): int
    {
        $depth = 0;
        for ($i = $index; isset($tokens[$i]); $i++) {
            $depth += self::bracketDelta($tokens[$i]);
            if ($depth === 0) {
                break;
            }
        }
        return $i;
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function bracketDelta(array|string $token): int
    {
        return match ($token) {
            '(', '[' => 1,
            ')', ']' => -1,
            default => self::braceDelta($token),
        };
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function isAssignment(array|string $token): bool
    {
        return $token === '=' || (is_array($token) && in_array($token[0], self::ASSIGNMENTS, true));
    }

    /**
     * Brace and alternative-syntax nesting depth before each token.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return int[]
     */
    private static function tokenDepths(array $tokens): array
    {
        $altClosers = [T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH];
        $depth = 0;
        $altStage = 0;
        $parens = 0;
        $depths = [];

        foreach ($tokens as $i => $token) {
            $depth -= is_array($token) && in_array($token[0], $altClosers, true) ? 1 : 0;
            $depths[$i] = $depth;
            $depth += self::braceDelta($token);
            [$altStage, $parens, $altDelta] = self::altState($token, $altStage, $parens);
            $depth += $altDelta;
        }
        return $depths;
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     * @return array{0:int,1:int,2:int}
     */
    private static function altState(array|string $token, int $stage, int $parens): array
    {
        $altOpeners = [T_IF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH];
        if (is_array($token) && in_array($token[0], $altOpeners, true)) {
            return [1, 0, 0];
        }
        if ($stage === 0) {
            return [0, $parens, 0];
        }
        if ($stage === 3) {
            return $token === ':' ? [0, 0, 1] : [self::isTrivia($token) ? 3 : 0, 0, 0];
        }
        $parens += $token === '(' ? 1 : ($token === ')' ? -1 : 0);
        $next = $token === '(' ? 2 : ($stage === 2 && $parens === 0 ? 3 : $stage);
        return [$next, $parens, 0];
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function isTrivia(array|string $token): bool
    {
        return is_array($token)
            && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true);
    }

    /**
     * @param array{0:int,1:string,2:int}|string $token
     */
    private static function braceDelta(array|string $token): int
    {
        if ($token === '{') {
            return 1;
        }
        if ($token === '}') {
            return -1;
        }
        $open = [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES];
        return is_array($token) && in_array($token[0], $open, true) ? 1 : 0;
    }

    /**
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     * @return array{0:int,1:string,2:int}|string|null
     */
    private static function nonTrivia(array $tokens, int $index, int $step = 1): array|string|null
    {
        for ($i = $index; isset($tokens[$i]); $i += $step) {
            if (!self::isTrivia($tokens[$i])) {
                return $tokens[$i];
            }
        }
        return null;
    }

    /**
     * Byte offset where the PHP code ends: before a final `?>` with only HTML after it, or
     * the end of the file.
     *
     * @param array<int,array{0:int,1:string,2:int}|string> $tokens
     */
    private static function endOfCode(array $tokens): int
    {
        $offset = 0;
        $close = null;
        foreach ($tokens as $token) {
            $type = is_array($token) ? $token[0] : null;
            $close = match ($type) {
                T_CLOSE_TAG => $offset,
                T_OPEN_TAG => null,
                default => $close,
            };
            $offset += strlen(is_array($token) ? $token[1] : $token);
        }
        return $close ?? $offset;
    }
}
