<?php

declare(strict_types=1);

namespace App\Processing;

final class Grouper
{
    private const array DEFAULT_MARKERS = ['{{ default }}', '{{default}}'];

    public function fingerprint(NormalizedEvent $event): string
    {
        return self::hash($this->parts($event));
    }

    /**
     * The fingerprint from before build hashes were ignored, used to find issues stored under it.
     */
    public function previousFingerprint(NormalizedEvent $event): string
    {
        return self::hash($this->parts($event, true));
    }

    /**
     * @return list<string>
     */
    public function parts(NormalizedEvent $event, bool $previousRule = false): array
    {
        if (null === $event->fingerprint) {
            return $this->defaultParts($event, $previousRule);
        }

        $parts = [];
        foreach ($event->fingerprint as $part) {
            if (\in_array($part, self::DEFAULT_MARKERS, true)) {
                array_push($parts, ...$this->defaultParts($event, $previousRule));
            } else {
                $parts[] = 'custom:'.$part;
            }
        }

        return $parts;
    }

    /**
     * @param list<string> $parts
     */
    private static function hash(array $parts): string
    {
        return hash('sha256', implode("\n", $parts));
    }

    /**
     * @return list<string>
     */
    private function defaultParts(NormalizedEvent $event, bool $previousRule): array
    {
        $parts = $this->exceptionParts($event, $previousRule);
        if ([] !== $parts) {
            return $parts;
        }

        if (null !== $event->messageTemplate) {
            return ['message:'.self::normalizeMessage($event->messageTemplate)];
        }

        return ['empty:'.$event->platform];
    }

    /**
     * @return list<string>
     */
    private function exceptionParts(NormalizedEvent $event, bool $previousRule): array
    {
        $parts = [];
        foreach ($event->exceptions as $exception) {
            $frames = $this->groupingFrames($exception['frames']);
            if ([] === $frames && null === $exception['type']) {
                continue;
            }

            $parts[] = 'type:'.($exception['type'] ?? '');
            $needsValue = [] === $frames;
            foreach ($frames as $frame) {
                $builtFile = $previousRule ? null : BuiltAsset::name(self::file($frame));
                if (null === $builtFile) {
                    $parts[] = 'frame:'.($previousRule ? self::frameKey($frame) : self::frameKey(self::withoutHost($frame)));
                    continue;
                }

                $function = BuiltAsset::readableFunction(self::text($frame['function'] ?? null));
                $needsValue = '' === $function;
                if (!$needsValue) {
                    $parts[] = 'frame:'.$builtFile.'|'.$function;
                }
            }
            if ($needsValue && null !== $exception['value']) {
                $parts[] = 'value:'.self::normalizeMessage($exception['value']);
            }
        }

        return $parts;
    }

    /**
     * @param list<array<string, mixed>> $frames
     *
     * @return list<array<string, mixed>>
     */
    private function groupingFrames(array $frames): array
    {
        $inApp = array_values(array_filter($frames, static fn (array $frame): bool => true === ($frame['in_app'] ?? null)));

        return [] === $inApp ? $frames : $inApp;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private static function frameKey(array $frame): string
    {
        return self::text($frame['module'] ?? self::file($frame)).'|'.self::text($frame['function'] ?? null);
    }

    /**
     * @param array<string, mixed> $frame
     *
     * @return array<string, mixed>
     */
    private static function withoutHost(array $frame): array
    {
        return ['filename' => BuiltAsset::path(self::file($frame))] + $frame;
    }

    /**
     * @param array<string, mixed> $frame
     */
    private static function file(array $frame): string
    {
        return self::text($frame['filename'] ?? $frame['abs_path'] ?? null);
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }

    public static function normalizeMessage(string $message): string
    {
        $patterns = [
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i' => '<uuid>',
            '/\b0x[0-9a-f]+\b/i' => '<hex>',
            '/\b[0-9a-f]{8,}\b/i' => '<hex>',
            '/"[^"]*"|\'[^\']*\'/' => '<str>',
            '/(?<![A-Za-z_])\d+(?:\.\d+)?/' => '<num>',
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $message);
    }
}
