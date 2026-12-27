<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace Tests;

use Iterator;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RobiNN\Pca\Value;

final class ValueTest extends TestCase {
    private const PRETTY_JSON = '<pre class="json-code">{
    &quot;0&quot;: &quot;test&quot;,
    &quot;test&quot;: &quot;data&quot;
}</pre>';

    /**
     * @return Iterator<string, array{0: string, 1: string|null, 2: bool, 3: string}>
     */
    public static function formatProvider(): Iterator {
        $json = '{"0":"test","test":"data"}';
        $array = ['test', 'test' => 'data'];
        $tree = (string) Value::jsonTree($json);

        yield 'plain string' => ['test', null, false, 'test'];
        yield 'json' => [$tree, null, false, $json];
        yield 'gzcompressed json' => [$tree, 'gzcompress', false, gzcompress($json)];
        yield 'gzencoded string' => ['test', 'gzencode', false, gzencode('test')];
        yield 'gzdeflated serialized array' => [$tree, 'gzdeflate', true, gzdeflate(serialize($array))];
        yield 'serialized array' => [$tree, null, true, serialize($array)];
    }

    #[DataProvider('formatProvider')]
    public function testFormat(string $output, ?string $encoder, bool $is_serialized, string $value): void {
        $this->assertEqualsCanonicalizing([$output, $encoder, $is_serialized], Value::format($value));
    }

    public function testRawModeDoesNotDecode(): void {
        $compressed = gzcompress('{"0":"test","test":"data"}');

        [$value, $encoder, $is_formatted] = Value::format($compressed, Value::MODE_RAW);

        $this->assertSame('<pre class="json-code">'.htmlspecialchars($compressed).'</pre>', $value);
        $this->assertNull($encoder);
        $this->assertFalse($is_formatted);
    }

    public function testBinaryValueIsShownAsHex(): void {
        $this->assertStringContainsString('00000000  01 00 00 08', (string) Value::format("\x01\x00\x00\x08")[0]);
        $this->assertStringContainsString('00000000  ff fe', (string) Value::format("\xff\xfe")[0]);

        [$value, $encoder] = Value::format((string) gzcompress("\x01\x00"));
        $this->assertStringContainsString('00000000  01 00', (string) $value);
        $this->assertSame('gzcompress', $encoder);

        $this->assertSame("tabs\tand\r\nnew lines, čšž", (string) Value::format("tabs\tand\r\nnew lines, čšž")[0]);
        $this->assertSame("\e[31mred\e[0m", (string) Value::format("\e[31mred\e[0m")[0]);
        $this->assertSame('', (string) Value::format('')[0]);
    }

    public function testHexModeDoesNotDecode(): void {
        [$value, $encoder, $is_formatted] = Value::format(gzcompress('test'), Value::MODE_HEX);

        $this->assertStringContainsString('00000000  78', (string) $value);
        $this->assertNull($encoder);
        $this->assertFalse($is_formatted);
    }

    public function testUnknownModeFallsBackToFormatted(): void {
        $_GET['value_mode'] = 'nonsense';

        $this->assertSame(Value::MODE_FORMATTED, Value::mode());

        $_GET['value_mode'] = 'base64';

        $this->assertSame(Value::MODE_BASE64, Value::mode());

        unset($_GET['value_mode']);
    }

    public function testBase64ModeShowsTheStoredBytes(): void {
        $compressed = gzcompress('test');

        [$value, $encoder] = Value::format($compressed, Value::MODE_BASE64);

        $this->assertStringContainsString(base64_encode($compressed), (string) $value);
        $this->assertNull($encoder);
    }

    public function testJsonIsATree(): void {
        [$value, $encoder] = Value::format(gzcompress('{"name":"a <b>","tags":[1,true,null],"empty":{}}'));

        $this->assertSame('gzcompress', $encoder);
        $this->assertStringContainsString('<div class="json-tree">', (string) $value);
        $this->assertStringContainsString('<span class="json-tree-string">&quot;a &lt;b&gt;&quot;</span>', (string) $value);
        $this->assertStringContainsString('<span class="json-tree-count">3 items</span>', (string) $value);
        $this->assertStringContainsString('<span class="json-tree-literal">null</span>', (string) $value);
        $this->assertStringContainsString('<span class="json-tree-key">&quot;empty&quot;</span>: {}', (string) $value);
    }

    /**
     * Issue #55, escaped HTML in a string broke the old JS highlighter.
     */
    public function testJsonTreeOfEscapedHtml(): void {
        $json = '{"html":"<li><a href=\"\/ship\" class=\"x\">Ship<\/a><br \/><span>it\'s<\/span><\/li>","say \"hi\"":"<script>alert(1)<\/script>","total_count":1}';

        $tree = (string) Value::format($json)[0];

        $this->assertStringContainsString(
            '<span class="json-tree-string">&quot;&lt;li&gt;&lt;a href=\&quot;/ship\&quot; class=\&quot;x\&quot;&gt;Ship&lt;/a&gt;&lt;br /&gt;&lt;span&gt;it&#039;s&lt;/span&gt;&lt;/li&gt;&quot;</span>',
            $tree
        );
        $this->assertStringContainsString('<span class="json-tree-key">&quot;say \&quot;hi\&quot;&quot;</span>', $tree);
        $this->assertStringNotContainsString('<script>', $tree);
        $this->assertStringNotContainsString('<\/', $tree);
        // Every tag in the output is one of the tree's own.
        preg_match_all('~</?([a-z]+)~', $tree, $tags);
        $this->assertSame([], array_diff($tags[1], ['div', 'details', 'summary', 'span']));
    }

    /**
     * @throws JsonException
     */
    public function testJsonEncodedTwiceIsShownAsAString(): void {
        $json = json_encode('{"html":"<a href=\"\/x\">x<\/a>"}', JSON_THROW_ON_ERROR);

        $this->assertNull(Value::jsonTree($json));
        $this->assertStringNotContainsString('<a ', (string) Value::format($json)[0]);
    }

    public function testJsonScalarIsNotATree(): void {
        $this->assertNull(Value::jsonTree('"a string"'));
        $this->assertNull(Value::jsonTree('12'));
    }

    /**
     * @throws JsonException
     */
    public function testBigJsonIsOnlyPrettyPrinted(): void {
        $json = json_encode(range(1, Value::TREE_LIMIT), JSON_THROW_ON_ERROR);

        $this->assertNull(Value::jsonTree($json));
        $this->assertStringStartsWith('<pre class="json-code">', Value::format($json)[0]);
    }

    public function testHexDump(): void {
        $this->assertSame(
            "00000000  7b 22 61 22 3a 31 7d 00  ff                      |{\"a\":1}..|\n",
            Value::hexDump("{\"a\":1}\x00\xff")
        );

        $this->assertSame(
            "00000000  41 41 41 41 41 41 41 41  41 41 41 41 41 41 41 41 |AAAAAAAAAAAAAAAA|\n".
            "00000010  42 42                                            |BB|\n",
            Value::hexDump(str_repeat('A', 16).'BB')
        );

        $this->assertSame("(empty)\n", Value::hexDump(''));
    }

    public function testHexDumpIsCapped(): void {
        $dump = Value::hexDump(str_repeat('x', Value::HEX_LIMIT + 4_096));

        $this->assertStringContainsString('of ', $dump);
        $this->assertStringContainsString('bytes shown', $dump);

        $this->assertStringContainsString(sprintf('%08x', Value::HEX_LIMIT - 16), $dump);
        $this->assertStringNotContainsString(sprintf('%08x', Value::HEX_LIMIT), $dump);
    }

    /**
     * @return Iterator<string, array{0: string, 1: string}>
     */
    public static function decodedProvider(): Iterator {
        yield 'gzcompress' => ['gzcompress-data', gzcompress('gzcompress-data')];
        yield 'gzencode' => ['gzencode-data', gzencode('gzencode-data')];
        yield 'gzdeflate' => ['gzdeflate-data', gzdeflate('gzdeflate-data')];
        yield 'plain string stays as-is' => ['random string', 'random string'];
    }

    #[DataProvider('decodedProvider')]
    public function testDecoded(string $expected, string $value): void {
        $this->assertSame($expected, Value::decoded($value));
    }

    public function testFormatted(): void {
        $this->assertSame('{"0":"test","test":"data"}', Value::formatted(serialize(['test', 'test' => 'data'])));
        $this->assertSame('random string', Value::formatted('random string'));
    }

    public function testPrettyPrintJson(): void {
        $this->assertSame('1', Value::prettyPrintJson('1'));
        $this->assertSame('data', Value::prettyPrintJson('data'));
        $this->assertSame(self::PRETTY_JSON, Value::prettyPrintJson('{"0":"test","test":"data"}'));
    }

    /**
     * @return Iterator<string, array{0: string, 1: string, 2: string}>
     */
    public static function encodeProvider(): Iterator {
        yield 'gzcompress' => [gzcompress('gzcompress-data'), 'gzcompress-data', 'gzcompress'];
        yield 'gzencode' => [gzencode('gzencode-data'), 'gzencode-data', 'gzencode'];
        yield 'gzdeflate' => [gzdeflate('gzdeflate-data'), 'gzdeflate-data', 'gzdeflate'];
    }

    #[DataProvider('encodeProvider')]
    public function testEncode(string $expected, string $value, string $encoder): void {
        $this->assertSame($expected, Value::converter($value, $encoder, 'save'));
    }

    /**
     * @return Iterator<string, array{0: string, 1: string, 2: string}>
     */
    public static function decodeProvider(): Iterator {
        yield 'gzcompress' => ['gzcompress-data', gzcompress('gzcompress-data'), 'gzcompress'];
        yield 'gzencode' => ['gzencode-data', gzencode('gzencode-data'), 'gzencode'];
        yield 'gzdeflate' => ['gzdeflate-data', gzdeflate('gzdeflate-data'), 'gzdeflate'];
        yield 'not encoded data stays as-is' => ['random string', 'random string', 'gzdeflate'];
    }

    #[DataProvider('decodeProvider')]
    public function testDecode(string $expected, string $value, string $encoder): void {
        $this->assertSame($expected, Value::converter($value, $encoder, 'view'));
    }

    public function testPostedNewlines(): void {
        $this->assertSame("a\nb", Value::posted("a\r\nb"));
        $this->assertSame("a\nb", Value::posted("a\r\nb", "x\ny"));
        $this->assertSame("a\r\nb", Value::posted("a\r\nb", "x\r\ny"));
        $this->assertSame("a\nb\r\nc\rd", Value::posted("a\r\nb\r\nc\r\nd", "a\nb\r\nc\rd"));
    }

    public function testPostedName(): void {
        $this->assertSame("x\ny", Value::postedName('xy', "x\ny"));
        $this->assertSame("x\0y\xff", Value::postedName("x\u{FFFD}y\u{FFFD}", "x\0y\xff"));
        $this->assertSame('"a" & <b>', Value::postedName('"a" & <b>', '"a" & <b>'));
        $this->assertSame('renamed', Value::postedName('renamed', "x\ny"));
        $this->assertSame('new', Value::postedName('new', ''));
    }

    public function testIsEditable(): void {
        $this->assertTrue(Value::isEditable('plain text, čšž'));
        $this->assertTrue(Value::isEditable("tabs\tand\nnew lines"));
        $this->assertFalse(Value::isEditable("\x00\x01\xff\xfe"));
        $this->assertFalse(Value::isEditable("\x01\x00\x08"));
        // Compressed bytes are binary, but the form decompresses them with the converter.
        $this->assertFalse(Value::isEditable((string) gzcompress('text')));
        $this->assertTrue(Value::isEditable((string) gzcompress('text'), 'gzcompress'));
    }

    public function testUnserializeArray(): void {
        $this->assertSame('{"a":1,"b":[2,3]}', Value::unserialize(serialize(['a' => 1, 'b' => [2, 3]])));
    }

    /**
     * @throws JsonException
     */
    public function testUnserializeObjectWithoutCreatingIt(): void {
        UnserializeProbe::$woken = false;
        $object = new UnserializeProbe();
        $object->self = $object;

        $this->assertSame(
            ['__class' => UnserializeProbe::class, 'visible' => 1, 'self' => '*RECURSION*'],
            json_decode((string) Value::unserialize(serialize($object)), true, 512, JSON_THROW_ON_ERROR),
        );
        $this->assertFalse(UnserializeProbe::$woken);
    }

    public function testUnserializeProtectedAndPrivateProperties(): void {
        $serialized = 'O:3:"Foo":3:{s:1:"a";i:1;s:4:"'."\0*\0".'b";i:2;s:6:"'."\0Foo\0".'c";i:3;}';

        $this->assertSame('{"__class":"Foo","a":1,"b":2,"c":3}', Value::unserialize($serialized));
    }

    public function testUnserializeIgnoresOtherValues(): void {
        $this->assertNull(Value::unserialize('hello'));
        $this->assertNull(Value::unserialize(serialize(false)));
        $this->assertNull(Value::unserialize(serialize(5)));
        $this->assertNull(Value::unserialize('a:1:{broken'));
        $this->assertNull(Value::json('scalar'));
    }
}

final class UnserializeProbe {
    public static bool $woken = false;

    public int $visible = 1;

    public ?UnserializeProbe $self = null;

    public function __wakeup(): void {
        self::$woken = true;
    }
}
