<?php

// Modified by GIA Consulting: GIA RD remote management, package and file storage.

namespace App\Services\Mgmt;

use App\Models\MgmtUpload;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Package library and file storage under config('mgmt.package_path') and
 * config('mgmt.files_path'). Stored names are random; the original file name
 * is metadata only, so nothing a user types ever becomes a path.
 */
class FileStore
{
    public function packageRoot(): string
    {
        return $this->ensureDir((string) config('mgmt.package_path'));
    }

    public function filesRoot(): string
    {
        return $this->ensureDir((string) config('mgmt.files_path'));
    }

    public function uploadsRoot(): string
    {
        return $this->ensureDir(rtrim((string) config('mgmt.files_path'), '/').'/.uploads');
    }

    public function startUpload(User $user, string $purpose, string $filename, int $size): MgmtUpload
    {
        $maxBytes = (int) config('mgmt.package_max_mb', 4096) * 1024 * 1024;
        if ($size < 1 || $size > $maxBytes) {
            throw new RuntimeException(__('mgmt.upload_too_large', ['mb' => config('mgmt.package_max_mb')]));
        }
        // Abandoned uploads older than a day are removed on the way.
        MgmtUpload::where('updated_at', '<', now()->subDay())->get()->each(fn (MgmtUpload $u) => $this->discard($u));

        $token = Str::random(40);
        $path = $this->uploadsRoot().'/'.$token.'.part';
        touch($path);
        @chmod($path, 0600);

        return MgmtUpload::create([
            'token' => $token,
            'user_id' => $user->id,
            'purpose' => $purpose,
            'filename' => self::safeName($filename),
            'size' => $size,
            'received' => 0,
            'temp_path' => $path,
        ]);
    }

    /** Append one chunk at the given offset (must equal bytes received so far). */
    public function appendChunk(MgmtUpload $upload, int $offset, $stream): MgmtUpload
    {
        if ($offset !== (int) $upload->received) {
            throw new RuntimeException('offset mismatch: expected '.$upload->received);
        }
        $out = fopen($upload->temp_path, 'ab');
        if ($out === false) {
            throw new RuntimeException('cannot write upload');
        }
        $written = 0;
        $limit = (int) $upload->size - (int) $upload->received;
        while (! feof($stream)) {
            $buf = fread($stream, 1024 * 1024);
            if ($buf === false || $buf === '') {
                break;
            }
            $written += strlen($buf);
            if ($written > $limit) {
                fclose($out);
                throw new RuntimeException('upload larger than declared');
            }
            fwrite($out, $buf);
        }
        fclose($out);
        $upload->received = (int) $upload->received + $written;
        $upload->save();

        return $upload;
    }

    /**
     * Move a completed upload into $root under a random name.
     *
     * @return array{path:string,size:int,sha256:string,filename:string}
     */
    public function finish(MgmtUpload $upload, string $root): array
    {
        clearstatcache(true, $upload->temp_path);
        $size = (int) @filesize($upload->temp_path);
        if ((int) $upload->received !== (int) $upload->size || $size !== (int) $upload->size) {
            throw new RuntimeException(__('mgmt.upload_incomplete'));
        }
        $sha = hash_file('sha256', $upload->temp_path);
        $dest = rtrim($root, '/').'/'.Str::uuid()->toString().'.bin';
        if (! @rename($upload->temp_path, $dest)) {
            throw new RuntimeException('cannot store file');
        }
        @chmod($dest, 0640);
        $filename = $upload->filename;
        $upload->delete();

        return ['path' => $dest, 'size' => $size, 'sha256' => (string) $sha, 'filename' => $filename];
    }

    public function discard(MgmtUpload $upload): void
    {
        @unlink($upload->temp_path);
        $upload->delete();
    }

    /** Only paths inside our roots may be served or deleted. */
    public function isInside(string $path): bool
    {
        $real = realpath($path);
        if ($real === false) {
            return false;
        }
        foreach ([config('mgmt.package_path'), config('mgmt.files_path')] as $root) {
            $r = realpath((string) $root);
            if ($r !== false && str_starts_with($real, rtrim($r, '/').'/')) {
                return true;
            }
        }

        return false;
    }

    public static function safeName(string $name): string
    {
        $name = basename(str_replace('\\', '/', $name));
        $name = preg_replace('/[^A-Za-z0-9._+() -]/', '_', $name) ?? 'file';
        $name = trim($name, ' .');

        return mb_substr($name !== '' ? $name : 'file', 0, 200);
    }

    private function ensureDir(string $dir): string
    {
        $dir = rtrim($dir, '/');
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException("cannot create {$dir}");
        }

        return $dir;
    }
}
