<?php

declare(strict_types=1);

namespace App\Processing;

/**
 * Removes secrets, card numbers and IBANs from what is stored or printed.
 *
 * @phpstan-import-type Breadcrumb from NormalizedEvent
 */
final class Scrubber
{
    public const string FILTERED = '[filtered]';

    /** Parts of a key written as _snake_case_, so underscores on both sides mean a separate word. */
    private const array SENSITIVE_NAMES = [
        '_pass_', 'password', 'passwd', 'passphrase', 'pwd', 'credential', 'secret', 'token', 'jwt',
        'api_key', 'apikey', 'access_key', 'accesskey', '_auth_', 'basicauth', 'authorization', 'authorisation', 'bearer',
        'cookie', 'session', 'csrf', 'dsn', 'private', 'database_url', 'databaseurl', 'database_uri', 'databaseuri',
    ];
    private const array HARMLESS_NAMES = [
        'tokenize', 'tokenizing', 'tokenization', 'tokenise', 'tokenising', 'tokenisation',
        'max_tokens', 'max_new_tokens', 'min_tokens', 'num_tokens', 'total_tokens', 'prompt_tokens', 'completion_tokens',
        'input_tokens', 'output_tokens', 'cached_tokens', 'reasoning_tokens',
    ];
    private const array WORD_BREAKS = ['/(?<=[a-z])(?=[A-Z])|(?=Pass)/', '/[^a-zA-Z]++/'];
    private const array DROPPED_HEADERS = ['authorization', 'cookie', 'set-cookie', 'proxy-authorization', 'x-forwarded-for', 'x-real-ip', 'forwarded', 'cf-connecting-ip', 'true-client-ip'];
    private const array URL_KEYS = ['url', 'from', 'to'];
    private const array QUERY_KEYS = ['query', 'query_string', 'http.query', 'http.fragment'];
    private const string USER_INFO = '~//(?:[^/?#@]*+@)++~';
    private const string FORM_BODY = '/^\s*+[^\s"{<=]*+=/';
    private const string JSON_BODY = '/^(?:\xEF\xBB\xBF)?\s*+[{\[]/';
    private const string JSON_STRING = '/"(?:[^"\\\\]++|\\\\.)*+"/s';
    private const string WORKING_DIRECTORY = '/^(?:old)?pwd$/iD';
    private const string PATH_START = '~^(?:[/\~]|[a-z]:[\\\\/])~i';
    private const string OPENING_QUOTE = '/^\\\\*+["\']?+\\\\?+/';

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
            $scrubbed[$this->scrubKey($key, $scrubbed, $repeats)] = \is_string($key) && $this->isSecret($key, $item) ? self::FILTERED : $this->scrub($item);
        }

        return $scrubbed;
    }

    public function isSensitiveKey(string $key): bool
    {
        $name = preg_replace(self::WORD_BREAKS, '_', '_'.$key.'_');
        if (null === $name) {
            return true;
        }

        $name = str_replace(self::HARMLESS_NAMES, '', strtolower($name));
        foreach (self::SENSITIVE_NAMES as $sensitive) {
            if (str_contains($name, $sensitive)) {
                return true;
            }
        }

        return false;
    }

    /**
     * PWD and OLDPWD hold the working directory in every environment, so there a path is no secret.
     */
    public function isSecret(string $key, mixed $value): bool
    {
        $isDirectory = \is_string($value) && 1 === preg_match(self::WORKING_DIRECTORY, $key) && 1 === preg_match(self::PATH_START, $value);

        return !$isDirectory && $this->isSensitiveKey($key);
    }

    public function scrubString(string $value): string
    {
        return NumberMasker::mask($this->filterText($value));
    }

    /**
     * Also removes secrets and logins that a message, an address or a line of code contains. Invalid UTF-8 is replaced.
     */
    public function scrubText(string $text): string
    {
        return NumberMasker::mask(PrintedTextFilter::filter(mb_scrub($text, 'UTF-8'), $this->isSensitiveKey(...)), TextEncoding::Url);
    }

    public function scrubQueryString(string $query): string
    {
        return NumberMasker::mask($this->filterText($this->filterQuery(TextSecretFilter::filterPasswords($query))), TextEncoding::Url);
    }

    public function scrubUrl(string $url): string
    {
        $url = $this->filterText($this->filterUrl(TextSecretFilter::filterPasswords($url)));
        // Parameters go first: the user info pattern could otherwise swallow a parameter name and leave the end of its value.
        // A user info with an already masked password keeps its user name.
        $url = preg_replace_callback(
            self::USER_INFO,
            static fn (array $match): string => str_ends_with($match[0], ':'.self::FILTERED.'@') ? $match[0] : '//'.self::FILTERED.'@',
            $url,
        ) ?? self::FILTERED;

        return NumberMasker::mask($url, TextEncoding::Url);
    }

    public function scrubBody(string $body): string
    {
        return match (true) {
            1 === preg_match(self::FORM_BODY, $body) => $this->scrubQueryString($body),
            1 === preg_match(self::JSON_BODY, $body) => NumberMasker::mask($this->filterJson($body), TextEncoding::Json),
            default => $this->scrubString($body),
        };
    }

    private function filterText(string $text): string
    {
        return TextSecretFilter::filter($text, $this->isSecretInText(...));
    }

    private function isSecretInText(string $key, string $valueStart): bool
    {
        return $this->isSecret($key, preg_replace(self::OPENING_QUOTE, '', $valueStart));
    }

    /**
     * Decodes each string of correct JSON, so the text filter reads plain text. Broken JSON is filtered as it is.
     */
    private function filterJson(string $json): string
    {
        $json = JsonSecretFilter::filter($json, $this->isSecretInText(...));
        if (!JsonSecretFilter::isValid($json)) {
            return $this->filterText($json);
        }

        return preg_replace_callback(
            self::JSON_STRING,
            fn (array $match): string => $this->filterJsonString($match[0]),
            $json,
        ) ?? self::FILTERED;
    }

    /**
     * Writes a changed string with slashes and letters escaped as before and leaves any other one alone.
     */
    private function filterJsonString(string $json): string
    {
        $text = json_decode($json, flags: \JSON_INVALID_UTF8_SUBSTITUTE);
        if (!\is_string($text)) {
            return '"'.self::FILTERED.'"';
        }

        $filtered = $this->filterText($text);
        if ($filtered === $text) {
            return $json;
        }

        $flags = \JSON_INVALID_UTF8_SUBSTITUTE
            | (str_contains($json, '\/') ? 0 : \JSON_UNESCAPED_SLASHES)
            | (1 === preg_match('/[\x80-\xFF]/', $json) ? \JSON_UNESCAPED_UNICODE : 0);
        $encoded = json_encode($filtered, $flags);

        return false === $encoded ? '"'.self::FILTERED.'"' : $encoded;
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
            $parts = explode('=', $pair, 2);
            $key = $parts[0];
            $pairs[] = $this->isSecret(urldecode($key), $parts[1] ?? '') ? $key.'='.self::FILTERED : $pair;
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
            $scrubbed[$this->scrubKey($key, $scrubbed, $repeats)] = $this->isSecret((string) $key, $value) ? self::FILTERED : $this->scrub($value);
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
            $scrubbed[$this->scrubKey($key, $scrubbed, $repeats)] = $this->isSecret((string) $key, $value) ? self::FILTERED : $this->scrubString($value);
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
        $decoded = urldecode($name);
        $name = strtolower($decoded);

        return match (true) {
            $this->isSecret($decoded, $value) => self::FILTERED,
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
                $frames[] = $this->scrubFrame($frame);
            }

            $exception['type'] = null === $exception['type'] ? null : $this->scrubString($exception['type']);
            $exception['value'] = null === $exception['value'] ? null : $this->scrubString($exception['value']);
            $exception['mechanism'] = null === $exception['mechanism'] ? null : $this->scrubMap($exception['mechanism']);
            $exception['frames'] = $frames;
            $scrubbed[] = $exception;
        }

        return $scrubbed;
    }

    /**
     * Numbers in file names stay, because the names decide about grouping.
     *
     * @param array<string, mixed> $frame
     *
     * @return array<string, mixed>
     */
    private function scrubFrame(array $frame): array
    {
        foreach (['filename', 'abs_path'] as $field) {
            if (\is_string($frame[$field] ?? null)) {
                $frame[$field] = $this->filterText($frame[$field]);
            }
        }
        foreach (['pre_context', 'context_line', 'post_context', 'vars'] as $field) {
            if (isset($frame[$field])) {
                $frame[$field] = $this->scrub($frame[$field]);
            }
        }

        return $frame;
    }
}
