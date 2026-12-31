<?php

namespace HalimJr\AssetMinifierBundle\Compiler;

use HalimJr\AssetMinifierBundle\Binary\EsbuildBinary;
use HalimJr\AssetMinifierBundle\Binary\EsbuildRunner;
use HalimJr\AssetMinifierBundle\Exception\EsbuildTimeoutException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\AssetMapper\AssetMapperInterface;
use Symfony\Component\AssetMapper\Compiler\AssetCompilerInterface;
use Symfony\Component\AssetMapper\MappedAsset;

/**
 * Minifies JavaScript and CSS assets using esbuild.
 *
 * Registered with priority -100 so it always runs after Symfony's
 * JavaScriptImportPathCompiler, which must resolve import paths first.
 *
 * When esbuild fails (syntax error, crash, timeout, etc.) the compiler logs a
 * warning with the error output and returns the original unminified content so
 * the build always completes — no file blocks the others.
 */
class EsbuildCompiler implements AssetCompilerInterface
{
    private const TIMEOUT = 30;

    private bool $initialized = false;

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly EsbuildBinary $binary,
        private readonly bool $sourceMaps = false,
        private readonly bool $minifyJs = true,
        private readonly bool $minifyCss = true,
        ?LoggerInterface $logger = null,
        private readonly ?string $target = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function supports(MappedAsset $asset): bool
    {
        if ($asset->isVendor) {
            return false;
        }

        return match ($asset->publicExtension) {
            'js'  => $this->minifyJs,
            'css' => $this->minifyCss,
            default => false,
        };
    }

    public function compile(string $content, MappedAsset $asset, AssetMapperInterface $assetMapper): string
    {
        if (!$this->initialized) {
            if (!$this->binary->isAvailable()) {
                $this->binary->download();
            }
            $this->initialized = true;
        }

        // esbuild would replace every invalid byte with U+FFFD.
        if (!preg_match('//u', $content)) {
            $this->logger->warning(sprintf(
                '[AssetMinifier] "%s" is not valid UTF-8 — serving unminified. Save the file as UTF-8 to minify it.',
                $asset->sourcePath,
            ));

            return $content;
        }

        [$output, $messages] = $this->runEsbuild($this->arguments($asset, $content), $content);

        if ($output === null) {
            $this->logger->warning(sprintf(
                '[AssetMinifier] esbuild could not minify "%s" — serving unminified. '
                . 'If the file itself is fine, clear the cache to try again.%s',
                $asset->sourcePath,
                $messages !== '' ? "\n" . $messages : ' (no error details from esbuild)',
            ));

            // Always degrade gracefully; a minification failure must never
            // block the rest of the build.
            return $content;
        }

        if ($messages !== '') {
            $this->logger->warning(sprintf(
                "[AssetMinifier] esbuild reported problems in \"%s\":\n%s",
                $asset->sourcePath,
                $messages,
            ));
        }

        return $output;
    }

    /**
     * @return list<string>
     */
    private function arguments(MappedAsset $asset, string $content): array
    {
        $ext = $asset->publicExtension;

        // No --format here: "esm" renames top-level functions and turns UMD libraries into
        // modules, which breaks files loaded with a classic <script> tag.
        $args = [
            '--minify',
            '--log-level=warning',
            '--loader=' . $ext,
            // Content is piped through stdin; a fixed name keeps source maps, and so the asset's digest, stable.
            '--sourcefile=' . $asset->logicalPath,
            // Do not pick up a tsconfig.json from the working directory.
            '--tsconfig-raw={}',
        ];

        if ('css' === $ext) {
            $args[] = '--supported:hex-rgba=false';
        } elseif (preg_match('/[^\x00-\x7F]/', $content)) {
            // Keep non-English text as is instead of writing longer \u escapes. Files that are
            // pure ASCII stay so, as does CSS, where icon fonts rely on escapes.
            $args[] = '--charset=utf8';
        }

        if ($this->target !== null) {
            $args[] = '--target=' . $this->target;
        }

        if ($this->sourceMaps) {
            $args[] = '--sourcemap=inline';
        }

        return $args;
    }

    /**
     * Runs esbuild, retrying once if it fails without reporting an error in the file (e.g. a crash),
     * because Asset Mapper caches the result.
     *
     * @param list<string> $args
     *
     * @return array{?string, string} The minified output (null on failure) and esbuild's messages
     */
    private function runEsbuild(array $args, string $content, bool $retry = true): array
    {
        try {
            [$exitCode, $output, $messages] = EsbuildRunner::run([$this->binary->getPath(), ...$args], $content, self::TIMEOUT);
            $messages = trim($messages);

            if ($exitCode === 0) {
                return [$output, $messages];
            }
        } catch (EsbuildTimeoutException $e) {
            return [null, $e->getMessage()];
        } catch (\RuntimeException $e) {
            $messages = $e->getMessage();
        }

        if ($retry && !str_contains($messages, '[ERROR]')) {
            return $this->runEsbuild($args, $content, false);
        }

        return [null, $messages];
    }
}
