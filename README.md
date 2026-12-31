# Asset Minifier Bundle

A companion bundle for [Symfony Asset Mapper](https://symfony.com/doc/current/frontend/asset_mapper.html) that automatically minifies your JavaScript and CSS using [esbuild](https://esbuild.github.io/) — with no Node.js, no npm, and no build pipeline to configure.

Asset Mapper already handles import maps, cache-busting hashes, and ES module loading. This bundle completes the picture by shrinking your JS and CSS before they ship.

## Why this bundle?

Symfony Asset Mapper is deliberately free of Node.js tooling. But without a minification step, your JavaScript and CSS ship as readable source — comments, whitespace, and verbose names included. This bundle fills that gap by running each JS and CSS file through esbuild at compile time, using a self-contained binary that PHP downloads and manages for you.

No `package.json`. No `node_modules`. No extra tooling to maintain.

## What it minifies

- **JavaScript** — whitespace removal, comment stripping, identifier mangling, dead-code elimination
- **CSS** — whitespace removal, comment stripping, shorthand merging (e.g. `margin-top/right/bottom/left` → `margin`). Colors with transparency stay as `rgba()` instead of becoming 8-digit hex (`#rrggbbaa`), which older browsers don't support. Opaque colors are shortened, e.g. `hsl(120, 100%, 50%)` → `#0f0`
- **Vendor assets are skipped** in both cases — pre-minified packages from your importmap pass through untouched
- Works out of the box with [`symfonycasts/tailwind-bundle`](https://github.com/symfonycasts/tailwind-bundle) — Tailwind compiles first, then esbuild minifies the output

## Requirements

- PHP 8.1+
- `ext-openssl`, `ext-phar` and `ext-zlib` (enabled by default in standard PHP builds)
- Symfony 6.3, 7.x, or 8.x with `symfony/asset-mapper`

## Installation

```bash
composer require halimjr/asset-minifier-bundle
```

Register the bundle in `config/bundles.php`:

```php
return [
    // ...
    HalimJr\AssetMinifierBundle\AssetMinifierBundle::class => ['all' => true],
];
```

That's the entire setup. On the next `php bin/console asset-map:compile`, the esbuild binary is downloaded automatically and all your JavaScript and CSS assets are minified.

## Benchmarks

Measured on a real Symfony application with 45 Stimulus controllers:

| File | Original | Minified | Reduction |
|---|---|---|---|
| `main_controller.js` | 66.8 KB | 38.7 KB | **42%** |
| `list_controller.js` | 27.1 KB | 16.2 KB | **40%** |
| `detail_controller.js` | 20.1 KB | 11.8 KB | **41%** |
| `sync_controller.js` | 16.2 KB | 9.4 KB | **42%** |
| `alert_controller.js` | 14.3 KB | 8.5 KB | **41%** |
| **Total (45 controllers)** | **419 KB** | **308 KB** | **~42%** |

Minification includes whitespace removal, comment stripping, and identifier mangling (local variable names shortened to single characters).

## How it works

The bundle registers a compiler with Symfony Asset Mapper's pipeline via `AssetCompilerInterface`. During compilation, each JS and CSS file is piped through esbuild, which performs:

**JavaScript** (`--minify`):
- Whitespace and comment removal
- Identifier mangling — local variable names are shortened to single characters. Global functions and variables in classic (non-module) scripts keep their names, so inline handlers and UMD libraries keep working
- Dead-code elimination — unreachable branches are removed
- Non-English text (e.g. `বাংলা`) is kept as is instead of being turned into longer `\u` escapes

**CSS** (`--minify --supported:hex-rgba=false`):
- Whitespace and comment removal
- Shorthand merging — e.g. four `margin-*` declarations collapsed into one
- Colors with transparency stay as `rgba()` and are never written as 8-digit hex (`#rrggbbaa`), avoiding compatibility issues with older browsers. Opaque colors, including `hsl()`, are shortened to the smallest form (e.g. `#0f0`)

The esbuild binary (~5 MB compressed) is downloaded once from the npm registry and cached in `var/esbuild/`. It is version-pinned by the bundle and re-downloaded automatically when you upgrade to a bundle version that ships a newer esbuild release.

**Binary trust model.** The download uses HTTPS with TLS peer verification. For the default esbuild version, the tarball is checked against SHA-512 hashes pinned in the bundle's source, so a compromised registry can't supply a matching hash. For a custom `esbuild_version`, the hash comes from the npm registry metadata API. If the hash does not match, or the download is incomplete, it is rejected and the binary is never written to disk.

**Vendor assets are intentionally skipped.** Pre-minified packages managed via importmap (e.g. `@hotwired/stimulus`, `apexcharts`) pass through untouched.

**Stimulus controllers are safe.** The bundle runs after Symfony's `JavaScriptImportPathCompiler`, so import paths are resolved and registered in the importmap before minification occurs. Method names used in `data-action` attributes are not mangled.

**Tailwind CSS users.** If you use `symfonycasts/tailwind-bundle`, it runs at a higher compiler priority than this bundle. Tailwind compiles your CSS first, and esbuild minifies the output. No configuration needed.

## Configuration

No configuration is required for standard use. The following options are available if you need them:

```yaml
# config/packages/asset_minifier.yaml
asset_minifier:
    esbuild_version: '0.28.2'  # pin to a specific esbuild version
    binary_path: null           # use a pre-existing binary instead of downloading
    source_maps: false          # set to true to embed inline source maps for production debugging
    minify_js: true             # set to false to skip JS minification
    minify_css: true            # set to false to skip CSS minification
    target: null                # oldest browsers to support, e.g. 'es2020,safari14'
```

### Browser support

By default, esbuild may shorten code using the newest syntax, such as `??` in JavaScript or `inset` in CSS. If you support older browsers, set `target` to a comma-separated list of [esbuild targets](https://esbuild.github.io/api/#target). An `es` version only affects JavaScript, so add a browser version to cover CSS too:

```yaml
asset_minifier:
    target: 'es2020,safari14'
```

Clear the cache after changing any of these options, so that already compiled assets are minified again.

### Source maps

When `source_maps: true`, an inline source map is appended to each minified file. This lets you see original variable names and line numbers in browser DevTools, which is useful for debugging production issues without deploying unminified code.

Note that inline source maps increase file size. For most projects the trade-off is worth it in staging environments; in production, leave it disabled (the default).

`binary_path` is useful in environments where downloading from the npm registry is restricted, or when you manage the esbuild binary through your own provisioning (e.g. system packages, CI cache layers, Docker images).

### When a file can't be minified

If esbuild can't minify a file (for example because of a syntax error), the file is served unminified and the build continues. A warning with esbuild's error, including the file, line and column, is sent to your logger. Files that aren't valid UTF-8 are also served unminified, because esbuild would damage their special characters. Problems that don't stop minification, such as a missing `}` in CSS, are logged as warnings too:

```
[WARNING] [AssetMinifier] esbuild could not minify
  "/app/assets/controllers/search_controller.js" — serving unminified.
  If the file itself is fine, clear the cache to try again.
X [ERROR] The symbol "q" has already been declared

    controllers/search_controller.js:139:10:
```

## Commands

| Command | Description |
|---|---|
| `asset-minifier:download` | Downloads the esbuild binary for the current platform |
| `asset-minifier:download --dry-run` | Previews what would be downloaded without downloading |

## Deployment

### GitHub Actions

```yaml
- name: Install PHP dependencies
  run: composer install --no-dev --optimize-autoloader

- name: Download esbuild
  run: php bin/console asset-minifier:download --env=prod

- name: Compile assets
  run: php bin/console asset-map:compile --env=prod
```

### GitLab CI

```yaml
deploy:
  script:
    - composer install --no-dev --optimize-autoloader
    - php bin/console asset-minifier:download --env=prod
    - php bin/console asset-map:compile --env=prod
    - php bin/console cache:clear --env=prod
```

### Docker

If your container's application directory is read-only, `var/esbuild/` cannot be written at runtime. Download the binary during the image build step instead:

```dockerfile
RUN composer install --no-dev --optimize-autoloader
RUN php bin/console asset-minifier:download --env=prod
RUN php bin/console asset-map:compile --env=prod
```

Alternatively, place the binary at a writable or pre-provisioned path and tell the bundle where it is:

```yaml
# config/packages/prod/asset_minifier.yaml
asset_minifier:
    binary_path: /usr/local/bin/esbuild
```

When `binary_path` is set, the bundle uses that binary directly and never attempts a download.

### General deploy script

```bash
composer install --no-dev --optimize-autoloader
php bin/console asset-minifier:download --env=prod
php bin/console asset-map:compile --env=prod
php bin/console cache:clear --env=prod
```

The download command is idempotent — it does nothing if the correct binary version is already present. You can safely run it on every deploy.

Add the binary directory to `.gitignore`:

```
/var/esbuild/
```

## Supported platforms

| OS | x86\_64 | arm64 |
|---|---|---|
| Linux | ✓ | ✓ |
| macOS | ✓ | ✓ |
| Windows | ✓ | ✓ |

## Contributing

Bug reports and pull requests are welcome at [github.com/halimjr/asset-minifier-bundle](https://github.com/halimjr/asset-minifier-bundle).

## License

MIT — see [LICENSE](LICENSE).
