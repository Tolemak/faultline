<?php

declare(strict_types=1);

namespace App\Processing;

final class Scrubber
{
    public const string FILTERED = '[filtered]';

    private const string SENSITIVE_KEY = '/password|passwd|secret|token|api[-_]?key|(?<![a-zA-Z\d])auth(?![a-zA-Z\d])|authori[sz]ation|basic[-_]?auth|bearer|cookie|session|csrf|dsn|private/i';
    private const array DROPPED_HEADERS = ['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'x-forwarded-for', 'x-real-ip', 'forwarded', 'cf-connecting-ip', 'true-client-ip'];
    private const string CARD_CANDIDATE = '/(?<![\d])(?:\d[ -]?){12,18}\d(?![\d])/';
    private const string IBAN_CANDIDATE = '/\b[A-Z]{2}\d{2}(?:[ ]?[A-Z0-9]){11,30}\b/';

    public function scrubEvent(NormalizedEvent $event): NormalizedEvent
    {
        return new NormalizedEvent(
            eventId: $event->eventId,
            occurredAt: $event->occurredAt,
            level: $event->level,
            platform: $event->platform,
            environment: $event->environment,
            release: $event->release,
            transaction: null === $event->transaction ? null : $this->scrubString($event->transaction),
            message: null === $event->message ? null : $this->scrubString($event->message),
            messageTemplate: null === $event->messageTemplate ? null : $this->scrubString($event->messageTemplate),
            exceptions: $this->scrubExceptions($event->exceptions),
            tags: $this->scrubTags($event->tags),
            contexts: $this->scrubMap($event->contexts),
            request: null === $event->request ? null : $this->scrubRequest($event->request),
            user: null === $event->user ? null : $this->scrubMap($event->user),
            extra: $this->scrubMap($event->extra),
            fingerprint: $event->fingerprint,
        );
    }

    public function scrub(mixed $value): mixed
    {
        if (\is_string($value)) {
            return $this->scrubString($value);
        }

        if (!\is_array($value)) {
            return $value;
        }

        $scrubbed = [];
        foreach ($value as $key => $item) {
            $scrubbed[$key] = \is_string($key) && $this->isSensitiveKey($key) ? self::FILTERED : $this->scrub($item);
        }

        return $scrubbed;
    }

    public function isSensitiveKey(string $key): bool
    {
        return 1 === preg_match(self::SENSITIVE_KEY, $key);
    }

    public function scrubString(string $value): string
    {
        $value = (string) preg_replace_callback(
            self::CARD_CANDIDATE,
            static fn (array $match): string => Checksum::luhn($match[0]) ? '[card]' : $match[0],
            $value,
        );

        return (string) preg_replace_callback(
            self::IBAN_CANDIDATE,
            static fn (array $match): string => Checksum::iban($match[0]) ? '[iban]' : $match[0],
            $value,
        );
    }

    public function scrubQueryString(string $query): string
    {
        if ('' === $query) {
            return $query;
        }

        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            [$key] = explode('=', $pair, 2);
            $pairs[] = $this->isSensitiveKey(urldecode($key)) ? $key.'='.self::FILTERED : $this->scrubString($pair);
        }

        return implode('&', $pairs);
    }

    public function scrubUrl(string $url): string
    {
        [$address, $fragment] = explode('#', $url, 2) + [1 => null];
        [$path, $query] = explode('?', $address, 2) + [1 => null];
        $scrubbed = $this->scrubString($path).(null === $query ? '' : '?'.$this->scrubQueryString($query));

        return null === $fragment ? $scrubbed : $scrubbed.'#'.$this->scrubFragment($fragment);
    }

    private function scrubFragment(string $fragment): string
    {
        return match (true) {
            str_contains(explode('?', $fragment, 2)[0], '=') => $this->scrubQueryString($fragment),
            str_contains($fragment, '?') => $this->scrubUrl($fragment),
            default => $this->scrubString($fragment),
        };
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return array<string, mixed>
     */
    private function scrubMap(array $map): array
    {
        $scrubbed = [];
        foreach ($map as $key => $value) {
            $scrubbed[$key] = $this->isSensitiveKey((string) $key) ? self::FILTERED : $this->scrub($value);
        }

        return $scrubbed;
    }

    /**
     * @param array<string, string> $tags
     *
     * @return array<string, string>
     */
    private function scrubTags(array $tags): array
    {
        $scrubbed = [];
        foreach ($tags as $key => $value) {
            $scrubbed[$key] = $this->isSensitiveKey($key) ? self::FILTERED : $this->scrubString($value);
        }

        return $scrubbed;
    }

    /**
     * @param array<string, mixed> $request
     *
     * @return array<string, mixed>
     */
    private function scrubRequest(array $request): array
    {
        $headers = \is_array($request['headers'] ?? null) ? $request['headers'] : [];
        $keptHeaders = [];
        foreach ($headers as $name => $value) {
            if (!\in_array(strtolower((string) $name), self::DROPPED_HEADERS, true)) {
                $keptHeaders[(string) $name] = $value;
            }
        }
        unset($request['headers'], $request['cookies']);

        if (\is_array($request['env'] ?? null)) {
            unset($request['env']['REMOTE_ADDR']);
        }

        $query = $request['query_string'] ?? null;
        unset($request['query_string']);
        $url = $request['url'] ?? null;
        unset($request['url']);

        $scrubbed = $this->scrubMap($request);
        if ([] !== $keptHeaders) {
            $scrubbed['headers'] = $this->scrubMap($keptHeaders);
        }
        if (\is_string($url)) {
            $scrubbed['url'] = $this->scrubUrl($url);
        }
        if (\is_string($query)) {
            $scrubbed['query_string'] = $this->scrubQueryString($query);
        } elseif (\is_array($query)) {
            $scrubbed['query_string'] = $this->scrub($query);
        }

        return $scrubbed;
    }

    /**
     * @param list<array{type: ?string, value: ?string, module: ?string, mechanism: ?array<string, mixed>, frames: list<array<string, mixed>>}> $exceptions
     *
     * @return list<array{type: ?string, value: ?string, module: ?string, mechanism: ?array<string, mixed>, frames: list<array<string, mixed>>}>
     */
    private function scrubExceptions(array $exceptions): array
    {
        $scrubbed = [];
        foreach ($exceptions as $exception) {
            $frames = [];
            foreach ($exception['frames'] as $frame) {
                foreach (['pre_context', 'context_line', 'post_context', 'vars'] as $field) {
                    if (isset($frame[$field])) {
                        $frame[$field] = $this->scrub($frame[$field]);
                    }
                }
                $frames[] = $frame;
            }

            $exception['type'] = null === $exception['type'] ? null : $this->scrubString($exception['type']);
            $exception['value'] = null === $exception['value'] ? null : $this->scrubString($exception['value']);
            $exception['mechanism'] = null === $exception['mechanism'] ? null : $this->scrubMap($exception['mechanism']);
            $exception['frames'] = $frames;
            $scrubbed[] = $exception;
        }

        return $scrubbed;
    }
}
