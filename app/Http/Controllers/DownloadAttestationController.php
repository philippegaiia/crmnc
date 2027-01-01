<?php

namespace App\Http\Controllers;

use App\Models\Attestation;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DownloadAttestationController extends Controller
{
    public function __invoke(Attestation $attestation): StreamedResponse
    {
        Gate::authorize('download', $attestation);

        $document = $attestation->document()->firstOrFail();

        return Storage::disk('local')->download($document->file_path, $document->original_name, [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
