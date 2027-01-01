<?php

declare(strict_types=1);

namespace MwCli\Tests;

use MwCli\ExitException;
use MwCli\LocalSettings;
use MwCli\SettingName;
use PHPUnit\Framework\TestCase;

class ConfigSetTest extends TestCase
{
    public function testFormatValueFormatsStringsAndRaw(): void
    {
        $this->assertSame("'My Wiki'", LocalSettings::formatValue('My Wiki', false));
        $this->assertSame('$wgServer . "/w"', LocalSettings::formatValue('$wgServer . "/w"', true));
    }

    public function testFormatValueRejectsEmptyRaw(): void
    {
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Raw value can't be empty.");
        LocalSettings::formatValue('   ', true);
    }

    public function testRewriteUpdatesSafeTopLevelAssignmentAndHandlesClosuresAndCloseTag(): void
    {
        $input = "<?php\n\$wgSitename = 'Old; Name';\n"
            . "\$wgSitename = [\n\t'cb' => static function () { return 1; },\n];\n";
        $expected = "<?php\n\$wgSitename = 'Old; Name';\n\$wgSitename = 'New';\n";

        $this->assertSame(
            [$expected, false],
            self::rewrite($input, 'wgSitename', "'New'")
        );
        $this->assertSame(
            ["<?php\n\$wgSitename = 'New'; ?>\n", false],
            self::rewrite("<?php\n\$wgSitename = 'Old' ?>\n", 'wgSitename', "'New'")
        );
    }

    public function testRewriteAllowsLaterReadsAndDetectsLaterWrites(): void
    {
        $withRead = "<?php\n\$wgScriptPath = '/w';\n"
            . "\$wgResourceBasePath = \$wgScriptPath;\n"
            . "\$s = \"\$wgScriptPath/x\";\n";
        $this->assertSame(
            [
                "<?php\n\$wgScriptPath = '/wiki';\n"
                    . "\$wgResourceBasePath = \$wgScriptPath;\n"
                    . "\$s = \"\$wgScriptPath/x\";\n",
                false,
            ],
            self::rewrite($withRead, 'wgScriptPath', "'/wiki'")
        );

        $withSubscriptWrite = "<?php\n\$wgA = [];\n\$wgA['x'] = 1;\n";
        $this->assertSame(
            ["{$withSubscriptWrite}\$wgA = 'B';\n", true],
            self::rewrite($withSubscriptWrite, 'wgA', "'B'")
        );

        $withInc = "<?php\n\$wgN = 1;\n++\$wgN;\n";
        $this->assertSame(
            ["{$withInc}\$wgN = 5;\n", true],
            self::rewrite($withInc, 'wgN', '5')
        );

        $this->assertSame(
            ["<?php\n\$wgA = 2;\n\$wgA", false],
            self::rewrite("<?php\n\$wgA = 1;\n\$wgA", 'wgA', '2')
        );
    }

    public function testRewriteAppendsWhenConditionalOrAltSyntax(): void
    {
        $conditional = "<?php\nif (\$x) \$wgSitename = 'A';\n";
        $this->assertSame(
            ["{$conditional}\$wgSitename = 'B';\n", true],
            self::rewrite($conditional, 'wgSitename', "'B'")
        );

        $altSyntax = "<?php\nif (\$x):\n\t\$wgSitename = 'A';\nendif;\n";
        $this->assertSame(
            ["{$altSyntax}\$wgSitename = 'B';\n", true],
            self::rewrite($altSyntax, 'wgSitename', "'B'")
        );
    }

