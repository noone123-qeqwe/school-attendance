<?php

namespace App\Services;

use App\Jobs\BuildReportFile;
use App\Models\ReportFile;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes PDF reports without running out of memory or time.
 *
 * Dompdf keeps every cell of a document in memory, about 0.35 MB per table row, so a report with
 * two thousand rows needs more than the server has. The long table is therefore drawn a hundred
 * rows at a time onto the same PDF. Reports too long for one page visit are made in the background.
 */
class PdfReport
{
    private const ROWS_PER_PART = 100;

    /** Longer reports are made in the background. */
    public const ROWS_AT_ONCE = 200;

    /** The PDF itself, or for a long report the page that shows when it is ready. */
    public function respond(string $view, array $data, string $filename, int $rows, array $options = []): Response
    {
        $html = view($view, $data)->render();

        if ($rows > self::ROWS_AT_ONCE) {
            return redirect()->route('report-files.show', $this->queue($html, $filename, $rows, $options));
        }

        return response($this->build($html, $options), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function build(string $html, array $options = []): string
    {
        $canvas = null;
        foreach ($this->parts($html) as $part) {
            $pdf = new Dompdf(clone app('dompdf')->getOptions());
            $pdf->getOptions()->set($options + [
                'isRemoteEnabled' => false,
                'isPhpEnabled' => false,
                'isJavascriptEnabled' => false,
            ]);
            $pdf->setPaper('a4', 'portrait');
            $pdf->loadHtml($part);
            if ($canvas !== null) {
                $canvas->new_page();
                $pdf->setCanvas($canvas);
            }
            $pdf->render();
            $canvas = $pdf->getCanvas();
            unset($pdf);
            gc_collect_cycles();
        }

        return (string) $canvas->output();
    }

    /** @return list<string> The same document as pages of at most a hundred table rows, each with the column headings. */
    public function parts(string $html): array
    {
        [$open, $bodyStart, $bodyEnd] = $this->longestTable($html);
        if ($open === null) {
            return [$html];
        }

        $pieces = explode('</tr>', substr($html, $bodyStart, $bodyEnd - $bodyStart));
        $trailing = array_pop($pieces);
        $chunks = array_chunk($pieces, self::ROWS_PER_PART);
        $last = count($chunks) - 1;
        if ($last < 1) {
            return [$html];
        }

        $body = preg_match('/^.*?<body[^>]*>/s', $html, $match) ? $match[0] : '';
        $wrapped = str_contains($html, '<div class="pdf-content">');
        $again = $body . ($wrapped ? '<div class="pdf-content">' : '') . substr($html, $open, $bodyStart - $open);
        $close = '</tbody></table>' . ($wrapped ? '</div>' : '') . ($body !== '' ? '</body></html>' : '');

        $parts = [];
        foreach ($chunks as $i => $chunk) {
            $parts[] = ($i === 0 ? substr($html, 0, $bodyStart) : $again)
                . implode('</tr>', $chunk) . '</tr>'
                . ($i === $last ? $trailing . substr($html, $bodyEnd) : $close);
        }

        return $parts;
    }

    /** @return array{0: int|null, 1: int, 2: int} Where the table with the most rows opens, and where its rows start and end. */
    private function longestTable(string $html): array
    {
        $best = [null, 0, 0];
        $most = 0;
        $from = 0;
        while (($start = strpos($html, '<tbody>', $from)) !== false && ($end = strpos($html, '</tbody>', $start)) !== false) {
            $start += strlen('<tbody>');
            $rows = substr_count($html, '</tr>', $start, $end - $start);
            $open = strrpos(substr($html, 0, $start), '<table');
            if ($rows > $most && $open !== false) {
                $most = $rows;
                $best = [$open, $start, $end];
            }
            $from = $end;
        }

        return $best;
    }

    private function queue(string $html, string $filename, int $rows, array $options): ReportFile
    {
        $userId = (int) auth()->id();
        // Asking again for the same report while it is being made shows that one.
        $key = sha1(request()->fullUrl());
        $same = ReportFile::where('user_id', $userId)
            ->where('request_key', $key)
            ->whereIn('status', [ReportFile::WAITING, ReportFile::WORKING])
            ->where('created_at', '>', now()->subMinutes(30))
            ->latest('id')
            ->first();
        if ($same !== null) {
            return $same;
        }

        return DB::transaction(function () use ($html, $filename, $rows, $options, $userId, $key) {
            $file = ReportFile::create([
                'user_id' => $userId,
                'name' => $filename,
                'request_key' => $key,
                'status' => ReportFile::WAITING,
                'rows' => $rows,
            ]);
            if (! ReportFile::disk()->put($file->sourcePath(), gzencode($html, 6))) {
                throw new \RuntimeException('The report could not be saved for the background task.');
            }
            BuildReportFile::dispatch($file->getKey(), $options)->afterCommit();

            return $file;
        });
    }
}
