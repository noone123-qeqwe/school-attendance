<?php

namespace App\Models;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** A large PDF report made in the background for the one person who asked for it. */
class ReportFile extends Model
{
    public const WAITING = 'waiting';
    public const WORKING = 'working';
    public const READY = 'ready';
    public const FAILED = 'failed';

    protected $fillable = ['user_id', 'name', 'request_key', 'status', 'rows'];

    protected $casts = ['user_id' => 'integer', 'rows' => 'integer'];

    public static function disk(): Filesystem
    {
        return Storage::disk((string) config('filesystems.private_uploads_disk', 'local'));
    }

    /** The finished page content, saved when the report was asked for, so the PDF holds only what that person may see. */
    public function sourcePath(): string
    {
        return "report-files/{$this->getKey()}.html.gz";
    }

    public function pdfPath(): string
    {
        return "report-files/{$this->getKey()}.pdf";
    }

    public function inProgress(): bool
    {
        return in_array($this->status, [self::WAITING, self::WORKING], true);
    }

    public function deleteWithFiles(): void
    {
        // Keep the row when storage does not answer, so the next clean-up tries again.
        if (self::disk()->delete([$this->sourcePath(), $this->pdfPath()])) {
            $this->delete();
        }
    }
}
