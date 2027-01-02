<?php

namespace App\Services;

use App\Models\Attestation;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Renders an attestation from its snapshots only, never from live records.
 */
class AttestationPdfRenderer
{
    public const string TEMPLATE_VERSION = 'v1';

    public function html(Attestation $attestation, bool $isPreview = false): string
    {
        $template = match ($attestation->template_version) {
            'v1' => 'attestations.v1',
            default => throw new InvalidArgumentException("Unknown attestation template {$attestation->template_version}."),
        };

        return view($template, [
            'attestation' => $attestation,
            'association' => $attestation->snapshot['association'],
            'company' => $attestation->snapshot['company'],
            'issuedOn' => $attestation->issued_at->setTimezone(ParisCalendar::timezone())->format('d/m/Y'),
            'isPreview' => $isPreview,
        ])->render();
    }

    public function pdf(Attestation $attestation, bool $isPreview = false): string
    {
        $fontCache = storage_path('framework/cache/dompdf');
        File::ensureDirectoryExists($fontCache);

        $dompdf = new Dompdf(new Options([
            'isRemoteEnabled' => false,
            'isPhpEnabled' => false,
            'isJavascriptEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'fontCache' => $fontCache,
            'tempDir' => $fontCache,
            'chroot' => [$fontCache],
        ]));
        $dompdf->setPaper('A4');
        $dompdf->loadHtml($this->html($attestation, $isPreview), 'UTF-8');
        $dompdf->addInfo('Title', $isPreview ? 'Aperçu' : 'Attestation '.$attestation->number);
        $dompdf->render();

        return (string) $dompdf->output();
    }
}
