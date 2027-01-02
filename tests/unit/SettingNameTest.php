<?php

declare(strict_types=1);

namespace MwCli\Tests;

use MwCli\ExitException;
use MwCli\SettingName;
use PHPUnit\Framework\TestCase;

class SettingNameTest extends TestCase
{
    /**
     * @dataProvider names
     */
    public function testNamesAreReadAsInPhp(string $text, string $code, string $shown): void
    {
        $name = SettingName::parse($text);
        $this->assertSame([$code, $shown], [$name->code(), (string) $name]);
    }

    /**
     * @return list<array{0:string,1:string,2:string}>
     */
    public static function names(): array
    {
        defined('NS_TEMPLATE') || define('NS_TEMPLATE', 10);
        defined('CACHE_TEST') || define('CACHE_TEST', 1);
        return [
            ['wgA', '$wgA', 'wgA'],
            ['$wgA[b]', "\$wgA['b']", 'wgA[b]'],
            ["A['*'][ \"edit\" ][ a b ]", "\$A['*']['edit']['a b']", 'A[*][edit][a b]'],
            ['A[0][-1][01][1.5]', "\$A[0][-1]['01']['1.5']", 'A[0][-1][01][1.5]'],
            ["A['7']['']", "\$A[7]['']", 'A[7][]'],
            ["A['b]']['it\\'s'][A\\B]", "\$A['b]']['it\\'s']['A\\\\B']", "A[b]][it's][A\\B]"],
            ["A[NS_TEMPLATE]['NS_TEMPLATE']", "\$A[10]['NS_TEMPLATE']", 'A[10][NS_TEMPLATE]'],
            ["A[CACHE_TEST]['CACHE_TEST']", "\$A[1]['CACHE_TEST']", 'A[1][CACHE_TEST]'],
            ['A[NO_CONSTANT]', "\$A['NO_CONSTANT']", 'A[NO_CONSTANT]'],
            ['A[$x . f()]', "\$A['\$x . f()']", 'A[$x . f()]'],
        ];
    }

    /**
     * @dataProvider invalidNames
     */
    public function testInvalidKeysFail(string $text, string $message): void
    {
        $this->expectException(ExitException::class);
        $this->expectExceptionMessage($message);
        SettingName::parse($text);
    }

    /**
     * @return list<array{0:string,1:string}>
     */
    public static function invalidNames(): array
    {
        $invalid = static fn (string $text): array
            => [$text, "Invalid keys in '$text'. Write them as in 'GroupPermissions[*][edit]'."];
        return [
            $invalid('A[]'),
            $invalid('A[ ]'),
            $invalid('A[b'),
            $invalid('A[b]c'),
            $invalid('A[b][c]]'),
            $invalid("A['b]"),
            $invalid("A['b'c]"),
            $invalid("A['b' . 'c']"),
            $invalid("A[b]\n"),
            ['A["\x62"]', 'Can\'t read the key "\x62". Put it in single quotes.'],
            ['A[NS_UNKNOWN]', "Undefined namespace 'NS_UNKNOWN'."],
        ];
    }
}
