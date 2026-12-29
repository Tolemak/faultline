<?php

declare(strict_types=1);

namespace App\Processing;

/**
 * @phpstan-import-type Breadcrumb from NormalizedEvent
 */
final class Scrubber
{
    public const string FILTERED = '[filtered]';

    private const string SENSITIVE_KEY = '/password|passwd|secret|token|api[-_]?key|(?<![a-zA-Z\d])auth(?![a-zA-Z\d])|authori[sz]ation|basic[-_]?auth|bearer|cookie|session|csrf|dsn|private/i';
    private const array DROPPED_HEADERS = ['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'x-forwarded-for', 'x-real-ip', 'forwarded', 'cf-connecting-ip', 'true-client-ip'];
    private const array URL_KEYS = ['url', 'from', 'to'];
    private const array QUERY_KEYS = ['query', 'query_string', 'http.query', 'http.fragment'];
    private const string USER_INFO = '~//(?:[^/?#@]*+@)++~';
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
            breadcrumbs: array_map($this->scrubBreadcrumb(...), $event->breadcrumbs),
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

    public function scrubQueryString(string $query): string
    {
        return NumberMasker::mask($this->filterQuery($query), TextEncoding::Url);
    }

    public function scrubUrl(string $url): string
    {
        // Parameters go first: the user info pattern could otherwise swallow a parameter name and leave the end of its value.
        $url = preg_replace(self::USER_INFO, '//'.self::FILTERED.'@', $this->filterUrl($url)) ?? self::FILTERED;

        return NumberMasker::mask($url, TextEncoding::Url);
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
            'query_string' === $name && \is_array($value) => $this->scrubData($value, $name),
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
     * @param Breadcrumb $breadcrumb
     *
     * @return Breadcrumb
     */
    private function scrubBreadcrumb(array $breadcrumb): array
    {
        $breadcrumb['type'] = null === $breadcrumb['type'] ? null : $this->scrubString($breadcrumb['type']);
        $breadcrumb['category'] = null === $breadcrumb['category'] ? null : $this->scrubString($breadcrumb['category']);
        $breadcrumb['message'] = null === $breadcrumb['message'] ? null : $this->scrubString($breadcrumb['message']);
        $breadcrumb['data'] = $this->scrubData($breadcrumb['data']);

        return $breadcrumb;
    }

    /**
     * Applies the address and query rules at every level. Items of a list follow the name of the list.
     *
     * @param array<mixed> $data
     *
     * @return array<string, mixed>
     */
    private function scrubData(array $data, string $name = ''): array
    {
        $scrubbed = [];
        $repeats = [];
        foreach ($data as $key => $value) {
            $scrubbed[$this->scrubKey($key, $scrubbed, $repeats)] = match (true) {
                \is_string($key) => $this->scrubNamedValue($key, $value),
                \is_array($value) && \in_array($name, self::QUERY_KEYS, true) => $this->scrubQueryItem($value, $name),
                default => $this->scrubNamedValue($name, $value),
            };
        }

        return $scrubbed;
    }

    /**
     * Reads a [name, value] pair, which the protocol allows next to a map.
     *
     * @param array<mixed> $item
     *
     * @return array<mixed>
     */
    private function scrubQueryItem(array $item, string $queryName): array
    {
        if (!array_is_list($item) || 2 !== \count($item) || !\is_string($item[0])) {
            return $this->scrubData($item, $queryName);
        }

        return [$this->scrubString($item[0]), $this->scrubNamedValue($item[0], $item[1])];
    }

    private function scrubNamedValue(string $name, mixed $value): mixed
    {
        $name = strtolower(urldecode($name));

        return match (true) {
            $this->isSensitiveKey($name) => self::FILTERED,
            \is_array($value) => $this->scrubData($value, $name),
            !\is_string($value) => $this->scrub($value),
            \in_array($name, self::QUERY_KEYS, true) => $this->scrubQueryString($value),
            \in_array($name, self::URL_KEYS, true) => $this->scrubUrl($value),
            default => $this->scrubString($value),
        };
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