    public function testRewriteAppendsWhenMissingAndBeforeCloseTag(): void
    {
        $this->assertSame(
            ["<?php\n\$wgSitename = 'Wiki';\n\$wgEnableUploads = true;\n", true],
            self::rewrite("<?php\n\$wgSitename = 'Wiki';", 'wgEnableUploads', 'true')
        );
        $this->assertSame(
            ["<?php\n\$wgEnableUploads = true;\n?>\n", true],
            self::rewrite("<?php\n?>\n", 'wgEnableUploads', 'true')
        );
        $reopened = "<?php\n\$a = 1;\n?>\n<p>x</p>\n<?php\n\$b = 2;\n";
        $this->assertSame(
            ["$reopened\$wgEnableUploads = true;\n", true],
            self::rewrite($reopened, 'wgEnableUploads', 'true')
        );
        $this->assertSame(
            ["<?php\nif (\$x) { ?>\n<p>x</p>\n<?php }\n\$wgEnableUploads = true;\n", true],
            self::rewrite(
                "<?php\nif (\$x) { ?>\n<p>x</p>\n<?php }\n",
                'wgEnableUploads',
                'true'
            )
        );
        foreach (["<?php\n\$wgSitename", "<?php\n\$wgSitename = 'W' ?>\n"] as $input) {
            try {
                self::rewrite($input, 'wgEnableUploads', 'true');
                $this->fail('Expected ExitException');
            } catch (ExitException $exception) {
                $this->assertSame(
                    "The end of the file isn't at a top-level statement boundary. Use --anchor.",
                    $exception->getMessage()
                );
            }
        }
    }

    public function testRewriteAppendsInsteadOfDroppingChainedAssignment(): void
    {
        $input = "<?php\n\$wgA = \$wgB = 1;\n";
        $this->assertSame(
            ["$input\$wgA = 2;\n", true],
            self::rewrite($input, 'wgA', '2')
        );
    }

    public function testFormatValueRejectsUndefinedConstant(): void
    {
        $this->assertSame(' TRUE ', LocalSettings::formatValue(' TRUE ', true));
        $this->assertSame('PHP_INT_MAX', LocalSettings::formatValue('PHP_INT_MAX', true));
        $this->assertSame('__DIR__', LocalSettings::formatValue('__DIR__', true));
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage("Undefined constant 'yes'. Leave out --raw for a string.");
        LocalSettings::formatValue(' yes', true);
    }

    public function testRewriteAnchorPlacesBeforeAndAfterAndIgnoresReads(): void
    {
        $input = "<?php\n\$wgSitename = 'Wiki';\n\$wgServer = \$wgEnableUploads;\n";
        $this->assertSame(
            [
                "<?php\n\$wgSitename = 'Wiki';\n"
                    . "\$wgEnableUploads = true;\n\$wgServer = \$wgEnableUploads;\n",
                true,
            ],
            self::rewrite($input, 'wgEnableUploads', 'true', '$wgServer =', 'before')
        );
        $this->assertSame(
            [
                "<?php\n\$wgSitename = 'Wiki';\n"
                    . "\$wgEnableUploads = true;\n\$wgServer = 'http://localhost';\n",
                true,
            ],
            self::rewrite(
                "<?php\n\$wgSitename = 'Wiki';\n\$wgServer = 'http://localhost';\n",
                'wgEnableUploads',
                'true',
                '$wgSitename =',
                'after'
            )
        );
    }

    public function testRewriteAnchorRejectsInvalidLocationsAndLaterWrite(): void
    {
        $input = "<?php\n\$wgC = 1;\n\$wgC = 2;\n\$wgB = 3;\n"
            . "if (\$x) {\n\t\$wgInside = 1;\n}\n"
            . "/* start\n * comment line\n */\n"
            . "if (\$y) {\n\t\$wgA = 2;\n}\n"
            . "?>\n<html>\n";
        foreach (
            [
                ['nope', "Anchor 'nope' not found."],
                ['$wgC =', "Anchor '\$wgC =' matched multiple lines."],
                ['$wgInside =', "Anchor '\$wgInside =' isn't at a top-level statement boundary."],
                ['comment line', "Anchor 'comment line' isn't at a top-level statement boundary."],
                ['<html>', "Anchor '<html>' isn't at a top-level statement boundary."],
                [
                    '$wgB =',
                    "Setting 'wgA' is written later in the file. Change it there, or use --anchor "
                        . 'to add the new line after it.',
                ],
            ] as [$anchor, $message]
        ) {
            try {
                self::rewrite($input, 'wgA', '9', $anchor, 'after');
                $this->fail("Expected ExitException for $anchor");
            } catch (ExitException $exception) {
                $this->assertSame($message, $exception->getMessage());
            }
        }
    }

