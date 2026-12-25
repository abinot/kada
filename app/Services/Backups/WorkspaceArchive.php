<?php

namespace App\Services\Backups;

use App\Models\Team;
use App\Models\User;
use Generator;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

class WorkspaceArchive
{
    public const MAGIC = "KADA\x01";

    private const MAX_FRAME = 16 * 1024 * 1024;

    public static function path(string $uuid): string
    {
        throw_unless(Str::isUuid($uuid), RuntimeException::class);

        return 'workspace-backups/'.$uuid.'.kada';
    }

    public static function maxBytes(): int
    {
        return max(1, (int) config('operations.backups.max_mb')) * 1024 * 1024;
    }

    private function key(Team $team, User $owner): string
    {
        $key = (string) config('operations.backups.key');
        throw_if(strlen($key) < 32, RuntimeException::class);

        return hash_hkdf('sha256', $key, 32, 'kada.backup.v1:'.$team->uuid.':'.$owner->uuid);
    }

    /**
     * Each row is independently bounded, but the stream authenticates ordering and EOF too.
     *
     * @param  iterable<array{string, array<string, mixed>}>  $rows
     */
    public function write(string $uuid, Team $team, User $owner, iterable $rows): int
    {
        [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->key($team, $owner));
        $file = tmpfile();
        throw_if($file === false, RuntimeException::class);

        try {
            $this->writeBytes($file, self::MAGIC.$header);
            foreach ($rows as $row) {
                $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                $frame = sodium_crypto_secretstream_xchacha20poly1305_push($state, $json);
                throw_if(strlen($frame) > self::MAX_FRAME, RuntimeException::class);
                $this->writeBytes($file, pack('N', strlen($frame)).$frame);
            }

            $final = sodium_crypto_secretstream_xchacha20poly1305_push($state, '', '', SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL);
            $this->writeBytes($file, pack('N', strlen($final)).$final);
            $size = ftell($file);
            throw_if($size === false || ! rewind($file), RuntimeException::class);
            throw_unless(Storage::disk('local')->put(self::path($uuid), $file, 'private'), RuntimeException::class);

            return $size;
        } finally {
            fclose($file);
        }
    }

    /** @param  resource  $file */
    private function writeBytes(mixed $file, string $bytes): void
    {
        throw_if(fwrite($file, $bytes) !== strlen($bytes) || ftell($file) > self::maxBytes(), RuntimeException::class);
    }

    /** @return Generator<int, array{string, array<string, mixed>}> */
    public function read(string $uuid, Team $team, User $owner): Generator
    {
        $disk = Storage::disk('local');
        $path = self::path($uuid);
        throw_if($disk->size($path) > self::maxBytes(), RuntimeException::class);
        $file = $disk->readStream($path);
        throw_unless(is_resource($file), RuntimeException::class);

        try {
            throw_if(fread($file, strlen(self::MAGIC)) !== self::MAGIC, RuntimeException::class);
            $header = fread($file, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            if ($header === false || strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new RuntimeException;
            }
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->key($team, $owner));

            while (true) {
                $prefix = fread($file, 4);
                if ($prefix === false || strlen($prefix) !== 4) {
                    throw new RuntimeException;
                }
                $length = unpack('N', $prefix)[1] ?? throw new RuntimeException;
                throw_if($length < SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES || $length > self::MAX_FRAME, RuntimeException::class);
                $frame = stream_get_contents($file, $length);
                throw_if(strlen($frame) !== $length, RuntimeException::class);
                $result = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $frame);
                throw_if($result === false, RuntimeException::class);
                [$json, $tag] = $result;
                if ($tag === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    throw_if($json !== '' || fread($file, 1) !== '' || ! feof($file), RuntimeException::class);

                    return;
                }

                yield json_decode($json, true, 16, JSON_THROW_ON_ERROR);
            }
        } finally {
            fclose($file);
        }
    }
}
