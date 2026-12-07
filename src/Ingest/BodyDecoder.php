<?php

declare(strict_types=1);

namespace App\Ingest;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

final readonly class BodyDecoder
{
    private const int CHUNK_SIZE = 1024;
    private const int HEADER_WIRE_CHUNK_SIZE = 8;
    private const int MAX_HEADER_BYTES = 48 * 1024;
    private const int MAX_HEADER_WIRE_BYTES = 64 * 1024;

    public function __construct(
        #[Autowire(param: 'faultline.ingest.max_wire_bytes')]
        private int $maxWireBytes,
        #[Autowire(param: 'faultline.ingest.max_inflated_bytes')]
        private int $maxInflatedBytes,
    ) {
    }

    public function assertDeclaredLength(?string $contentLength): void
    {
        if (null !== $contentLength && ctype_digit($contentLength) && (int) $contentLength > $this->maxWireBytes) {
            throw IngestException::payloadTooLarge();
        }
    }

    public function decode(string $body, ?string $contentEncoding): string
    {
        return $this->decodeBody($body, $contentEncoding, false);
    }

    public function decodeFirstLine(string $body, ?string $contentEncoding): string
    {
        return $this->decodeBody($body, $contentEncoding, true);
    }

    private function decodeBody(string $body, ?string $contentEncoding, bool $firstLineOnly): string
    {
        if (\strlen($body) > $this->maxWireBytes) {
            throw IngestException::payloadTooLarge();
        }

        $encoding = strtolower(trim((string) $contentEncoding));

        return match ($encoding) {
            '', 'identity', 'none' => $this->plain($body, $firstLineOnly),
            'gzip', 'x-gzip' => $this->inflate($body, \ZLIB_ENCODING_GZIP, $firstLineOnly),
            'deflate' => $this->inflateDeflate($body, $firstLineOnly),
            default => throw IngestException::unsupportedEncoding($encoding),
        };
    }

    private function plain(string $body, bool $firstLineOnly): string
    {
        $limit = $this->inflatedLimit($firstLineOnly);
        if ($firstLineOnly) {
            $length = strcspn($body, "\n", 0, $limit + 1);
            $this->assertInflatedSize($length, $limit);

            return substr($body, 0, $length);
        }

        $this->assertInflatedSize(\strlen($body), $limit);

        return $body;
    }

    private function inflateDeflate(string $body, bool $firstLineOnly): string
    {
        try {
            return $this->inflate($body, \ZLIB_ENCODING_DEFLATE, $firstLineOnly);
        } catch (IngestException $e) {
            if (!$e->isInvalidPayload()) {
                throw $e;
            }

            return $this->inflate($body, \ZLIB_ENCODING_RAW, $firstLineOnly);
        }
    }

    private function inflate(string $body, int $encoding, bool $firstLineOnly): string
    {
        $context = inflate_init($encoding);
        if (false === $context) {
            throw IngestException::invalidPayload('Cannot initialise decompression.');
        }

        $chunkSize = $firstLineOnly ? self::HEADER_WIRE_CHUNK_SIZE : self::CHUNK_SIZE;
        $limit = $this->inflatedLimit($firstLineOnly);
        $length = \strlen($body);
        $output = '';

        for ($offset = 0;; $offset += $chunkSize) {
            if ($firstLineOnly && $offset >= self::MAX_HEADER_WIRE_BYTES && $offset < $length) {
                throw IngestException::payloadTooLarge();
            }

            $chunk = substr($body, $offset, $chunkSize);
            $part = $this->inflateChunk($context, $chunk, '' === $chunk ? \ZLIB_FINISH : \ZLIB_SYNC_FLUSH);
            $newline = $firstLineOnly ? strpos($part, "\n") : false;
            $this->assertInflatedSize(\strlen($output) + (false === $newline ? \strlen($part) : $newline), $limit);
            $output .= false === $newline ? $part : substr($part, 0, $newline);

            if (false !== $newline || \ZLIB_STREAM_END === inflate_get_status($context)) {
                return $output;
            }

            if ('' === $chunk) {
                throw IngestException::invalidPayload('Compressed body is truncated.');
            }
        }
    }

    private function inflateChunk(\InflateContext $context, string $chunk, int $flush): string
    {
        $part = @inflate_add($context, $chunk, $flush);
        if (false === $part) {
            throw IngestException::invalidPayload('Compressed body is corrupt.');
        }

        return $part;
    }

    private function inflatedLimit(bool $firstLineOnly): int
    {
        return $firstLineOnly ? min(self::MAX_HEADER_BYTES, $this->maxInflatedBytes) : $this->maxInflatedBytes;
    }

    private function assertInflatedSize(int $size, int $limit): void
    {
        if ($size > $limit) {
            throw IngestException::payloadTooLarge();
        }
    }
}
