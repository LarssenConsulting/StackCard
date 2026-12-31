<?php

namespace App\Support\Reports;

use Dompdf\Dompdf;
use Dompdf\Options;

/** Turns a report's data into HTML (Blade, escaped) then PDF (dompdf: no remote resource, no PHP in templates). */
final class ReportRenderer
{
    public const AUDIENCES = ['client', 'rssi'];

    public static function html(string $audience, array $data): string
    {
        abort_unless(in_array($audience, self::AUDIENCES, true), 404);

        return view("reports.{$audience}", $data)->render();
    }

    public static function pdf(string $audience, array $data): string
    {
        $tmp = storage_path('app/dompdf');
        if (! is_dir($tmp)) {
            mkdir($tmp, 0700, true);
        }
        $options = (new Options)
            ->setIsRemoteEnabled(false)
            ->setIsPhpEnabled(false)
            ->setIsJavascriptEnabled(false)
            ->setDefaultFont('DejaVu Sans')
            ->setChroot([resource_path('views/reports')])
            ->setTempDir($tmp)
            ->setFontCache($tmp);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(self::html($audience, $data), 'UTF-8');
        $dompdf->setPaper('A4');
        $dompdf->render();
        $canvas = $dompdf->getCanvas();
        $canvas->page_text(510, 815, 'Page {PAGE_NUM} / {PAGE_COUNT}', $dompdf->getFontMetrics()->getFont('DejaVu Sans'), 7, [0.45, 0.45, 0.45]);

        return (string) $dompdf->output();
    }
}
