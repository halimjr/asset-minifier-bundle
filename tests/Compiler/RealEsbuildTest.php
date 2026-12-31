<?php

namespace HalimJr\AssetMinifierBundle\Tests\Compiler;

use HalimJr\AssetMinifierBundle\Binary\EsbuildBinary;
use HalimJr\AssetMinifierBundle\Compiler\EsbuildCompiler;
use HalimJr\AssetMinifierBundle\Exception\BinaryDownloadException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\MappedAsset;

/**
 * Runs the real esbuild binary, downloading it once to the system temp directory.
 */
class RealEsbuildTest extends TestCase
{
    private static EsbuildBinary $binary;

    /** @var AbstractLogger&object{messages: list<string>} */
    private AbstractLogger $logger;

    public static function setUpBeforeClass(): void
    {
        self::$binary = new EsbuildBinary(sys_get_temp_dir() . '/asset-minifier-bundle-tests');

        if (self::$binary->isAvailable()) {
            return;
        }

        try {
            self::$binary->download();
        } catch (BinaryDownloadException $e) {
            if (getenv('CI')) {
                throw $e;
            }
            self::markTestSkipped('esbuild could not be downloaded: ' . $e->getMessage());
        }
    }

    protected function setUp(): void
    {
        $this->logger = new class extends AbstractLogger {
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = (string) $message;
            }
        };
    }

    private function minify(string $path, string $content, bool $sourceMaps = false, ?string $target = null, ?EsbuildBinary $binary = null): string
    {
        $compiler = new EsbuildCompiler($binary ?? self::$binary, sourceMaps: $sourceMaps, logger: $this->logger, target: $target);

        return trim($compiler->compile(
            $content,
            new MappedAsset($path, '/project/assets/' . $path, $path),
            $this->createStub(AssetMapperInterface::class)
        ));
    }

    public function testMinifiesModules(): void
    {
        $result = $this->minify('app.js', "import './a.js';\n// comment\nconst longName = 1;\nexport function run() { return longName + longName; }\n");

        $this->assertStringStartsWith('import"./a.js";', $result);
        $this->assertStringContainsString('export function run(', $result);
        $this->assertStringNotContainsString('longName', $result);
        $this->assertSame([], $this->logger->messages);
    }

    public function testKeepsGlobalsOfClassicScripts(): void
    {
        $result = $this->minify('legacy.js', "var state = 1;\nfunction openMenu(target) { target.hidden = false; }\n");

        $this->assertStringContainsString('function openMenu(', $result);
        $this->assertStringContainsString('var state', $result);
    }

    public function testDoesNotTurnUmdLibrariesIntoModules(): void
    {
        $result = $this->minify('lib.js', '(function (root, factory) { if (typeof module === "object" && module.exports) module.exports = factory(); else root.Lib = factory(); })(this, function () { return { a: 1 }; });');

        $this->assertStringNotContainsString('export default', $result);
        $this->assertStringContainsString('.Lib=', $result);
    }

    public function testSourceMapsAreReproducible(): void
    {
        $first = $this->minify('js/app.js', 'export const a = 1;', sourceMaps: true);

        $this->assertSame($first, $this->minify('js/app.js', 'export const a = 1;', sourceMaps: true));

        $map = json_decode(base64_decode(substr($first, strrpos($first, 'base64,') + 7)), true);
        $this->assertSame(['js/app.js'], $map['sources']);
    }

    public function testTargetLimitsSyntax(): void
    {
        $js  = 'export const pick = (a, b) => a !== null && a !== undefined ? a : b;';
        $css = '.a { top: 0; right: 0; bottom: 0; left: 0; }';

        $this->assertStringContainsString('??', $this->minify('a.js', $js));
        $this->assertStringNotContainsString('??', $this->minify('a.js', $js, target: 'es2019'));
        $this->assertStringNotContainsString('inset', $this->minify('a.css', $css, target: 'es2019,safari14'));
    }

    public function testKeepsTransparentColorsAsRgba(): void
    {
        $this->assertSame('.a{color:rgba(255,0,0,.5)}', $this->minify('a.css', '.a { color: #ff000080; }'));
    }

    public function testLogsProblemsInCssThatStillMinifies(): void
    {
        $this->assertNotSame('', $this->minify('a.css', '.a { color: red;'));
        $this->assertCount(1, $this->logger->messages);
        $this->assertStringContainsString('esbuild reported problems in "/project/assets/a.css"', $this->logger->messages[0]);
    }

    public function testServesOriginalOnSyntaxErrorWithoutRetrying(): void
    {
        $binary = $this->createMock(EsbuildBinary::class);
        $binary->method('isAvailable')->willReturn(true);
        $binary->expects($this->once())->method('getPath')->willReturn(self::$binary->getPath());

        $this->assertSame('const x = ;', $this->minify('broken.js', 'const x = ;', binary: $binary));
        $this->assertCount(1, $this->logger->messages);
        $this->assertStringContainsString('broken.js:1:10', $this->logger->messages[0]);
    }

    public function testRetriesOnceWhenEsbuildCannotRun(): void
    {
        $binary = $this->createMock(EsbuildBinary::class);
        $binary->method('isAvailable')->willReturn(true);
        $binary->expects($this->exactly(2))->method('getPath')
            ->willReturnOnConsecutiveCalls('/nonexistent/esbuild', self::$binary->getPath());

        $this->assertSame('let a=1;', $this->minify('a.js', 'let a = 1;', binary: $binary));
        $this->assertSame([], $this->logger->messages);
    }

    public function testKeepsUnicodeTextAsIs(): void
    {
        $text = 'বাংলা লেখা 🎉 日本語 é ا‍ب';

        $this->assertSame("let a=\"$text\";", $this->minify('বাংলা.js', "let a = '$text';"));
        $this->assertSame([], $this->logger->messages);
    }

    public function testKeepsEscapesInAsciiFilesAndCss(): void
    {
        $this->assertSame('let a="\u2192";', $this->minify('a.js', 'let a = "\u2192";'));
        $this->assertSame('.a:before{content:"\e900"}', $this->minify('a.css', '.a::before { content: "\e900"; }'));
    }

    public function testDoesNotCorruptFilesThatAreNotUtf8(): void
    {
        $latin1 = "const a = 'caf\xE9';";

        $this->assertSame($latin1, $this->minify('a.js', $latin1));
        $this->assertStringContainsString('not valid UTF-8', $this->logger->messages[0]);
    }

    public function testHandlesLargeFiles(): void
    {
        $content = '';
        for ($i = 0; $i < 20000; ++$i) {
            $content .= "export function f$i(first, second) { return first + second + 'লেখা $i'; }\n";
        }

        $result = $this->minify('large.js', $content);

        $this->assertStringStartsWith('export function f0(', $result);
        $this->assertStringContainsString('লেখা 19999', $result);
        $this->assertSame(20000, substr_count($result, 'export function'));
    }
}
