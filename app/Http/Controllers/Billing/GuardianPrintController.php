<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\{AuditLog, Facility};
use App\Services\Billing\GuardianPrintService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class GuardianPrintController extends Controller
{
    public function index(Request $request, GuardianPrintService $service)
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? now()->format('Y-m');
        return Inertia::render('Billing/GuardianPrint/Index', [
            'yearMonth' => $month, 'children' => $service->children($this->facilityId(), $month),
            'types' => GuardianPrintService::TYPES,
        ]);
    }

    private function input(Request $request, bool $download = false): array
    {
        return $request->validate([
            'year_month' => ['required', 'date_format:Y-m'],
            'child_ids' => ['required', 'array', 'min:1', 'max:200'],
            'child_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'types' => ['required', 'array', 'min:1', 'max:4'],
            'types.*' => ['required', 'distinct', Rule::in(array_keys(GuardianPrintService::TYPES))],
            'grouping' => ['required', Rule::in(['child', 'document'])],
            'token' => [$download ? 'required' : 'nullable', 'string', 'size:64'],
        ]);
    }

    public function preview(Request $request, GuardianPrintService $service)
    {
        return response()->json($service->describe($this->facilityId(), $this->input($request)))
            ->header('Cache-Control', 'no-store, private');
    }

    public function download(Request $request, GuardianPrintService $service)
    {
        $input = $this->input($request, true);
        set_time_limit(180);
        $result = $service->generate($this->facilityId(), $input);
        try {
            AuditLog::record('exported_guardian_print', Facility::findOrFail($this->facilityId()));
        } catch (\Throwable $exception) {
            File::deleteDirectory($result['directory']); throw $exception;
        }
        $filename = 'guardian-documents-' . $input['year_month'] . '-' . $input['grouping'] . '.pdf';
        return response()->streamDownload(function () use ($result) {
            try {
                $stream = fopen($result['path'], 'rb');
                if ($stream === false) throw new \RuntimeException('Cannot read printable PDF.');
                try { fpassthru($stream); } finally { fclose($stream); }
            } finally { File::deleteDirectory($result['directory']); }
        }, $filename, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff', 'X-Print-Pages' => (string) $result['pages'],
            'X-Print-Documents' => (string) $result['documents'], 'Content-Length' => (string) filesize($result['path'])]);
    }
}
