<?php

namespace App\Http\Controllers;

use App\Models\ReportFile;
use Illuminate\Http\Request;

class ReportFileController extends Controller
{
    public function show(Request $request, int $reportFile)
    {
        $file = $this->own($request, $reportFile);

        if ($request->expectsJson()) {
            return response()->json(['status' => $file->status])->header('Cache-Control', 'private, no-store');
        }

        $recent = ReportFile::where('user_id', $request->user()->id)->whereKeyNot($file->id)
            ->where('status', ReportFile::READY)->latest('id')->limit(5)->get();

        return response()->view('report-file', compact('file', 'recent'))->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, int $reportFile)
    {
        $file = $this->own($request, $reportFile);
        abort_unless($file->status === ReportFile::READY && ReportFile::disk()->exists($file->pdfPath()), 404);

        return ReportFile::disk()->download($file->pdfPath(), $file->name, [
            'Content-Type' => 'application/pdf',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** Only the person who asked for a report can see it. */
    private function own(Request $request, int $id): ReportFile
    {
        return ReportFile::where('user_id', $request->user()->id)->findOrFail($id);
    }
}
