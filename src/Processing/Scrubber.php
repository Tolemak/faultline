<?php

declare(strict_types=1);

namespace App\Processing;

final class Scrubber
{
    public const string FILTERED = '[filtered]';

    private const string SENSITIVE_KEY = '/password|passwd|secret|token|api[-_]?key|(?<![a-zA-Z\d])auth(?![a-zA-Z\d])|authori[sz]ation|basic[-_]?auth|bearer|cookie|session|csrf|dsn|private/i';
    private const array DROPPED_HEADERS = ['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'x-forwarded-for', 'x-real-ip', 'forwarded', 'cf-connecting-ip', 'true-client-ip'];
    private const string FORM_BODY = '/^\s*+[^\s"{<=]*+=/';
    private const string JSON_BODY = '/^(?:\xEF\xBB\xBF)?\s*+[{\[]/';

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

        if (\is_int($value)) {
            return NumberMasker::maskInteger($value);
        }

        if (!\is_array($value)) {
            return $value;
        }

        $scrubbed = [];
        $repeats = [];
        foreach ($value as $key => $item) {
            $scrubbed[$this->scrubKey($key, $scrubbed, $repeats)] = \is_string($key) && $this->isSensitiveKey($key) ? self::FILTERED : $this->scrub($item);
        }

        return $scrubbed;
    }

    public function isSensitiveKey(string $key): bool
    {
        return 1 === preg_match(self::SENSITIVE_KEY, $key);
    }

    public function scrubString(string $value): string
    {
        return NumberMasker::mask($value);
    }

    /**
     * Also removes secrets and logins that a message, an address or a line of code contains. Invalid UTF-8 is replaced.
     */
    public function scrubText(string $text): string
    {
        return NumberMasker::mask(TextSecretFilter::filter(mb_scrub($text, 'UTF-8'), $this->isSensitiveKey(...)), TextEncoding::Url);
    }

    public function scrubQueryString(string $query): string
    {
        return NumberMasker::mask($this->filterQuery($query), TextEncoding::Url);
    }

    public function scrubUrl(string $url): string
    {
        return NumberMasker::mask($this->filterUrl($url), TextEncoding::Url);
    }

    public function scrubBody(string $body): string
    {
        return match (true) {
            1 === preg_match(self::FORM_BODY, $body) => $this->scrubQueryString($body),
            1 === preg_match(self::JSON_BODY, $body) => NumberMasker::mask(JsonSecretFilter::filter($body, $this->isSensitiveKey(...)), TextEncoding::Json),
            default => $this->scrubString($body),
        };
    }

    /**
     * Numbers a key that is already taken, because different numbers are masked to the same text.
     *
     * @param array<mixed>       $taken
     * @param array<string, int> $repeats
     */
    private function scrubKey(int|string $key, array $taken, array &$repeats): string
    {
        $scrubbed = \is_int($key) ? (string) NumberMasker::maskInteger($key) : $this->scrubString($key);
        $free = $scrubbed;
        while (\array_key_exists($free, $taken)) {
            $repeats[$scrubbed] = ($repeats[$scrubbed] ?? 1) + 1;
            $free = $scrubbed.' '.$repeats[$scrubbed];
        }

        return $free;
    }

    private function filterQuery(string $query): string
    {
        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            [$key] = explode('=', $pair, 2);
            $pairs[] = $this->isSensitiveKey(urldecode($key)) ? $key.'='.self::FILTERED : $pair;
        }

        return implode('&', $pairs);
    }

    /**
     * Reads a fragment as a query when "=" comes first and as another address when "?" does.
     */
    private function filterUrl(string $url): string
    {
        $filtered = '';
        $offset = 0;
        $delimiter = strcspn($url, '=?');
        while (false !== ($hash = strpos($url, '#', $offset))) {
            $filtered .= $this->filterAddress(substr($url, $offset, $hash - $offset)).'#';
            $offset = $hash + 1;
            if ($delimiter < $offset) {
                $delimiter = $offset + strcspn($url, '=?', $offset);
            }
            if ('?' !== ($url[$delimiter] ?? '')) {
                $rest = substr($url, $offset);

                return $filtered.($delimiter < \strlen($url) ? $this->filterQuery($rest) : $rest);
            }
        }

        return $filtered.$this->filterAddress(substr($url, $offset));
    }

    private function filterAddress(string $address): string
    {
        $parts = explode('?', $address, 2);

        return isset($parts[1]) ? $parts[0].'?'.$this->filterQuery($parts[1]) : $address;
    }

    /**
     * @param array<string, mixed> $map
     *
     * @return array<string, mixed>
     */
    private function scrubMap(array $map): array
    {
        $scrubbed = [];
        $repeats = [];
        foreach ($map as $key => $value) {
            $scrubbed[$this->scrubKey($key, $scrubbed, $repeats)] = $this->isSensitiveKey((string) $key) ? self::FILTERED : $this->scrub($value);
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
        $repeats = [];
        foreach ($tags as $key => $value) {
            $scrubbed[$this->scrubKey($key, $scrubbed, $repeats)] = $this->isSensitiveKey((string) $key) ? self::FILTERED : $this->scrubString($value);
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
        $headers = \is_array($request['headers'] ?? null) ? $this->keptHeaders($request['headers']) : [];
        unset($request['headers'], $request['cookies']);

        if (\is_array($request['env'] ?? null)) {
            unset($request['env']['REMOTE_ADDR']);
        }

        $scrubbed = [];
        foreach ($request as $name => $value) {
            $scrubbed[$name] = $this->scrubRequestPart((string) $name, $value);
        }
        if ([] !== $headers) {
            $scrubbed['headers'] = $this->scrubMap($headers);
        }

        return $scrubbed;
    }

    private function scrubRequestPart(string $name, mixed $value): mixed
    {
        return match (true) {
            'url' === $name && \is_string($value) => $this->scrubUrl($value),
            'query_string' === $name && \is_string($value) => $this->scrubQueryString($value),
            'query_string' === $name && \is_array($value) => $this->scrubQueryArray($value),
            'data' === $name && \is_string($value) => $this->scrubBody($value),
            $this->isSensitiveKey($name) => self::FILTERED,
            default => $this->scrub($value),
        };
    }

    /**
     * @param array<mixed> $headers
     *
     * @return array<string, mixed>
     */
    private function keptHeaders(array $headers): array
    {
        $kept = [];
        foreach ($headers as $name => $value) {
            if (!\in_array(strtolower((string) $name), self::DROPPED_HEADERS, true)) {
                $kept[(string) $name] = $value;
            }
        }

        return $kept;
    }

    /**
     * Reads both shapes the protocol allows: a map and a list of [name, value] pairs.
     *
     * @param array<mixed> $query
     *
     * @return array<mixed>
     */
    private function scrubQueryArray(array $query): array
    {
        $scrubbed = [];
        $repeats = [];
        foreach ($query as $key => $item) {
            $isSecretPair = \is_int($key) && \is_array($item) && 2 === \count($item)
                && \is_string($item[0] ?? null) && $this->isSensitiveKey($item[0]);
            $scrubbed[$this->scrubKey($key, $scrubbed, $repeats)] = match (true) {
                $isSecretPair => [$this->scrubString($item[0]), self::FILTERED],
                \is_string($key) && $this->isSensitiveKey($key) => self::FILTERED,
                default => $this->scrub($item),
            };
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