    public function testUpdateFileChecksExtensionMissingAndSyntax(): void
    {
        try {
            $name = new SettingName('wgSitename');
            LocalSettings::updateFile('/tmp/settings.yaml', $name, "'Wiki'");
            $this->fail('Expected ExitException');
        } catch (ExitException $exception) {
            $this->assertStringContainsString(
                'only PHP settings files are supported',
                $exception->getMessage()
            );
        }

        try {
            LocalSettings::updateFile(
                '/nonexistent/LocalSettings.php',
                new SettingName('wgSitename'),
                "'Wiki'"
            );
            $this->fail('Expected ExitException');
        } catch (ExitException $exception) {
            $this->assertSame(
                "Can't read '/nonexistent/LocalSettings.php'.",
                $exception->getMessage()
            );
        }

        $file = sys_get_temp_dir() . '/mw-cli-config-test-' . getmypid() . '.php';
        file_put_contents($file, "<?php\n\$wgSitename = 'Wiki';\n");
        try {
            $this->expectException(ExitException::class);
            $name = new SettingName('wgMaxUploadSize');
            LocalSettings::updateFile($file, $name, '5 // comment');
        } finally {
            $this->assertSame("<?php\n\$wgSitename = 'Wiki';\n", file_get_contents($file));
            @unlink($file);
        }
    }

    public function testCopyKeepsThePathsOfTheFile(): void
    {
        $code = "<?php\nrequire __DIR__ . '/a.php';\n"
            . "\$b = '__DIR__' . __FILE__ . MW_CONFIG_FILE;\n";
        $link = sys_get_temp_dir() . '/mw-link-' . bin2hex(random_bytes(4));
        symlink(__FILE__, $link);
        $copy = LocalSettings::copy($link, $code);
        $contents = file_get_contents($copy);
        $mode = fileperms(dirname($copy)) & 0777;
        array_map(unlink(...), [$copy, $link]);
        rmdir(dirname($copy));
        [$folder, $file] = [var_export(__DIR__, true), var_export(__FILE__, true)];
        $this->assertSame(
            "<?php\nrequire $folder . '/a.php';\n\$b = '__DIR__' . $file . $file;\n",
            $contents
        );
        $this->assertSame(0700, $mode);
    }

