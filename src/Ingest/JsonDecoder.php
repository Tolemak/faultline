<?php

declare(strict_types=1);

namespace App\Ingest;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class JsonDecoder
{
    private const string LONE_SURROGATE = '/\\\\(?:\\\\|u[dD][89abAB][\da-fA-F]{2}\\\\u[dD][c-fC-F][\da-fA-F]{2})(*SKIP)(*FAIL)|\\\\u[dD][89a-fA-F][\da-fA-F]{2}/';

    /**
     * @param positive-int $maxDepth
     */
    public function __construct(
        #[Autowire(param: 'faultline.ingest.json_max_depth')]
        private int $maxDepth,
        #[Autowire(param: 'faultline.ingest.json_max_elements')]
        private int $maxElements,
    ) {
    }

    /**
     * @return array<mixed>
     */
    public function decodeObject(string $json): array
    {
        $this->assertTokenLimit($json);

        try {
            try {
                $data = $this->decode($json);
            } catch (\JsonException $e) {
                if (\JSON_ERROR_UTF16 !== $e->getCode()) {
                    throw $e;
                }
                // SDKs cut long text in the middle of an emoji
                $data = $this->decode((string) preg_replace(self::LONE_SURROGATE, '\\ufffd', $json));
            }
        } catch (\JsonException $e) {
            throw IngestException::invalidPayload('Invalid JSON: '.$e->getMessage().'.');
        }

        if (!\is_array($data) || ([] !== $data && array_is_list($data))) {
            throw IngestException::invalidPayload('JSON object expected.');
        }
        if (\count($data, \COUNT_RECURSIVE) > $this->maxElements) {
            throw IngestException::invalidPayload('Too many JSON elements.');
        }

        return $data;
    }

    private function decode(string $json): mixed
    {
        return json_decode($json, true, $this->maxDepth, \JSON_THROW_ON_ERROR | \JSON_BIGINT_AS_STRING);
    }

    /**
     * N elements need at most 2N + 1 brackets and commas: a bracket and a comma for each, and the root bracket.
     */
    private function assertTokenLimit(string $json): void
    {
        if (!self::hasMoreTokensThan($json, 2 * $this->maxElements + 1)) {
            return;
        }
        if (!json_validate($json, $this->maxDepth) && \JSON_ERROR_UTF16 !== json_last_error()) {
            throw IngestException::invalidPayload('Invalid JSON: '.json_last_error_msg().'.');
        }

        throw IngestException::invalidPayload('Too many JSON elements.');
    }

    /**
     * Counts opening brackets and commas outside strings.
     */
    private static function hasMoreTokensThan(string $json, int $limit): bool
    {
        $length = \strlen($json);
        $count = 0;

        for ($offset = strcspn($json, '"[{,'); $offset < $length; $offset += strcspn($json, '"[{,', $offset)) {
            if ('"' === $json[$offset]) {
                $offset = self::skipString($json, $offset + 1, $length);
            } elseif (++$count > $limit) {
                return true;
            } else {
                ++$offset;
            }
        }

        return false;
    }

    /**
     * Returns the offset just after the closing quote.
     */
    private static function skipString(string $json, int $offset, int $length): int
    {
        $offset += strcspn($json, '"\\', $offset);
        while ($offset < $length && '\\' === $json[$offset]) {
            $offset = min($offset + 2, $length);
            $offset += strcspn($json, '"\\', $offset);
        }

        return min($offset + 1, $length);
    }
}
