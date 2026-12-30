<?php

declare(strict_types=1);

namespace App\Tests\Unit\Processing;

use App\Processing\Grouper;
use PHPUnit\Framework\TestCase;

final class GrouperTest extends TestCase
{
    public function testGroupsByTypeAndInAppFramesIgnoringLineNumbers(): void
    {
        $grouper = new Grouper();
        $first = EventFactory::normalized(EventFactory::exception('TypeError', 'id 1 missing', [
            ['module' => 'vendor/lib', 'function' => 'call', 'lineno' => 1, 'in_app' => false],
            ['module' => 'app/orders', 'function' => 'load', 'lineno' => 10, 'in_app' => true],
        ]));
        $second = EventFactory::normalized(EventFactory::exception('TypeError', 'id 2 missing', [
            ['module' => 'vendor/lib', 'function' => 'other', 'lineno' => 99, 'in_app' => false],
            ['module' => 'app/orders', 'function' => 'load', 'lineno' => 12, 'in_app' => true],
        ]));

        self::assertSame(['type:TypeError', 'frame:app/orders|load'], $grouper->parts($first));
        self::assertSame($grouper->fingerprint($first), $grouper->fingerprint($second));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $grouper->fingerprint($first));
    }

    public function testFallsBackToAllFramesWithoutInAppOnes(): void
    {
        $event = EventFactory::normalized(EventFactory::exception('Error', 'x', [
            ['filename' => 'lib.js', 'function' => 'a'],
            ['abs_path' => '/srv/app/b.js', 'function' => 'b'],
        ]));

        self::assertSame(['type:Error', 'frame:lib.js|a', 'frame:/srv/app/b.js|b'], (new Grouper())->parts($event));
    }

    public function testUsesNormalizedValueWhenThereAreNoFrames(): void
    {
        $event = EventFactory::normalized(EventFactory::exception('Error', 'Timeout after 30s on 0xdeadbeef', []));

        self::assertSame(['type:Error', 'value:Timeout after <num>s on <hex>'], (new Grouper())->parts($event));
    }

    public function testFallsBackToTheMessageTemplate(): void
    {
        $grouper = new Grouper();
        $a = EventFactory::normalized(['message' => 'User 12 not found in "eu" (9ec79c33-ec99-42ab-8353-589fcb2e04dc)']);
        $b = EventFactory::normalized(['message' => 'User 99 not found in \'us\' (1ec79c33-ec99-42ab-8353-589fcb2e04dc)']);

        self::assertSame(['message:User <num> not found in <str> (<uuid>)'], $grouper->parts($a));
        self::assertSame($grouper->fingerprint($a), $grouper->fingerprint($b));
    }

    public function testFallsBackToThePlatformForEmptyEvents(): void
    {
        self::assertSame(['empty:python'], (new Grouper())->parts(EventFactory::normalized(['platform' => 'python', 'exception' => [['value' => null]]])));
    }

    public function testGroupsTheSameErrorFromTwoFrontendBuilds(): void
    {
        $grouper = new Grouper();
        $first = EventFactory::normalized(EventFactory::exception('TypeError', 'x', [
            ['filename' => 'https://shop.example.com/assets/vendor-3f2a.js', 'function' => 't', 'lineno' => 1, 'colno' => 48211, 'in_app' => true],
            ['filename' => 'https://shop.example.com/assets/index-BkD2x9Qe.js', 'function' => 't.submitCheckout', 'lineno' => 1, 'colno' => 1022, 'in_app' => true],
        ]));
        $second = EventFactory::normalized(EventFactory::exception('TypeError', 'x', [
            ['filename' => 'https://cdn.example.com/assets/vendor-9c1d.js?v=2', 'function' => 'Qe', 'lineno' => 2, 'colno' => 5, 'in_app' => true],
            ['filename' => 'https://cdn.example.com/assets/index-D_x-9aBc.js', 'function' => 'n.submitCheckout', 'lineno' => 3, 'colno' => 7, 'in_app' => true],
        ]));

        self::assertSame(['type:TypeError', 'frame:/assets/vendor-<hash>.js|', 'frame:/assets/index-<hash>.js|submitCheckout'], $grouper->parts($first));
        self::assertSame($grouper->fingerprint($first), $grouper->fingerprint($second));
        self::assertNotSame($grouper->previousFingerprint($first), $grouper->previousFingerprint($second));
        self::assertSame('https://shop.example.com/assets/index-BkD2x9Qe.js', $first->exceptions[0]['frames'][1]['filename']);
    }

    public function testAddsTheMessageWhenTheFailingBuiltFrameHasNoReadableName(): void
    {
        $grouper = new Grouper();
        $minified = ['filename' => '/assets/index-BkD2x9Qe.js', 'function' => 't'];
        $named = ['filename' => '/assets/index-BkD2x9Qe.js', 'function' => 'submitCheckout'];
        $native = ['filename' => '<anonymous>', 'function' => 'JSON.parse'];

        self::assertSame(['type:Error', 'frame:/assets/index-<hash>.js|', 'value:Order <num> failed'], $grouper->parts(EventFactory::normalized(EventFactory::exception('Error', 'Order 12 failed', [$minified]))));
        self::assertSame(
            ['type:Error', 'frame:/assets/index-<hash>.js|submitCheckout', 'frame:/assets/index-<hash>.js|', 'frame:<anonymous>|JSON.parse', 'value:Order <num> failed'],
            $grouper->parts(EventFactory::normalized(EventFactory::exception('Error', 'Order 12 failed', [$named, $minified, $native]))),
        );
    }

    public function testKeepsMinifiedFunctionsInDifferentBuiltFilesApart(): void
    {
        $grouper = new Grouper();
        $fingerprint = static fn (string $file, string $function): string => $grouper->fingerprint(
            EventFactory::normalized(EventFactory::exception('TypeError', 'x is undefined', [['filename' => $file, 'function' => $function]])),
        );

        self::assertNotSame($fingerprint('checkout-3f9a1c2b.js', 't'), $fingerprint('profile-9c1d4e5f.js', 't'));
        self::assertSame($fingerprint('checkout-3f9a1c2b.js', 't'), $fingerprint('checkout-9c1d4e5f.js', 'n'));
    }

    public function testKeepsOrdinaryFramesApart(): void
    {
        $grouper = new Grouper();
        $fingerprints = [];
        foreach ([
            ['filename' => 'assets/app-settings.js', 'function' => 'a'],
            ['filename' => 'assets/app-settings.js', 'function' => 'b'],
            ['filename' => 'assets/user-dashboard.js', 'function' => 'a'],
            ['filename' => 'assets/jquery-3.7.1.js', 'function' => 'a'],
            ['filename' => 'assets/jquery-3.6.0.js', 'function' => 'a'],
            ['filename' => 'src/Order.php', 'module' => 'App\Order', 'function' => 'a'],
            ['filename' => '/srv/app/orders.js', 'module' => 'orders', 'function' => 'a'],
        ] as $frame) {
            $event = EventFactory::normalized(EventFactory::exception('Error', 'x', [$frame]));
            self::assertSame($grouper->previousFingerprint($event), $grouper->fingerprint($event));
            $fingerprints[] = $grouper->fingerprint($event);
        }

        self::assertSame($fingerprints, array_values(array_unique($fingerprints)));
    }

    public function testKeepsClientFingerprintsOfBuiltFiles(): void
    {
        $grouper = new Grouper();
        $exception = EventFactory::exception('Error', 'x', [['filename' => 'app-3f9a1c2b.js', 'function' => 'pay']]);
        $custom = EventFactory::normalized($exception + ['fingerprint' => ['app-3f9a1c2b.js']]);
        $expanded = EventFactory::normalized($exception + ['fingerprint' => ['{{ default }}', 'eu']]);

        self::assertSame(['custom:app-3f9a1c2b.js'], $grouper->parts($custom));
        self::assertSame($grouper->previousFingerprint($custom), $grouper->fingerprint($custom));
        self::assertSame(['type:Error', 'frame:app-<hash>.js|pay', 'custom:eu'], $grouper->parts($expanded));
    }

    public function testPreviousFingerprintKeepsTheOldRule(): void
    {
        $event = EventFactory::normalized(EventFactory::exception('Error', 'x', [['filename' => 'https://a.example.com/app-3f9a1c2b.js?v=1', 'function' => 't']]));

        self::assertSame(hash('sha256', "type:Error\nframe:https://a.example.com/app-3f9a1c2b.js?v=1|t"), (new Grouper())->previousFingerprint($event));
    }

    public function testHonoursCustomFingerprints(): void
    {
        $grouper = new Grouper();
        $custom = EventFactory::normalized(['message' => 'a', 'fingerprint' => ['payments', 'timeout']]);
        $expanded = EventFactory::normalized(['message' => 'a', 'fingerprint' => ['{{ default }}', 'eu']]);
        $compact = EventFactory::normalized(['message' => 'a', 'fingerprint' => ['{{default}}']]);

        self::assertSame(['custom:payments', 'custom:timeout'], $grouper->parts($custom));
        self::assertSame(['message:a', 'custom:eu'], $grouper->parts($expanded));
        self::assertSame(['message:a'], $grouper->parts($compact));
    }
}
