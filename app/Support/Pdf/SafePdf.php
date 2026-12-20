<?php

namespace App\Support\Pdf;

use Barryvdh\DomPDF\PDF;
use Illuminate\Support\Facades\File;

/**
 * PDFs rendered from user-written HTML (agreement templates, payslips):
 * no remote fetches and a chroot that is an empty folder, so an
 * <img src="/path/..."> cannot embed files from the server.
 */
final class SafePdf
{
    /** @param array<string, mixed> $data */
    public static function view(string $view, array $data): PDF
    {
        return self::make()->loadView($view, $data);
    }

    /** Raw HTML (our own Blade output) on one paper size, in points. */
    public static function html(string $html, float $width, float $height): string
    {
        return self::make(['isFontSubsettingEnabled' => true])->setPaper([0, 0, $width, $height])->loadHTML($html)->output();
    }

    /** @param array<string, mixed> $options */
    private static function make(array $options = []): PDF
    {
        $dir = storage_path('framework/dompdf-chroot');
        File::ensureDirectoryExists($dir);

        /** @var PDF $pdf */
        $pdf = app('dompdf.wrapper');

        return $pdf->setOption(['chroot' => [$dir], 'isRemoteEnabled' => false, ...$options]);
    }
}
