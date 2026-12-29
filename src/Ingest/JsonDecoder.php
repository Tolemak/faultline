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
}
