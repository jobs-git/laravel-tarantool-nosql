<?php

namespace Tarantool\Nosql\Support;

use LogicException;
use Tarantool\Client\Packer\Packer;
use Tarantool\Client\Request\Request;
use Tarantool\Client\Response;

/**
 * Wraps the real packer and, while a stream is active, adds the
 * IPROTO_STREAM_ID header entry to every request packet.
 *
 * It does not encode tuples itself. Body encoding, including the
 * DateTime and Decimal extensions, stays with the inner PurePacker.
 */
final class StreamPacker implements Packer
{
    private const TYPE_SELECT = 0x01;
    private const TYPE_AUTH = 0x07;
    private const TYPE_COMMIT = 0x0f;
    private const TYPE_ROLLBACK = 0x10;
    private const TYPE_PING = 0x40;

    private const KEY_SPACE_ID = 0x10;
    private const KEY_STREAM_ID = 0x0a;

    private ?int $streamId = null;
    private bool $failed = false;
    private bool $responsePending = false;

    public function __construct(private Packer $inner)
    {
    }

    public function setStreamId(?int $streamId): void
    {
        if ($streamId !== null && ($streamId < 1 || $streamId > 127)) {
            throw new LogicException('Stream id must be between 1 and 127.');
        }

        $this->streamId = $streamId;
        $this->failed = false;
        $this->responsePending = false;
    }

    public function getStreamId(): ?int
    {
        return $this->streamId;
    }

    public function hasFailed(): bool
    {
        return $this->failed;
    }

    public function pack(Request $request, int $sync): string
    {
        $exempt = $this->isExempt($request);

        if ($this->streamId !== null && $this->responsePending && ! $exempt) {
            // The previous request never produced a response, for example
            // the socket dropped. The server transaction is gone, so this
            // transaction is aborted and must not send more writes.
            $this->failed = true;
        }

        if ($this->streamId !== null && $this->failed && ! $exempt
            && ! in_array($request->getType(), [self::TYPE_COMMIT, self::TYPE_ROLLBACK], true)) {
            throw new LogicException(
                'Tarantool transaction is aborted. Roll back before sending more requests.'
            );
        }

        $packet = $this->inner->pack($request, $sync);
        $this->responsePending = true;

        if ($this->streamId === null || $exempt) {
            return $packet;
        }

        // PurePacker packet is length prefixed: 0xce, uint32 length,
        // then the header fixmap. Begin packet example:
        // ce00000014 82 00 0e 01 ce........ 81 56 ...
        // Increment the header entry count, insert the stream id
        // first, and grow the length by the two inserted bytes.
        $offset = 0;
        $length = null;
        if (strlen($packet) >= 5 && $packet[0] === "\xce") {
            $length = unpack('N', substr($packet, 1, 4))[1];
            $offset = 5;
        }

        $first = isset($packet[$offset]) ? ord($packet[$offset]) : 0;
        if ($first < 0x80 || $first > 0x8e) {
            throw new LogicException(
                'Unexpected Tarantool request header. Refusing to send outside the transaction. Header: '
                . bin2hex(substr($packet, 0, 16))
            );
        }

        $packet = chr($first + 1)
            . chr(self::KEY_STREAM_ID)
            . chr($this->streamId)
            . substr($packet, $offset + 1);

        if ($length !== null) {
            $packet = "\xce" . pack('N', $length + 2) . $packet;
        }

        return $packet;
    }

    public function unpack(string $data): Response
    {
        $this->responsePending = false;

        $response = $this->inner->unpack($data);

        if ($this->streamId !== null && $response->isError()) {
            $this->failed = true;
        }

        return $response;
    }

    private function isExempt(Request $request): bool
    {
        $type = $request->getType();

        if ($type === self::TYPE_AUTH || $type === self::TYPE_PING) {
            return true;
        }

        if ($type !== self::TYPE_SELECT) {
            return false;
        }

        // Space name resolution reads _space. Keep system space reads
        // outside the transaction so first use inside a transaction works.
        $body = $request->getBody();
        $spaceId = $body[self::KEY_SPACE_ID] ?? null;

        return is_int($spaceId) && $spaceId < 512;
    }
}