<?php

declare(strict_types=1);

namespace App\Tests\Unit\Processing;

use App\Processing\BuiltAsset;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BuiltAssetTest extends TestCase
{
    #[DataProvider('builtFiles')]
    public function testReplacesTheBuildHash(string $file, string $expected): void
    {
        self::assertSame($expected, BuiltAsset::name($file));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function builtFiles(): iterable
    {
        yield 'Vite' => ['https://shop.example.com/assets/index-BkD2x9Qe.js', '/assets/index-<hash>.js'];
        yield 'Vite, no digit' => ['/assets/index-BKdxQETw.js', '/assets/index-<hash>.js'];
        yield 'Vite, separators in the hash' => ['/assets/index-D_x-9aBc.js', '/assets/index-<hash>.js'];
        yield 'Vite, hash starting with a separator' => ['/assets/index--BkD2x9Q.js', '/assets/index-<hash>.js'];
        yield 'Vite, legacy' => ['/assets/index-legacy-BkD2x9Qe.js', '/assets/index-legacy-<hash>.js'];
        yield 'Vite 2, hex' => ['/assets/index.3f9a1c2b.js', '/assets/index.<hash>.js'];
        yield 'webpack, 4 hex' => ['chunk.8f3e.min.js', 'chunk.<hash>.min.js'];
        yield 'webpack, 8 hex' => ['/static/js/main.3f9a1c2b.chunk.js', '/static/js/main.<hash>.chunk.js'];
        yield 'webpack, chunk number' => ['/static/js/787.28cb0dcd.chunk.js', '/static/js/787.<hash>.chunk.js'];
        yield 'webpack, 16 hex' => ['/_next/static/chunks/main-app-8f3e1a2b3c4d5e6f.js', '/_next/static/chunks/main-app-<hash>.js'];
        yield 'webpack, 20 hex' => ['/js/app.8f3e1a2b3c4d5e6f7a8b.js', '/js/app.<hash>.js'];
        yield 'webpack, only a hash' => ['/js/8f3e1a2b3c4d5e6f7a8b.js', '/js/<hash>.js'];
        yield 'Rollup, base64' => ['dist/entry-CqW3_zK1.mjs', 'dist/entry-<hash>.mjs'];
        yield 'Rollup, hex' => ['dist/entry-3f9a1c2b.cjs', 'dist/entry-<hash>.cjs'];
        yield 'upper-case hex, 8 characters' => ['/assets/app-AB12CD34.js', '/assets/app-<hash>.js'];
        yield 'upper-case hex, 4 characters' => ['chunk.8F3E.min.js', 'chunk.<hash>.min.js'];
        yield 'upper-case hex, only a hash' => ['/js/8F3E1A2B3C4D5E6F7A8B.js', '/js/<hash>.js'];
        yield 'Rollup, base36' => ['dist/entry-k3j9x2ab.js', 'dist/entry-<hash>.js'];
        yield 'esbuild' => ['/chunk-7P6ASYW6.js', '/chunk-<hash>.js'];
        yield 'AssetMapper' => ['/assets/app-S6wRaKb.js', '/assets/app-<hash>.js'];
        yield 'query string' => ['app-3f9a1c2b.js?v=12', 'app-<hash>.js'];
    }

    #[DataProvider('ordinaryFiles')]
    public function testLeavesOrdinaryNames(string $file): void
    {
        self::assertNull(BuiltAsset::name($file));
    }

    /**
     * @return iterable<array{string}>
     */
    public static function ordinaryFiles(): iterable
    {
        foreach ([
            '', 'app.js', 'app.min.js', 'app-settings.js', 'user-dashboard.js', 'jquery-3.7.1.js', 'jquery-3.7.1.min.js',
            'polyfills-es2015.js', 'app-v1-beta2.js', 'noble-ed25519.js', 'report-20240115.js', 'banner-1024x768.js',
            'admin-UserList.js', 'admin-Settings.js', 'admin-MyModule.js', 'page-facade.js', 'page-FACADE.js', 'noble-ED25519.js', 'A1B2.js', 'UserList.js', 'BkD2x9Qe.js', 'a1b2.js',
            'src/Order-3f9a1c2b.php', 'App\Order\Checkout', 'node:internal/process/task_queues', '<anonymous>',
        ] as $file) {
            yield "file: $file" => [$file];
        }
    }

    public function testRemovesHostsAndQueryStringsOfAssetsOnly(): void
    {
        self::assertSame('/js/app.js', BuiltAsset::path('https://cdn.example.com:8443/js/app.js?v=1#x'));
        self::assertSame('/js/app.js', BuiltAsset::path('/js/app.js?v=1'));
        self::assertSame('/srv/C#/what?/a.py', BuiltAsset::path('/srv/C#/what?/a.py'));
    }

    #[DataProvider('functions')]
    public function testKeepsReadableFunctionNames(string $function, string $expected): void
    {
        self::assertSame($expected, BuiltAsset::readableFunction($function));
    }

    /**
     * @return iterable<array{string, string}>
     */
    public static function functions(): iterable
    {
        yield ['', ''];
        yield ['?', ''];
        yield ['t', ''];
        yield ['$e', ''];
        yield ['Object.t', ''];
        yield ['new t', ''];
        yield ['async r', ''];
        yield ['a/<', ''];
        yield ['HTMLButtonElement.<anonymous>', ''];
        yield ['pay', 'pay'];
        yield ['submitCheckout', 'submitCheckout'];
        yield ['t.render', 'render'];
        yield ['n.a [as onClick]', 'onClick'];
        yield ['HTMLButtonElement.dispatch', 'HTMLButtonElement.dispatch'];
    }
}