    public function testUpdateFileKeepsAnEditMadeMeanwhile(): void
    {
        $file = sys_get_temp_dir() . '/mw-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($file, "<?php\n\$wgA = 1;\n");
        $edit = static fn () => file_put_contents($file, "<?php\n\$wgA = 2;\n");
        try {
            $name = SettingName::parse('wgA');
            LocalSettings::updateFile($file, $name, '3', null, 'after', $edit);
            $this->fail('The edit was overwritten.');
        } catch (ExitException $exception) {
            $this->assertStringContainsString('was changed meanwhile', $exception->getMessage());
            $this->assertSame("<?php\n\$wgA = 2;\n", file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function testAnchorWithBlankLineAndIndentation(): void
    {
        $input = "<?php\n\$wgSitename = 'Wiki';\n\n  \$wgLogo = '/logo.png';\n";
        [$contents, $added] = self::rewrite(
            $input,
            'wgAllowSiteCSSOnRestrictedPages',
            'true',
            '$wgSitename =',
            'after'
        );
        $this->assertTrue($added);
        [$contents, $added] = self::rewrite(
            $contents,
            'wgReadOnly',
            "'Maintenance'",
            '$wgLogo =',
            'before'
        );
        $this->assertTrue($added);
        [$contents, $added] = self::rewrite(
            $contents,
            'wgEnableUploads',
            'true',
            '$wgLogo =',
            'after'
        );
        $this->assertTrue($added);
        $this->assertSame(
            "<?php\n\$wgSitename = 'Wiki';\n\$wgAllowSiteCSSOnRestrictedPages = true;\n\n"
                . "\$wgReadOnly = 'Maintenance';\n  \$wgLogo = '/logo.png';\n"
                . "\$wgEnableUploads = true;\n",
            $contents
        );
    }

    public function testAltSyntaxElseAndBracelessTernaryDoNotLeakDepth(): void
    {
        $input = "<?php\nif (false):\n    \$wgA = 1;\nelseif (false):\n    \$wgA = 2;\n"
            . "else:\n    \$wgA = 3;\nendif;\n"
            . "if (false) \$wgB = true ? 1 : 2;\n\$wgSitename = 'Old';\n";
        [$contents, $added] = self::rewrite($input, 'wgSitename', "'New'");
        $this->assertFalse($added);
        $this->assertStringContainsString("\$wgSitename = 'New';", $contents);
    }

    public function testWithStatementsAppendsLinesOrFailsInsideAStatement(): void
    {
        $file = sys_get_temp_dir() . '/mw-append-' . bin2hex(random_bytes(4)) . '.php';
        try {
            file_put_contents($file, "<?php\n\$wgSitename = 'W';");
            $this->assertSame(
                ["<?php\n\$wgSitename = 'W';", "<?php\n\$wgSitename = 'W';\nx();\ny();\n"],
                LocalSettings::withStatements($file, ['x();', 'y();'])
            );
            file_put_contents($file, "<?php\n\$wgSitename");
            $this->expectException(ExitException::class);
            $this->expectExceptionMessage("The end of '$file' isn't at a statement boundary.");
            LocalSettings::withStatements($file, ['x();']);
        } finally {
            unlink($file);
        }
    }

    /**
     * @dataProvider arrayKeys
     */
    public function testRewriteSetsArrayKeys(string $name, string $lines, string $expected): void
    {
        [$contents] = self::rewrite("<?php\n$lines\n", $name, '9');
        $this->assertSame("<?php\n$expected\n", $contents);
    }

    /**
     * @return array<string,array{0:string,1:string,2:string}>
     */
    public static function arrayKeys(): array
    {
        $added = static fn (string $name, string $lines, string $new): array
            => [$name, $lines, "$lines\n$new = 9;"];
        return [
            'a new key' => $added('wgA[*][edit]', "\$wgA['*']['read'] = 1;", "\$wgA['*']['edit']"),
            'the same key, other keys written later' => [
                'wgA[*][edit]',
                "\$wgA[ \"*\" ] [/* x */'edit'] = 1;\n\$wgA['*']['read'] = \$wgA['b'] = 2;",
                "\$wgA[ \"*\" ] [/* x */'edit'] = 9;\n\$wgA['*']['read'] = \$wgA['b'] = 2;",
            ],
            'an integer as a string' => ['wgA[1]', "\$wgA['1'] = 1;", "\$wgA['1'] = 9;"],
            'a negative integer' => ['wgA[-1]', '$wgA[-1] = 1;', '$wgA[-1] = 9;'],
            'a constant' => [
                'wgA[' . PHP_INT_SIZE . ']',
                '$wgA[PHP_INT_SIZE] = 1;',
                '$wgA[PHP_INT_SIZE] = 9;',
            ],
            'through a name in braces' => [
                'wgA[b]',
                "\${'wgA'}['b'] = 1;",
                "\${'wgA'}['b'] = 9;",
            ],
            'through $GLOBALS' => [
                'wgA[b]',
                "\$GLOBALS['wgA']['b'] = 1;",
                "\$GLOBALS['wgA']['b'] = 9;",
            ],
            'only the name is quoted code' => $added(
                "wgA['] = 1; evil(); //\\\\\\'']",
                '$wgB = 1;',
                "\$wgA['] = 1; evil(); //\\\\\\'']"
            ),
        ];
    }

    /**
     * @dataProvider laterWrites
     */
    public function testRewriteAddsAnArrayKeyAfterALaterWrite(
        string $name,
        string $lines,
        string $new
    ): void {

        $this->assertSame(
            ["<?php\n$lines\n$new = 9;\n", true],
            self::rewrite("<?php\n$lines\n", $name, '9')
        );
    }

    /**
     * @return array<string,array{0:string,1:string,2:string}>
     */
    public static function laterWrites(): array
    {
        return [
            'the array written later' => ['wgA[b]', "\$wgA['b'] = 1;\n\$wgA = [];", "\$wgA['b']"],
            'a parent key written later' => [
                'wgA[b][c]',
                "\$wgA['b']['c'] = 1;\n\$wgA['b'] += [ 'd' => 1 ];",
                "\$wgA['b']['c']",
            ],
            'a key in it written later' => [
                'wgA[b]',
                "\$wgA['b'] = [];\n\$wgA['b'][] = 1;",
                "\$wgA['b']",
            ],
            'a key from a variable written later' => [
                'wgA[b]',
                "\$wgA['b'] = 1;\n\$wgA[\$x . 'b'] = 2;",
                "\$wgA['b']",
            ],
            'a hexadecimal key written later' => [
                'wgA[16]',
                "\$wgA[16] = 1;\n\$wgA[0x10] = 2;",
                '$wgA[16]',
            ],
            'a key with an escape written later' => [
                'wgA[b]',
                "\$wgA['b'] = 1;\n\$wgA[\"\\x62\"] = 2;",
                "\$wgA['b']",
            ],
            'an undefined constant written later' => [
                'wgA[b]',
                "\$wgA['b'] = 1;\n\$wgA[NOT_DEFINED_HERE] = 2;",
                "\$wgA['b']",
            ],
            'any global written later' => ['wgA', "\$wgA = 1;\n\$GLOBALS[\$x] = 2;", '$wgA'],
        ];
    }

    /**
     * @dataProvider otherWrites
     */
    public function testRewriteAddsALineAfterOtherWaysToWrite(string $write): void
    {
        $input = "<?php\n\$wgA = 1;\n$write\n";
        $this->assertSame(["$input\$wgA = 9;\n", true], self::rewrite($input, 'wgA', '9'));
    }

    /**
     * @return list<array{0:string}>
     */
    public static function otherWrites(): array
    {
        return [
            ['[ $wgB, [ $wgA ] ] = f();'],
            ["[ 'x' => \$wgA['b'] ] = f();"],
            ['list( $x[f( 1 )], $wgA ) = f();'],
            ['unset( $wgB, $wgA );'],
            ['foreach ( f() as $k => $wgA ) {}'],
            ['foreach ( f() as [ $wgA ] ) {}'],
            ['$b = &$wgA;'],
            ["++\$GLOBALS['wgA'];"],
            ['$$name = 2;'],
            ["\${'wg' . \$x}['b'] = 2;"],
            ["array_push( \$wgA['b'], 2 );"],
            ['preg_match( $x, f( 1, 2 ), $wgA );'],
            ['\\array_multisort( $x, $y, $wgA );'],
            ['foreach ( $wgA as &$item ) {}'],
            ["foreach ( \$wgA['b'] as \$k => &\$item ) {}"],
        ];
    }

    /**
     * @dataProvider reads
     */
    public function testRewriteUpdatesInPlaceBeforeReads(string $read): void
    {
        $this->assertSame(
            ["<?php\n\$wgA = 9;\n$read\n", false],
            self::rewrite("<?php\n\$wgA = 1;\n$read\n", 'wgA', '9')
        );
    }

    /**
     * @return list<array{0:string}>
     */
    public static function reads(): array
    {
        return [
            ['$wgB[$wgA] = 1;'],
            ['unset( $wgB[$wgA] );'],
            ['$wgB = [ $wgA, f( $wgA ) ];'],
            ['foreach ( $wgA as $wgB ) { f( $wgA ); }'],
            ["\$GLOBALS['wgB'] = \$GLOBALS['wgA'];"],
            ["\${'wgB'} = \$wgA;"],
            ['array_push( $wgB, $wgA );'],
            ['$wgB = $mask & $wgA; $wgB = f( 1 ) & $wgA;'],
            ['$helper->sort( $wgA ); Foo::end( $wgA ); new Sort( $wgA );'],
            ['sort( $wgB[$wgA] ); in_array( 1, $wgA ); time( $wgA ); array_push( $wgA . 1 );'],
            ['foreach ( $wgA as $item ) { $b = &$item; }'],
            ['foreach ( f( $wgA ) as &$item ) {}'],
        ];
    }

    /**
     * @dataProvider deletions
     */
    public function testDeleteFromRemovesTheAssignment(
        string $name,
        string $contents,
        string $expected
    ): void {

        $this->assertSame($expected, $this->contentsAfterDelete($name, $contents));
    }

    /**
     * @return list<array{0:string,1:string,2:string}>
     */
    public static function deletions(): array
    {
        return [
            [
                'wgA',
                "<?php\n\$wgB = 1;\n  \$wgA = [\n\t1,\n];\n\$b = \$wgA;\n",
                "<?php\n\$wgB = 1;\n\$b = \$wgA;\n",
            ],
            ['wgA', "<?php\n\$wgB = 1; \$wgA = 2; // Why\n", "<?php\n\$wgB = 1;  // Why\n"],
            ['wgA', "<?php \$wgA = 2 ?>\n", "<?php ?>\n"],
            ['wgA', "<?php\n\${'wgA'} = 2;\n", "<?php\n"],
            [
                'wgA[*][edit]',
                "<?php\n\$wgA['*']['edit'] = 1;\n\$wgA['*']['read'] = 2;\n",
                "<?php\n\$wgA['*']['read'] = 2;\n",
            ],
        ];
    }

    /**
     * @dataProvider refusedDeletions
     */
    public function testDeleteFromRefusesOtherCode(string $name, string $code, string $message): void
    {
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage($message);
        $this->contentsAfterDelete($name, "<?php\n$code\n");
    }

    /**
     * @return list<array{0:string,1:string,2:string}>
     */
    public static function refusedDeletions(): array
    {
        $plain = static fn (int $line): string
            => "line $line of LocalSettings.php writes it, but not as a plain assignment";
        $repeated = "Can't delete 'wgA': LocalSettings.php writes it more than once. See line ";
        return [
            ['wgA', "\$wgB = \$wgA;\n\$wgA['b'];", "Setting 'wgA' isn't set in LocalSettings.php."],
            ['wgA[b]', "\$wgA['c'] = 1;", "Setting 'wgA[b]' isn't set in LocalSettings.php."],
            ['wgA', "if ( \$x ) {\n\t\$wgA = 1;\n}", $plain(3)],
            ['wgA', 'if ( $x ) $wgA = 1;', $plain(2)],
            ['wgA', '$wgA = $wgB = 1;', $plain(2)],
            ['wgA', '$wgA[] = 1;', $plain(2)],
            ['wgA', '$wgA += [ 1 ];', $plain(2)],
            ['wgA', '[ $wgA ] = [ 1 ];', $plain(2)],
            ['wgA[b]', "\$wgA = [ 'b' => 1 ];", $plain(2)],
            ['wgA', "\$wgA = 1;\n\n\$wgA = 2;", "{$repeated}2, 4."],
            ['wgA', "\$wgA['b'] = 1;\n\$wgA = [];", "{$repeated}2, 3."],
            ['wgA', "\$wgA = [];\narray_push( \$wgA, 1 );", "{$repeated}2, 3."],
            ['wgA', "\$wgA = [];\n\n\$\$name = 1;", "{$repeated}2, 4."],
        ];
    }

    public function testDeleteFromRefusesASettingWithoutDefaultThatIsUsedLater(): void
    {
        $start = "<?php\n\$b = f( \$wgA );\n\$wgA = 1;\n\$wgC = 1;\n";
        $this->assertSame(
            "<?php\n\$b = f( \$wgA );\n\$wgC = 1;\n",
            $this->contentsAfterDelete('wgA', $start, false)
        );
        $this->expectExceptionMessage("Can't delete 'wgA': it has no default while "
            . 'LocalSettings.php runs, and later code uses it. See line 5, 6, 7.');
        $uses = "\$b = \$wgA;\n\$c = \"\$wgA[x]\";\n\$d = \"\${wgA}/x\";\n";
        $this->contentsAfterDelete('wgA', $start . $uses, false);
    }

    private function contentsAfterDelete(
        string $name,
        string $contents,
        bool $hasDefault = true
    ): string {

        $directory = sys_get_temp_dir() . '/mw-delete-' . bin2hex(random_bytes(4));
        $file = "$directory/LocalSettings.php";
        mkdir($directory);
        file_put_contents($file, $contents);
        try {
            LocalSettings::deleteFrom($file, SettingName::parse($name), $hasDefault);
            return (string) file_get_contents($file);
        } catch (ExitException $exception) {
            $this->assertSame($contents, file_get_contents($file));
            throw $exception;
        } finally {
            unlink($file);
            rmdir($directory);
        }
    }

    /**
     * @return array{0:string,1:bool}
     */
    private static function rewrite(
        string $contents,
        string $name,
        string $expr,
        ?string $anchor = null,
        string $placement = 'after'
    ): array {

        $setting = SettingName::parse($name);
        return LocalSettings::rewrite($contents, $setting, $expr, $anchor, $placement);
    }
}
